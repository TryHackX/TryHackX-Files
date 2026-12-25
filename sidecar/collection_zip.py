import asyncio
import base64
import hashlib
import hmac
import json
import os
import re
import time
import zipfile
from dataclasses import dataclass
from urllib.parse import quote

from fastapi import APIRouter, BackgroundTasks, HTTPException, Request
from fastapi.responses import StreamingResponse
from starlette.concurrency import iterate_in_threadpool

from . import addresses, config, db, download_tokens, filenames, refusals, settings, storage, transfers

router = APIRouter()


class _ZipSink:
    """Write-only target for zipfile. No seek() on purpose: zipfile then streams, and nothing is kept on disk."""
    def __init__(self):
        self._buf = bytearray()
        self._offset = 0

    def write(self, data):
        self._buf += data
        self._offset += len(data)
        return len(data)

    def tell(self):
        return self._offset

    def flush(self):
        pass

    def drain(self) -> bytes:
        data = bytes(self._buf)
        del self._buf[:]
        return data


def _zip_stream(entries, member_sent=None):
    """Yield a ZIP without compression of (disk path, name) entries. The size of each member is given before it is
    opened, because in this mode zipfile decides about ZIP64 from it."""
    sink = _ZipSink()
    seen: dict = {}
    with zipfile.ZipFile(sink, mode="w", compression=zipfile.ZIP_STORED, allowZip64=True) as zf:
        for index, (disk_path, raw_name) in enumerate(entries):
            arcname = filenames._safe_arcname(raw_name, seen)
            zinfo = zipfile.ZipInfo(filename=arcname, date_time=time.localtime()[:6])
            zinfo.compress_type = zipfile.ZIP_STORED
            zinfo.external_attr = 0o644 << 16  # regular file, rw-r--r--
            with open(disk_path, "rb") as src:
                zinfo.file_size = os.fstat(src.fileno()).st_size
                with zf.open(zinfo, mode="w") as dest:
                    while True:
                        chunk = src.read(1024 * 1024)
                        if not chunk:
                            break
                        dest.write(chunk)
                        data = sink.drain()
                        if data:
                            yield data
            data = sink.drain()
            if data:
                yield data
            if member_sent is not None:
                member_sent(index)
    tail = sink.drain()
    if tail:
        yield tail


async def _throttled_sync_iterator(
    iterator,
    limit_Bps: int,
    active_id: int = 0,
    transfer_state: dict | None = None,
):
    """Stream a blocking iterator with an optional limit and a kill check. Closing it closes the iterator as well."""
    async_iterator = iterate_in_threadpool(iterator)
    stream = transfers.throttled_iterator(async_iterator, limit_Bps) if limit_Bps > 0 else async_iterator
    last_kill_check = 0.0
    try:
        async for chunk in stream:
            now = time.monotonic()
            if active_id and now - last_kill_check >= transfers.KILL_CHECK_SECONDS:
                last_kill_check = now
                if await transfers.download_was_killed(active_id):
                    if transfer_state is not None:
                        transfer_state["interrupted"] = True
                    config.info_log(f"Download {active_id} severed by admin")
                    break
            yield chunk
    finally:
        for layer in dict.fromkeys((stream, async_iterator)):
            try:
                await layer.aclose()
            except Exception:
                pass  # closing must not hide why the stream ended
        close = getattr(iterator, "close", None)
        if close is not None:
            try:
                # Nothing is being read now, so the member file, its writer and the archive close in order.
                await asyncio.to_thread(close)
            except ValueError:
                pass  # still running in a worker thread; it closes on its own


def _is_hex_mac(mac: str) -> bool:
    """Checked before hmac.compare_digest(), which raises TypeError for a str holding anything but ASCII."""
    return isinstance(mac, str) and re.fullmatch(r"[0-9a-f]{64}", mac) is not None


