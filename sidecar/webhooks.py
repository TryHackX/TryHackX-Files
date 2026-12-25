import asyncio
import hashlib
import hmac
import http.client
import ipaddress
import json
import secrets
import socket
import ssl
import threading
import time
from concurrent.futures import ThreadPoolExecutor
from urllib.parse import urlsplit

from . import config, db

# A delivery gets this long in total, name lookup included.
WEBHOOK_DELIVERY_DEADLINE = 15.0
WEBHOOK_CONCURRENCY = 5
# One account holds at most this many of the delivery slots, and each webhook has at most one
# delivery in flight, so a receiver that never answers delays only its owner.
WEBHOOK_PER_ACCOUNT = 2
WEBHOOK_CLAIM_CANDIDATES = 50
WEBHOOK_START_DELAY_SECONDS = 5.0
WEBHOOK_IDLE_POLL_SECONDS = 5.0
# A webhook that has failed for a day, and at least this many times in a row, is switched off.
WEBHOOK_DISABLE_AFTER_FAILURES = 20
WEBHOOK_DISABLE_AFTER_SECONDS = 86400
WEBHOOK_EXECUTOR = ThreadPoolExecutor(
    max_workers=WEBHOOK_CONCURRENCY, thread_name_prefix="filehost-webhook"
)


async def enqueue_webhook_event(user_id, event: str, payload: dict, cursor=None):
    """Queue a delivery per webhook subscribed to `event`. With a `cursor` the rows join the caller's transaction."""
    if not user_id:
        return
    prefix = db.db_config_cache.get('prefix', '') if db.db_config_cache else ''
    wh_table = f"{prefix}webhooks"
    del_table = f"{prefix}webhook_deliveries"
    now = int(time.time())
    body = json.dumps({"event": event, "timestamp": now, **payload}, ensure_ascii=False, separators=(',', ':'))

    async def insert_rows(cur):
        await cur.execute(f"SELECT `id`, `events` FROM `{wh_table}` WHERE `user_id`=%s AND `is_active`=1", (user_id,))
        hooks = await cur.fetchall()
        for hid, events in hooks:
            subs = [e.strip() for e in (events or '').split(',')]
            if event not in subs:
                continue
            await cur.execute(
                f"INSERT INTO `{del_table}` "
                f"(`webhook_id`,`event_id`,`event`,`payload`,`attempts`,`status`,`next_attempt_at`,`created_at`) "
                f"VALUES (%s,%s,%s,%s,0,'pending',%s,%s)",
                (hid, secrets.token_hex(16), event, body, now, now)
            )

    try:
        if cursor is not None:
            await insert_rows(cursor)
            return
        pool = await db.get_db_pool()
        if not pool:
            return
        async with pool.acquire() as conn:
            async with conn.cursor() as cur:
                await insert_rows(cur)
    except Exception as e:
        print(f"⚠️  webhook enqueue error: {e}")


def _public_webhook_target(url: str):
    """Every address the name resolves to must be public. The address is pinned for the delivery."""
    if not isinstance(url, str) or len(url) > 500:
        raise ValueError("invalid webhook URL")
    parsed = urlsplit(url)
    scheme = parsed.scheme.lower()
    if scheme not in {"http", "https"} or not parsed.hostname:
        raise ValueError("unsupported webhook scheme")
    if parsed.username is not None or parsed.password is not None:
        raise ValueError("webhook credentials are forbidden")
    if "%" in parsed.hostname:
        raise ValueError("IPv6 zone identifiers are forbidden")

    try:
        port = parsed.port or (443 if scheme == "https" else 80)
    except ValueError as exc:
        raise ValueError("invalid webhook port") from exc
    if port != (443 if scheme == "https" else 80):
        raise ValueError("webhook port is not allowlisted")

    try:
        literal = ipaddress.ip_address(parsed.hostname)
        candidates = [str(literal)]
    except ValueError:
        records = socket.getaddrinfo(
            parsed.hostname,
            port,
            type=socket.SOCK_STREAM,
            proto=socket.IPPROTO_TCP,
        )
        candidates = sorted({record[4][0] for record in records})

    if not candidates:
        raise ValueError("webhook host did not resolve")
    for candidate in candidates:
        address = ipaddress.ip_address(candidate)
        if (
            not address.is_global
            or address.is_private
            or address.is_loopback
            or address.is_link_local
            or address.is_multicast
            or address.is_reserved
            or address.is_unspecified
        ):
            raise ValueError("webhook address is not public")

    path = parsed.path or "/"
    if parsed.query:
        path += "?" + parsed.query
    return scheme, parsed.hostname.rstrip("."), port, candidates[0], path


class _PinnedHTTPSConnection(http.client.HTTPSConnection):
    """Connect to one validated IP while authenticating TLS against the URL hostname."""

    def __init__(self, host: str, pinned_ip: str, port: int, timeout: float):
        self._pinned_ip = pinned_ip
        super().__init__(
            host=host,
            port=port,
            timeout=timeout,
            context=ssl.create_default_context(),
        )

    def connect(self):
        self.sock = self._create_connection(
            (self._pinned_ip, self.port),
            self.timeout,
            self.source_address,
        )
        if self._tunnel_host:
            self._tunnel()
        self.sock = self._context.wrap_socket(self.sock, server_hostname=self.host)


