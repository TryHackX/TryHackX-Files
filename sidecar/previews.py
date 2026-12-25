import asyncio
import hashlib
import hmac
import time

from fastapi import APIRouter, HTTPException, Request
from fastapi.responses import Response, StreamingResponse

from . import accounting, addresses, config, db, filenames, refusals, settings, storage, transfers

router = APIRouter()

PREVIEW_STEP_BYTES = 8 * 1024 * 1024
EMBED_BEAT_SECONDS = 5
LISTED_NOT_COUNTED = "php-" + config.INSTANCE_ID[:28]
preview_streams: dict[str, int] = {}


class PreviewAllowance:
    def __init__(self, pool, user_id: int | None, client_ip: str, limits: dict, length: int):
        self.pool, self.user_id, self.client_ip, self.limits, self.length = pool, user_id, client_ip, limits, length
        self.quota: tuple | None = None
        self.reserved = 0
        self.sent = 0

    async def cover(self, total: int) -> None:
        if db.safe_int(self.limits.get("transfer_quota_bytes"), 0) <= 0 or total <= self.reserved:
            return
        step = min(max(total - self.reserved, PREVIEW_STEP_BYTES), self.length - self.reserved)
        async with self.pool.acquire() as conn:
            await conn.begin()
            try:
                async with conn.cursor() as cur:
                    taken = await accounting._reserve_transfer_quota_with_cursor(cur, db._tables(), self.user_id, self.client_ip, self.limits, step)
                await conn.commit()
            except BaseException:
                await conn.rollback()
                raise
        if taken:
            self.reserved += step
            self.quota = (taken["subject_type"], taken["subject_key"], taken["period"], taken["period_start"])

    async def settle(self) -> None:
        if self.quota:
            async with self.pool.acquire() as conn, conn.cursor() as cur:
                await accounting._settle_reserved_quota(cur, db._tables(), (*self.quota, self.reserved), self.sent, int(time.time()))


async def _list_embed(pool, client_ip: str, file_id: str) -> int:
    now = int(time.time())
    async with pool.acquire() as conn, conn.cursor() as cur:
        await cur.execute(
            f"INSERT INTO `{db._tables()}active_downloads` "
            f"(`ip_address`, `file_id`, `started_at`, `instance_id`, `heartbeat_at`) VALUES (%s, %s, %s, %s, %s)",
            (client_ip, file_id, now, LISTED_NOT_COUNTED, now),
        )
        return db.safe_int(cur.lastrowid)


async def _embed_goes_on(pool, live: int) -> bool:
    table = f"`{db._tables()}active_downloads`"
    try:
        async with pool.acquire() as conn, conn.cursor() as cur:
            if await cur.execute(f"UPDATE {table} SET `heartbeat_at` = %s WHERE `id` = %s", (int(time.time()), live)):
                return True
            await cur.execute(f"SELECT 1 FROM {table} WHERE `id` = %s", (live,))
            return await cur.fetchone() is not None
    except Exception:
        return True


class PreviewResponse(StreamingResponse):
    def __init__(self, reader, allowance: PreviewAllowance, network: str, **options):
        self.reader, self.allowance, self.network, self.live = reader, allowance, network, 0
        super().__init__(self._bytes(), **options)
        preview_streams[network] = preview_streams.get(network, 0) + 1

    async def _bytes(self):
        beat = time.monotonic()
        async for chunk in self.reader:
            if self.live and time.monotonic() - beat >= EMBED_BEAT_SECONDS:
                beat = time.monotonic()
                if not await _embed_goes_on(self.allowance.pool, self.live):
                    return
            try:
                await self.allowance.cover(self.allowance.sent + len(chunk))
            except HTTPException:
                return
            self.allowance.sent += len(chunk)
            yield chunk

    async def __call__(self, scope, receive, send):
        try:
            await super().__call__(scope, receive, send)
        finally:
            await asyncio.shield(self._end())

    async def _end(self):
        left = preview_streams.get(self.network, 1) - 1
        if left > 0:
            preview_streams[self.network] = left
        else:
            preview_streams.pop(self.network, None)
        await transfers.close_stream_reader(self.reader)
        await transfers.register_download_end(self.live, LISTED_NOT_COUNTED)
        await self.allowance.settle()