def _collection_token_ok(coll_id: str, token: str, delete_token_hash: str) -> bool:
    """The token PHP signs: "<expiry>.<hmac>" over "<id>|<expiry>", keyed by the hash of the collection's delete_token."""
    if not token or '.' not in token:
        return False
    raw_expiry, _, mac = token.partition('.')
    if not _is_hex_mac(mac):
        return False
    try:
        expiry = int(raw_expiry)
    except ValueError:
        return False
    if expiry < int(time.time()):
        return False
    expected = hmac.new(
        (delete_token_hash or '').encode(),
        f"{coll_id}|{expiry}".encode(),
        hashlib.sha256,
    ).hexdigest()
    return hmac.compare_digest(expected, mac)


def _collection_viewer_id(coll_id: str, tag: str, delete_token_hash: str):
    """Who is downloading this ZIP, from the `v=<userId>.<expiry>.<hmac>` PHP adds to the links it makes for a signed-in visitor."""
    if not tag or tag.count('.') != 2:
        return None
    raw_user, raw_expiry, mac = tag.split('.')
    if not _is_hex_mac(mac):
        return None
    try:
        user_id, expiry = int(raw_user), int(raw_expiry)
    except ValueError:
        return None
    if expiry < int(time.time()):
        return None
    expected = hmac.new(
        (delete_token_hash or '').encode(),
        f"{user_id}|{coll_id}|{expiry}".encode(),
        hashlib.sha256,
    ).hexdigest()
    return user_id if hmac.compare_digest(expected, mac) else None


def _collection_member_token_ids(coll_id: str, token: str, delete_token_hash: str):
    """Validate PHP's signed, short-lived allow-list of ZIP member ids."""
    if not token or token.count('.') != 1:
        return None
    encoded, mac = token.split('.', 1)
    if not _is_hex_mac(mac):
        return None
    expected = hmac.new(
        (delete_token_hash or '').encode(),
        f"{coll_id}|{encoded}".encode(),
        hashlib.sha256,
    ).hexdigest()
    if not hmac.compare_digest(expected, mac):
        return None
    try:
        padded = encoded + ('=' * (-len(encoded) % 4))
        payload = json.loads(base64.urlsafe_b64decode(padded.encode()).decode())
        if int(payload.get('e', 0)) < int(time.time()):
            return None
        ids = payload.get('i', [])
        if not isinstance(ids, list) or len(ids) > 200:
            return None
        clean = {str(file_id) for file_id in ids if re.fullmatch(r'[A-Za-z0-9_-]{1,32}', str(file_id))}
        return clean
    except (ValueError, TypeError, UnicodeError, json.JSONDecodeError):
        return None


@dataclass(slots=True)
class CollectionTransfer:
    name: str
    entries: list
    file_ids: list
    limit_Bps: int
    user_id: int | None
    owner_id: int | None
    viewer_id: int | None
    active_id: int
    reservation_id: str


@dataclass(slots=True)
class CollectionMember:
    id: str
    name: str
    size: int
    effects: list
    capped: bool