def _abort_webhook_connection(holder: dict, state: dict) -> None:
    """Cut a delivery that outlived its deadline: a socket timeout limits one read, not the whole answer."""
    state["expired"] = True
    sock = getattr(holder.get("connection"), "sock", None)
    if sock is None:
        return
    try:
        socket.socket.shutdown(sock, socket.SHUT_RDWR)
    except (OSError, TypeError, ValueError):
        pass


def _post_webhook(
    url: str,
    secret: str,
    event_id: str,
    event: str,
    payload: str,
    deadline: float = WEBHOOK_DELIVERY_DEADLINE,
):
    """POST to the pinned address. Redirects and private destinations are refused; the deadline includes the name lookup."""
    started = time.monotonic()
    holder = {"connection": None}
    state = {"expired": False}
    watchdog = threading.Timer(deadline, _abort_webhook_connection, args=(holder, state))
    watchdog.daemon = True
    watchdog.start()
    try:
        scheme, host, port, pinned_ip, path = _public_webhook_target(url)
        remaining = deadline - (time.monotonic() - started)
        if state["expired"] or remaining <= 0:
            return (False, "deadline")
        timeout = max(0.5, min(10.0, remaining))
        data = payload.encode("utf-8")
        sig = hmac.new(secret.encode("utf-8"), data, hashlib.sha256).hexdigest()
        host_header = f"[{host}]" if ":" in host else host
        headers = {
            "Content-Type": "application/json",
            "Content-Length": str(len(data)),
            "User-Agent": "FileHost-Webhook/1",
            "X-FileHost-Delivery": event_id,
            "X-FileHost-Event": event,
            "X-FileHost-Signature": "sha256=" + sig,
            "Host": host_header,
            "Connection": "close",
        }
        if scheme == "https":
            connection = _PinnedHTTPSConnection(host, pinned_ip, port, timeout=timeout)
        else:
            connection = http.client.HTTPConnection(pinned_ip, port, timeout=timeout)
        holder["connection"] = connection
        connection.request("POST", path, body=data, headers=headers)
        response = connection.getresponse()
        response.read(4096)
        code = int(response.status)
        if state["expired"]:
            return (False, "deadline")
        return (200 <= code < 300, str(code))
    except Exception as e:
        return (False, "deadline" if state["expired"] else type(e).__name__)
    finally:
        watchdog.cancel()
        if holder["connection"] is not None:
            holder["connection"].close()


async def _claim_pending_webhooks(
    pool,
    prefix: str,
    limit: int,
    busy_hooks=frozenset(),
    account_load: dict | None = None,
):
    """Claim due deliveries: the oldest one of each webhook, and at most WEBHOOK_PER_ACCOUNT per account."""
    wh_table = f"{prefix}webhooks"
    del_table = f"{prefix}webhook_deliveries"
    now = int(time.time())
    lease_until = now + 60
    lock_name = db.build_lock_name("webhook-claim")
    load = dict(account_load or {})
    conn = await pool.acquire()
    locked = False
    try:
        async with conn.cursor() as cur:
            await cur.execute("SELECT GET_LOCK(%s, 1)", (lock_name,))
            locked = db.safe_int((await cur.fetchone() or (0,))[0]) == 1
            if not locked:
                return []
            await cur.execute(
                f"SELECT d.`id`, d.`webhook_id`, d.`event_id`, d.`event`, d.`payload`, "
                f"d.`attempts`, w.`url`, w.`secret`, w.`user_id` "
                f"FROM ("
                f"SELECT d0.`id`, ROW_NUMBER() OVER "
                f"(PARTITION BY d0.`webhook_id` ORDER BY d0.`id`) AS `position` "
                f"FROM `{del_table}` d0 JOIN `{wh_table}` w0 ON w0.`id` = d0.`webhook_id` "
                f"WHERE w0.`is_active` = 1 AND ("
                f" (d0.`status` = 'pending' AND d0.`next_attempt_at` <= %s)"
                f" OR (d0.`status` = 'processing' AND d0.`lease_until` < %s))"
                f") due "
                f"JOIN `{del_table}` d ON d.`id` = due.`id` "
                f"JOIN `{wh_table}` w ON w.`id` = d.`webhook_id` "
                f"WHERE due.`position` = 1 "
                f"ORDER BY d.`id` LIMIT {WEBHOOK_CLAIM_CANDIDATES}",
                (now, now),
            )
            rows = []
            for row in await cur.fetchall():
                hook, account = db.safe_int(row[1]), db.safe_int(row[8])
                if hook in busy_hooks or load.get(account, 0) >= WEBHOOK_PER_ACCOUNT:
                    continue
                rows.append(row)
                load[account] = load.get(account, 0) + 1
                if len(rows) >= limit:
                    break
            if not rows:
                return []
            ids = [db.safe_int(row[0]) for row in rows]
            placeholders = ",".join(["%s"] * len(ids))
            await cur.execute(
                f"UPDATE `{del_table}` SET `status`='processing', `lease_owner`=%s, "
                f"`lease_until`=%s WHERE `id` IN ({placeholders})",
                (config.INSTANCE_ID, lease_until, *ids),
            )
            return rows
    finally:
        if locked:
            try:
                async with conn.cursor() as cur:
                    await cur.execute("SELECT RELEASE_LOCK(%s)", (lock_name,))
            except Exception:
                pass
        pool.release(conn)