def _preview_sign(key: str, fields: tuple, client_ip: str, password_hash: str) -> str:
    signed = "|".join((*map(str, fields), addresses.throttle_key(client_ip), password_hash))
    return hmac.new(key.encode(), signed.encode(), hashlib.sha256).hexdigest()


async def _preview_key() -> str:
    await settings.update_settings()
    if not settings.settings_cache["preview_key"]:
        settings.settings_cache["checked_at"] = 0
        await settings.update_settings()
    return settings.settings_cache["preview_key"]


@router.get("/preview")
async def preview_file(
    request: Request, id: str = "", until: int = 0, mode: str = "", user: int = 0, type: str = "", sign: str = ""
):
    key = await _preview_key()
    if not key or until < time.time():
        raise HTTPException(status_code=403, detail="This address is no longer valid")
    client_ip = addresses.request_client_ip(request)
    pool = await storage.require_storage_ready()
    async with pool.acquire() as conn, conn.cursor() as cur:
        await cur.execute(
            f"SELECT `original_name`, `size`, `password_hash`, `expires_at`, `max_downloads`, `one_time` "
            f"FROM `{db._tables()}files` WHERE `id` = %s",
            (id,),
        )
        row = await cur.fetchone()
        wanted = _preview_sign(key, (id, until, mode, user, type), client_ip, str(row[2] or "") if row else "")
        if not hmac.compare_digest(wanted.encode(), sign.encode()):
            raise HTTPException(status_code=403, detail="This address is no longer valid")
        await refusals.refuse_during_maintenance(cur, db._tables(), user)
    await refusals.enforce_ip_allowed(pool, client_ip)
    if not row:
        raise HTTPException(status_code=404, detail="File not found")
    name, size, password_hash, expires_at, max_downloads, one_time = row
    if expires_at and int(expires_at) < int(time.time()):
        raise HTTPException(status_code=410, detail="This link has expired")
    if max_downloads or one_time:
        raise HTTPException(status_code=403, detail="This file has no preview")
    path = await storage.resolve_storage_file(id, str(name), db.safe_int(size))
    if not path:
        raise HTTPException(status_code=404, detail="File content missing")

    etag = await storage._storage_etag(path)
    minutes = settings.settings_cache["embed_cache_minutes"]
    headers = {
        "Cache-Control": "no-store" if password_hash or not minutes else f"private, max-age={minutes * 60}",
        "ETag": etag,
    }
    if etag in request.headers.get("if-none-match", ""):
        return Response(status_code=304, headers=headers)
    same_file = request.headers.get("if-range", etag).strip() == etag
    range_spec = transfers.parse_single_range_header(request.headers.get("range", "") if same_file else "", db.safe_int(size))
    first, last = range_spec or (0, db.safe_int(size) - 1)
    length = last - first + 1

    limits = await settings.get_user_group_limits(user or None)
    network = addresses.throttle_key(client_ip)
    if preview_streams.get(network, 0) >= settings.settings_cache["preview_max_per_ip"]:
        raise HTTPException(status_code=429, detail="Too many previews at once", headers={"Retry-After": "5"})
    allowance = PreviewAllowance(pool, user or None, client_ip, limits, length)
    reader = transfers.throttled_file_reader(path, max(0, db.safe_int(limits.get("limit_download"), 0)), 0, first, last)
    response = PreviewResponse(
        reader, allowance, network, status_code=206 if range_spec else 200, media_type=None,
        headers=headers | {
            "Content-Type": f"{type}; charset=utf-8" if type.startswith("text/") else type,
            "Content-Length": str(length),
            "Accept-Ranges": "bytes",
            "X-Content-Type-Options": "nosniff",
            "Content-Disposition": filenames._content_disposition("inline", str(name)),
            "Content-Security-Policy": "sandbox; default-src 'none'; img-src data: blob:; media-src blob:; style-src 'unsafe-inline'",
        } | ({"Content-Range": f"bytes {first}-{last}/{size}"} if range_spec else {}),
    )
    try:
        await allowance.cover(min(length, PREVIEW_STEP_BYTES))
        if mode == "embed":
            response.live = await _list_embed(pool, client_ip, id)
    except BaseException:
        await response._end()
        raise
    return response