async def _authorize_collection_members(
    cur,
    prefix: str,
    collection_id: str,
    password_authorized: bool,
    protected_policy: str = 'prompt_skip',
    member_authorized_ids=None,
    viewer_id: int | None = None,
    fingerprint: str = "",
    spent=frozenset(),
) -> list[CollectionMember]:
    await cur.execute(
        f"SELECT f.`id`, f.`original_name`, f.`size`, f.`password_hash`, f.`expires_at`, "
        f"f.`max_downloads`, f.`downloads`, f.`one_time`, f.`consumed_at`, "
        f"f.`consume_reservation_id`, cf.`password_checked`, f.`user_id` "
        f"FROM `{prefix}collection_files` cf JOIN `{prefix}files` f ON f.`id` = cf.`file_id` "
        f"WHERE cf.`collection_id` = %s ORDER BY cf.`position` ASC FOR UPDATE",
        (collection_id,),
    )
    now = int(time.time())
    members = []
    for row in await cur.fetchall():
        (file_id, name, size, password_hash, expires_at, max_downloads, downloads, one_time, consumed_at,
         consumer, password_checked, owner_id) = row
        if password_hash:
            if protected_policy == 'require_collection_password' and not password_authorized:
                raise HTTPException(status_code=403, detail="Collection password required for protected files")
            # The collection's password, or the "trust" setting, opens a member only when the member's own
            # password was proved while it was being added and has not changed since.
            known = hashlib.sha256(password_hash.encode()).hexdigest() == password_checked
            if not (known and (password_authorized or protected_policy == 'remember_access')):
                if member_authorized_ids is None:
                    raise HTTPException(status_code=403, detail="Protected member authorization required")
                if file_id not in member_authorized_ids:
                    continue
        effects = []
        capped = False
        if not download_tokens._is_owner(viewer_id, owner_id):
            counter = ("counter", "file", str(file_id))
            capped = bool(max_downloads)
            if expires_at and int(expires_at) < now:
                continue
            if one_time and (consumed_at is not None or consumer is not None):
                continue
            if capped and counter not in spent and not await download_tokens._downloads_left(
                cur, prefix, "file", file_id, downloads, max_downloads, db.safe_int(size), fingerprint
            ):
                continue
            if one_time:
                effects.append(("one_time", "file", str(file_id)))
            if capped or settings.settings_cache['collection_counts_files']:
                effects.append(counter)
        members.append(CollectionMember(str(file_id), str(name), db.safe_int(size, -1), effects, capped))
    return members