# Failed attempts in a row per webhook in this process: (count, time of the first one).
_webhook_failure_streaks: dict = {}


async def _deliver_claimed_webhook(pool, prefix: str, row):
    del_table = f"{prefix}webhook_deliveries"
    wh_table = f"{prefix}webhooks"
    did, wid, event_id, event, payload, attempts, url, secret = row[:8]
    # An executor of its own: a slow receiver holds only the threads of webhooks.
    ok, info = await asyncio.get_running_loop().run_in_executor(
        WEBHOOK_EXECUTOR, _post_webhook, url, secret, event_id, event, payload
    )
    ts = int(time.time())
    disable = False
    if ok:
        _webhook_failure_streaks.pop(wid, None)
    else:
        failures, since = _webhook_failure_streaks.get(wid, (0, ts))
        failures += 1
        _webhook_failure_streaks[wid] = (failures, since)
        disable = (
            failures >= WEBHOOK_DISABLE_AFTER_FAILURES
            and ts - since >= WEBHOOK_DISABLE_AFTER_SECONDS
        )
    new_attempts = db.safe_int(attempts) + 1
    async with pool.acquire() as conn:
        async with conn.cursor() as cur:
            if ok:
                await cur.execute(
                    f"UPDATE `{del_table}` SET `status`='delivered', `attempts`=%s, "
                    f"`delivered_at`=%s, `lease_owner`=NULL, `lease_until`=NULL "
                    f"WHERE `id`=%s AND `status`='processing' AND `lease_owner`=%s",
                    (new_attempts, ts, did, config.INSTANCE_ID),
                )
            elif new_attempts >= 5:
                await cur.execute(
                    f"UPDATE `{del_table}` SET `status`='failed', `attempts`=%s, "
                    f"`lease_owner`=NULL, `lease_until`=NULL "
                    f"WHERE `id`=%s AND `status`='processing' AND `lease_owner`=%s",
                    (new_attempts, did, config.INSTANCE_ID),
                )
            else:
                backoff = min(3600, 30 * (2 ** (new_attempts - 1)))
                await cur.execute(
                    f"UPDATE `{del_table}` SET `status`='pending', `attempts`=%s, "
                    f"`next_attempt_at`=%s, `lease_owner`=NULL, `lease_until`=NULL "
                    f"WHERE `id`=%s AND `status`='processing' AND `lease_owner`=%s",
                    (new_attempts, ts + backoff, did, config.INSTANCE_ID),
                )
            if cur.rowcount == 1:
                label = f"{'ok' if ok else 'fail'} {info}"[:64]
                await cur.execute(
                    f"UPDATE `{wh_table}` SET `last_status`=%s, `last_delivery_at`=%s "
                    f"WHERE `id`=%s",
                    (label, ts, wid),
                )
            if disable:
                await cur.execute(
                    f"UPDATE `{wh_table}` SET `is_active`=0, `last_status`=%s WHERE `id`=%s",
                    ("disabled: no delivery succeeded for 24 h", wid),
                )
                _webhook_failure_streaks.pop(wid, None)
                print(f"Webhook {wid} disabled: every delivery has failed for 24 hours")


async def webhook_worker():
    """Deliver due webhooks, refilling every free slot at once."""
    await asyncio.sleep(WEBHOOK_START_DELAY_SECONDS)  # let startup settle
    inflight: dict = {}  # task -> (webhook id, account id)
    while True:
        try:
            free = WEBHOOK_CONCURRENCY - len(inflight)
            pool = await db.get_db_pool() if free > 0 else None
            if pool:
                prefix = db.db_config_cache.get('prefix', '') if db.db_config_cache else ''
                load: dict = {}
                for _hook, account in inflight.values():
                    load[account] = load.get(account, 0) + 1
                rows = await _claim_pending_webhooks(
                    pool, prefix, free, {hook for hook, _account in inflight.values()}, load
                )
                for row in rows:
                    task = asyncio.create_task(_deliver_claimed_webhook(pool, prefix, row))
                    inflight[task] = (db.safe_int(row[1]), db.safe_int(row[8]))
        except Exception as e:
            print(f"⚠️  webhook worker error: {e}")
        if not inflight:
            await asyncio.sleep(WEBHOOK_IDLE_POLL_SECONDS)
            continue
        done, _pending = await asyncio.wait(
            inflight, timeout=WEBHOOK_IDLE_POLL_SECONDS, return_when=asyncio.FIRST_COMPLETED
        )
        for task in done:
            inflight.pop(task, None)
            if not task.cancelled() and task.exception() is not None:
                print(f"⚠️  webhook delivery error: {task.exception()}")
