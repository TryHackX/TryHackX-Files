import hashlib
import time
from dataclasses import dataclass, field as dataclass_field

from fastapi import HTTPException

from . import accounting, addresses, db, settings

# A live transfer renews its lease several times per period, so a very short lease from the settings
# cannot expire under it.
TOKEN_FINISH_OVERLAP = 64 * 1024 * 1024
TOKEN_COPIES = 5
TOKEN_COPIES_WHEN_LIMITED = 2
_REPEATABLE_SQL_ERRORS = frozenset({1020, 1213})


def _download_lock_name(ip: str) -> str:
    """The advisory lock that serializes one client's concurrency counts (per throttle key)."""
    return db.build_lock_name(
        "download:" + hashlib.sha256(addresses.throttle_key(ip).encode()).hexdigest()[:24]
    )


def _is_owner(user_id, owner_id) -> bool:
    return user_id is not None and owner_id is not None and int(user_id) == int(owner_id)


async def _in_download_transaction(pool, work, register):
    prefix = db.db_config_cache.get("prefix", "") if db.db_config_cache else ""
    for last in (False, True):
        conn = await pool.acquire()  # a connection, or HTTPException 503 after the deadline
        locks: list[str] = []
        committed = False
        try:
            async with conn.cursor() as cur:
                await cur.execute("START TRANSACTION")
                result = await work(cur, prefix, locks)
                await cur.execute("COMMIT")
                committed = True
                register(result)
                return result
        except HTTPException:
            raise
        except Exception as exc:
            if not last and exc.args and exc.args[0] in _REPEATABLE_SQL_ERRORS:
                continue
            print(f"❌ Download could not be reserved: {type(exc).__name__}: {exc}")
            raise HTTPException(status_code=500, detail="Internal Error") from exc
        finally:
            try:
                if not committed:
                    await conn.rollback()
                async with conn.cursor() as cur:
                    for name in locks:
                        await cur.execute("SELECT RELEASE_LOCK(%s)", (name,))
            except Exception:
                pass
            finally:
                pool.release(conn)


@dataclass(slots=True)
class DownloadToken:
    text: str
    resource_id: str
    user_id: int | None
    issued: int
    used: bool
    fingerprint: str
    sent: int = 0
    parts: int = 0
    ended: int = 0
    running: list = dataclass_field(default_factory=list)
    spent: set = dataclass_field(default_factory=set)

    def is_current(self) -> bool:
        lifetime = settings.settings_cache["download_resume_hours"] * 3600 if self.used else settings.settings_cache["download_token_ttl"]
        return self.issued > int(time.time()) - lifetime

    def may_finish(self, size: int, start: int, expected: int) -> bool:
        seconds = settings.settings_cache["download_finish_minutes"] * 60
        return (
            start > 0
            and seconds > 0
            and self.sent - start <= TOKEN_FINISH_OVERLAP * self.parts
            and self.sent + expected <= TOKEN_COPIES_WHEN_LIMITED * size
            and (bool(self.running) or self.ended > int(time.time()) - seconds)
        )


async def _load_download_token(cur, prefix: str, token: str, client_ip: str) -> DownloadToken | None:
    await cur.execute(
        f"SELECT `file_id`, `user_id`, `ip_address`, `created_at`, `used` FROM `{prefix}download_tokens` "
        f"WHERE `token` = %s FOR UPDATE",
        (token,),
    )
    row = await cur.fetchone()
    if not row or addresses.throttle_key(str(row[2])) != addresses.throttle_key(client_ip):
        return None
    loaded = DownloadToken(
        token, str(row[0]), row[1], db.safe_int(row[3]), bool(row[4]), hashlib.sha256(token.encode()).hexdigest()
    )
    if loaded.used:
        await cur.execute(
            f"SELECT `state`, `bytes_sent`, `finished_at`, `active_download_id` "
            f"FROM `{prefix}download_reservations` WHERE `token_fingerprint` = %s",
            (loaded.fingerprint,),
        )
        parts = await cur.fetchall()
        loaded.parts = len(parts)
        loaded.sent = sum(db.safe_int(part[1]) for part in parts)
        loaded.ended = max((db.safe_int(part[2]) for part in parts), default=0)
        loaded.running = [part[3] for part in parts if part[0] in ("reserved", "started")]
        loaded.spent = await accounting._spent_effects(cur, prefix, loaded.fingerprint)
    return loaded


async def _downloads_left(
    cur, prefix: str, kind: str, resource_id: str, downloads, max_downloads, size: int, own_fingerprint: str
) -> bool:
    await cur.execute(
        f"SELECT COALESCE(SUM(t.`running`), 0), COALESCE(SUM(IF(t.`running`, 0, LEAST(t.`sent`, %s))), 0) FROM ("
        f"SELECT MAX(r.`state` IN ('reserved', 'started')) AS `running`, MAX(e.`applied_at` IS NOT NULL) AS `counted`, "
        f"SUM(IF(r.`resource_type` = %s, r.`bytes_sent`, 0)) AS `sent` "
        f"FROM `{prefix}download_reservation_effects` e "
        f"JOIN `{prefix}download_reservations` r ON r.`id` = e.`reservation_id` "
        f"WHERE e.`effect_type` = 'counter' AND e.`resource_type` = %s AND e.`resource_id` = %s "
        f"AND r.`token_fingerprint` <> %s GROUP BY r.`token_fingerprint`) t WHERE t.`counted` = 0",
        (size, kind, kind, resource_id, own_fingerprint),
    )
    running, broken = (db.safe_int(value) for value in await cur.fetchone() or (0, 0))
    taken = running + ((10 * broken + size) // (10 * size) if size > 0 else 0)
    return int(downloads or 0) + taken < int(max_downloads)


async def _reserve_transfer(
    cur, prefix: str, locks: list, client_ip: str, limits: dict, kind: str, slot_id: str,
    token: DownloadToken, effects: list, expected_bytes: int, limited: bool,
) -> tuple[int, str]:
    if limited and token.running:
        await cur.execute(
            f"DELETE FROM `{prefix}active_downloads` WHERE `id` IN ({', '.join(['%s'] * len(token.running))})",
            token.running,
        )
    lock_name = _download_lock_name(client_ip)
    await cur.execute("SELECT GET_LOCK(%s, 5)", (lock_name,))
    lock_row = await cur.fetchone()
    if not lock_row or db.safe_int(lock_row[0]) != 1:
        raise HTTPException(status_code=503, detail="Download limiter is busy")
    locks.append(lock_name)
    active_id = await accounting._reserve_download_slot_with_cursor(cur, prefix, client_ip, token.user_id, slot_id, limits)
    quota = await accounting._reserve_transfer_quota_with_cursor(
        cur, prefix, token.user_id, client_ip, limits, expected_bytes
    )
    reservation_id = await accounting._create_download_reservation_with_cursor(
        cur, prefix, kind, token.resource_id, token.text, active_id, token.user_id, client_ip,
        [effect for effect in effects if effect not in token.spent], quota, token.used,
    )
    return active_id, reservation_id