@router.get("/collection")
async def download_collection(id: str, request: Request, background_tasks: BackgroundTasks, t: str = "", m: str = "", v: str = "", dt: str = ""):
    """Stream a ZIP of the files of a collection, under the same rules as a single file."""
    client_ip = addresses.request_client_ip(request)

    if not re.fullmatch(r'[A-Za-z0-9_-]{1,32}', id or ''):
        raise HTTPException(status_code=400, detail="Invalid collection id")

    try:
        await settings.update_settings()
    except Exception as exc:
        print(f"Collection settings error: {type(exc).__name__}: {exc}")
        raise HTTPException(status_code=503, detail="Settings unavailable")

    pool = await storage.require_storage_ready()
    transfer_state = {"interrupted": False, "delivered": []}

    async def reserve(cur, prefix, locks) -> CollectionTransfer:
        claim = await download_tokens._load_download_token(cur, prefix, dt or "", client_ip)
        if not claim or claim.resource_id != id:
            raise HTTPException(status_code=403, detail="Download token required")
        user_id = claim.user_id
        await refusals.refuse_during_maintenance(cur, prefix, user_id)
        await cur.execute(
            f"SELECT `name`, `password_hash`, `expires_at`, `max_downloads`, `downloads`, `one_time`, "
            f"`consumed_at`, `consume_reservation_id`, `delete_token`, `user_id` "
            f"FROM `{prefix}collections` WHERE `id` = %s FOR UPDATE", (id,)
        )
        row = await cur.fetchone()
        if not row:
            raise HTTPException(status_code=404, detail="Collection not found")
        (name, password_hash, expires_at, max_downloads, downloads, one_time, consumed_at, consumer,
         delete_token_hash, owner_id) = row
        effects = []
        limited = False
        if not download_tokens._is_owner(user_id, owner_id):
            limited = bool(max_downloads or one_time)
            effects = [("counter", "collection", id)] + ([("one_time", "collection", id)] if one_time else [])
            if expires_at and int(expires_at) < int(time.time()):
                raise HTTPException(status_code=410, detail="This link has expired")
            if one_time and (consumed_at is not None or consumer is not None):
                raise HTTPException(status_code=410, detail="This one-time link has already been used")
        if password_hash and not _collection_token_ok(id, t, delete_token_hash):
            raise HTTPException(status_code=403, detail="Password required")

        members = await _authorize_collection_members(
            cur, prefix, id, bool(password_hash), settings.settings_cache.get('collection_protected_file_policy', 'prompt_skip'),
            _collection_member_token_ids(id, m, delete_token_hash), user_id, claim.fingerprint, claim.spent,
        )
        # The files are looked for before any one-time claim or counter is spent.
        entries, file_ids, total_size, capped = [], [], 0, limited
        for member in members:
            if not re.fullmatch(r'[A-Za-z0-9_-]{1,32}', member.id):
                raise HTTPException(status_code=503, detail="Invalid file storage id")
            path = await storage.resolve_storage_file(member.id, member.name, member.size)
            if path is None:
                continue
            entries.append((path, member.name))
            file_ids.append(member.id)
            total_size += member.size
            effects += member.effects
            capped = capped or member.capped
        if not entries:
            raise HTTPException(status_code=404, detail="Collection is empty")
        if limited and max_downloads and not await download_tokens._downloads_left(
            cur, prefix, "collection", id, downloads, max_downloads, total_size, claim.fingerprint
        ):
            raise HTTPException(status_code=410, detail="Download limit reached")
        attempts = 1 if limited else download_tokens.TOKEN_COPIES_WHEN_LIMITED if capped else download_tokens.TOKEN_COPIES
        if not claim.is_current() or claim.parts >= attempts:
            raise HTTPException(status_code=403, detail="Download token required")

        limits = await settings.get_user_group_limits(user_id, cur)
        active_id, reservation_id = await download_tokens._reserve_transfer(
            cur, prefix, locks, client_ip, limits, "collection", f"collection:{id}", claim, effects,
            total_size + max(65536, len(file_ids) * 1024), limited,
        )
        return CollectionTransfer(
            name=name or "collection", entries=entries, file_ids=file_ids,
            limit_Bps=max(0, db.safe_int(limits.get('limit_download'), 0)), user_id=user_id, owner_id=owner_id,
            # The user comes from the `dt` token; the signed `v` is for links made ahead of time.
            viewer_id=user_id or _collection_viewer_id(id, v, delete_token_hash),
            active_id=active_id, reservation_id=reservation_id,
        )

    def register(transfer: CollectionTransfer) -> None:
        request.scope["filehost.traffic"] = {
            "ip": client_ip,
            "file_id": None,
            "user_id": transfer.user_id,
            "active_id": transfer.active_id,
            "reservation_id": transfer.reservation_id,
            "transfer_state": transfer_state,
            "completion": {
                "kind": "collection",
                "resource_id": id,
                "file_ids": transfer.file_ids,
                "viewer_id": transfer.viewer_id,
                "owner_id": transfer.owner_id,
                "name": transfer.name,
            },
        }

    transfer = await download_tokens._in_download_transaction(pool, reserve, register)
    coll_name, entries, active_id = transfer.name, transfer.entries, transfer.active_id

    background_tasks.add_task(transfers.register_download_end, active_id)

    config.info_log(f"Collection ZIP {id[:8]}: {len(entries)} file(s)")

    safe_name = "".join(ch for ch in coll_name if ch not in '\\/:*?"<>|').strip() or "collection"
    ascii_name = safe_name.encode('ascii', 'ignore').decode('ascii').strip().replace('"', "'") or "collection"
    utf8_name = quote(f"{safe_name}.zip", safe='')
    headers = {
        "Content-Disposition": f"attachment; filename=\"{ascii_name}.zip\"; filename*=UTF-8''{utf8_name}",
        "X-Content-Type-Options": "nosniff",
    }
    stream = _zip_stream(entries, lambda index: transfer_state["delivered"].append(transfer.file_ids[index]))
    stream = _throttled_sync_iterator(
        stream, transfer.limit_Bps, active_id, transfer_state
    )
    background_tasks.add_task(transfers.close_stream_reader, stream)
    # No Content-Length: the archive is made while it is being sent.
    return StreamingResponse(stream, media_type="application/zip", headers=headers)
