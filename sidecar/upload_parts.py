import asyncio
import hashlib
import hmac
import os
import re
import secrets
import time
from contextlib import asynccontextmanager
from dataclasses import dataclass, fields as dataclass_fields
from pathlib import Path

from fastapi import APIRouter, Header, HTTPException, Request
from fastapi.responses import JSONResponse, PlainTextResponse
from starlette.requests import ClientDisconnect

from . import addresses, config, db, filenames, live_uploads, metrics, refusals, settings, storage, uploads

router = APIRouter()


async def discard_interrupted_uploads() -> int:
    if storage._instance_lock is None:
        return 0
    pool = await storage.require_storage_ready()
    entries = await asyncio.to_thread(lambda: list(config.STAGING_DIR.iterdir()))
    folders, reservations = await _kept_for_later(pool)
    removed = 0
    for entry in entries:
        if entry.name in uploads.active_staging or entry.name in folders or entry.name.startswith(f".ready-{os.getpid()}-"):
            continue
        try:
            await storage.remove_upload_directory(entry)
            removed += 1
        except (OSError, RuntimeError) as exc:
            print(f"Unfinished upload {entry.name[:48]} could not be removed: {type(exc).__name__}: {exc}")

    prefix = db.db_config_cache.get("prefix", "") if db.db_config_cache else ""
    async with pool.acquire() as conn:
        async with conn.cursor() as cur:
            await cur.execute(f"SELECT `id` FROM `{prefix}upload_storage_reservations`")
            abandoned = [
                row[0] for row in await cur.fetchall() if row[0] not in uploads.active_reservations and row[0] not in reservations
            ]
            for reservation_id in abandoned:
                await cur.execute(
                    f"DELETE FROM `{prefix}upload_storage_reservations` WHERE `id` = %s",
                    (reservation_id,),
                )
    if removed or abandoned:
        print(f"Unfinished uploads discarded: folders={removed}, reservations={len(abandoned)}")
    return removed


QUIET_PART_SECONDS = 600
RUNNING_PART_SECONDS = 300
DONE_PART_SECONDS = 3600


@dataclass(slots=True)
class PartialUpload:
    id: str
    file_id: str
    folder: str
    file_name: str
    size: int
    received: int
    user_id: int | None
    ip_address: str
    upload_token: str | None
    reservation_id: str | None
    client_id: str | None
    live_row: int | None
    updated_at: int
    done_at: int | None
    drop_box_id: str | None

    @property
    def path(self) -> Path:
        return config.STAGING_DIR / self.folder / self.file_name


PARTIAL_COLUMNS = ", ".join(f"`{field.name}`" for field in dataclass_fields(PartialUpload))
part_digests: dict[str, tuple[int, "hashlib._Hash"]] = {}
part_locks: dict[str, asyncio.Lock] = {}
running_parts: dict[str, asyncio.Future] = {}


async def _write(pool, query: str, params: tuple) -> int:
    async with pool.acquire() as conn, conn.cursor() as cur:
        await cur.execute(query, params)
        return cur.rowcount


async def _kept_for_later(pool) -> tuple[set[str], set[str]]:
    async with pool.acquire() as conn, conn.cursor() as cur:
        await cur.execute(
            f"SELECT `folder`, `reservation_id`, `user_id`, `ip_address`, `received` "
            f"FROM `{db._tables()}upload_parts` WHERE `done_at` IS NULL"
        )
        rows = await cur.fetchall()
    for _folder, reservation_id, user_id, address, received in rows:
        if user_id is None and reservation_id:
            uploads.guest_uploads.setdefault(reservation_id, (addresses.throttle_key(address), db.safe_int(received)))
    return {row[0] for row in rows}, {row[1] for row in rows}


def _bytes_on_disk(path: Path) -> int:
    try:
        return path.stat().st_size
    except OSError:
        return -1


@asynccontextmanager
async def _partial_upload(pool, key: str | None):
    if not re.fullmatch(r"[a-f0-9]{64}", key or ""):
        raise HTTPException(status_code=404, detail="Unknown upload")
    upload_id = hashlib.sha256(key.encode()).hexdigest()
    if upload_id in running_parts:
        running_parts[upload_id].cancel()
    async with part_locks.setdefault(upload_id, asyncio.Lock()):
        async with pool.acquire() as conn, conn.cursor() as cur:
            await cur.execute(f"SELECT {PARTIAL_COLUMNS} FROM `{db._tables()}upload_parts` WHERE `id` = %s", (upload_id,))
            row = await cur.fetchone()
        if not row:
            part_locks.pop(upload_id, None)
            raise HTTPException(status_code=404, detail="Unknown upload")
        upload = PartialUpload(*row)
        if upload.done_at is None:
            on_disk = await asyncio.to_thread(_bytes_on_disk, upload.path)
            if on_disk < 0:
                await _drop_partial(pool, upload)
                raise HTTPException(status_code=404, detail="Unknown upload")
            upload.received = min(upload.received, on_disk)
        yield upload


async def _drop_partial(pool, upload: PartialUpload) -> None:
    await live_uploads.register_upload_end(upload.live_row)
    await uploads._abandon_upload(
        config.STAGING_DIR / upload.folder, upload.reservation_id, {"token": upload.upload_token} if upload.upload_token else None
    )
    await _write(pool, f"DELETE FROM `{db._tables()}upload_parts` WHERE `id` = %s", (upload.id,))
    part_digests.pop(upload.id, None)
    part_locks.pop(upload.id, None)


def _wrong_offset(upload: PartialUpload) -> JSONResponse:
    return JSONResponse({"detail": "Go on from another place", "code": "offset", "received": upload.received}, 412)


@router.post("/upload/start")
async def start_upload_in_parts(
    request: Request,
    x_filename: str = Header(None, alias="X-Filename"),
    x_upload_size: int = Header(0, alias="X-Upload-Size"),
    x_upload_token: str = Header(None, alias="X-Upload-Token"),
    x_upload_id: str = Header(None, alias="X-Upload-ID"),
):
    pool = await uploads._uploads_open()
    lifetime = settings.settings_cache["upload_resume_hours"] * 3600
    if lifetime <= 0:
        raise HTTPException(status_code=404, detail="Uploads in parts are off")
    client_ip, user_id, slot, limits, client_id = await uploads._admit_upload(request, pool, x_filename, x_upload_token, x_upload_id)
    staged = await uploads._open_staged_upload(
        pool, user_id, limits, x_filename, x_upload_size, client_ip, slot, client_id, lifetime + 3600
    )
    key = secrets.token_hex(32)
    now = int(time.time())
    try:
        await asyncio.to_thread((staged.folder / staged.name).touch)
        await _write(
            pool,
            f"INSERT INTO `{db._tables()}upload_parts` (`id`, `file_id`, `folder`, `file_name`, `size`, `user_id`, `ip_address`, "
            f"`upload_token`, `reservation_id`, `client_id`, `live_row`, `created_at`, `updated_at`, `drop_box_id`) "
            f"VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s)",
            (hashlib.sha256(key.encode()).hexdigest(), staged.file_id, staged.folder.name, staged.name, staged.size, user_id,
             client_ip, slot["token"] if staged.slot else None, staged.capacity, client_id, staged.live_row, now, now, slot["drop_box"]),
        )
    except BaseException as exc:
        await asyncio.shield(live_uploads.register_upload_end(staged.live_row))
        await uploads._give_up(staged, exc)
    uploads.active_staging.discard(staged.folder.name)
    return JSONResponse({"key": key, "received": 0, "part": settings.settings_cache["upload_part"], "expires_in": lifetime})


@router.get("/upload/part")
async def state_of_upload_in_parts(request: Request, x_upload_key: str = Header(None, alias="X-Upload-Key")):
    pool = await uploads._uploads_open()
    await refusals.enforce_ip_allowed(pool, addresses.request_client_ip(request))
    async with _partial_upload(pool, x_upload_key) as upload:
        return JSONResponse({"received": upload.size if upload.done_at else upload.received, "size": upload.size})


async def _hold_space(pool, upload: PartialUpload, limits: dict) -> None:
    async with pool.acquire() as conn, conn.cursor() as cur:
        await cur.execute(
            f"SELECT `size` FROM `{db._tables()}upload_storage_reservations` WHERE `id` = %s", (upload.reservation_id,)
        )
        row = await cur.fetchone()
    if not row or db.safe_int(row[0]) < upload.size:
        await uploads.reserve_upload_capacity(
            pool, upload.user_id, limits, upload.size, upload.ip_address,
            settings.settings_cache["upload_resume_hours"] * 3600 + 3600, upload.reservation_id, upload.received, upload.drop_box_id,
        )


async def _show_part(pool, upload: PartialUpload) -> None:
    async with pool.acquire() as conn, conn.cursor() as cur:
        await cur.execute(f"SELECT 1 FROM `{db._tables()}active_uploads` WHERE `id` = %s", (upload.live_row,))
        shown = await cur.fetchone()
    if not shown:
        upload.live_row = await live_uploads.register_upload_start(
            upload.ip_address, upload.file_name, upload.size, upload.user_id, upload.client_id
        )


def _flush_to_disk(path: Path) -> int:
    with path.open("r+b") as handle:
        os.fsync(handle.fileno())
        return os.fstat(handle.fileno()).st_size


async def _save_part(pool, upload: PartialUpload, incoming: uploads.Incoming, hashed: bool) -> None:
    now = int(time.time())
    upload.received = min(incoming.received, await asyncio.to_thread(_flush_to_disk, upload.path))
    if hashed and upload.received == incoming.received:
        part_digests[upload.id] = (upload.received, incoming.digest)
    await _write(
        pool,
        f"UPDATE `{db._tables()}upload_parts` SET `received` = %s, `live_row` = %s, `updated_at` = %s WHERE `id` = %s",
        (upload.received, upload.live_row, now, upload.id),
    )
    await _write(
        pool,
        f"UPDATE `{db._tables()}upload_storage_reservations` SET `expires_at` = %s WHERE `id` = %s",
        (now + settings.settings_cache["upload_resume_hours"] * 3600 + 3600, upload.reservation_id),
    )


@router.post("/upload/part")
async def receive_upload_part(
    request: Request,
    x_upload_key: str = Header(None, alias="X-Upload-Key"),
    x_upload_offset: int = Header(-1, alias="X-Upload-Offset"),
    content_length: int = Header(0, alias="Content-Length"),
):
    pool = await uploads._uploads_open()
    await refusals.enforce_ip_allowed(pool, addresses.request_client_ip(request))
    async with _partial_upload(pool, x_upload_key) as upload:
        if upload.done_at or x_upload_offset != upload.received:
            return _wrong_offset(upload)
        if content_length <= 0 or upload.received + content_length > upload.size:
            raise HTTPException(status_code=400, detail="The part does not fit the file")
        if time.time() - upload.updated_at > RUNNING_PART_SECONDS:
            await uploads._refuse_upload_during_maintenance(pool, upload.user_id)
        limits = await settings.get_user_group_limits(upload.user_id)
        await _hold_space(pool, upload, limits)
        try:
            await _show_part(pool, upload)
            position, digest = part_digests.pop(upload.id, (0, hashlib.sha256()))
            hashed = position == upload.received
            incoming = uploads.Incoming(live_row=upload.live_row, received=upload.received, digest=digest)
            storing = asyncio.ensure_future(uploads._store_body(
                request, upload.path, upload.size, max(0, db.safe_int(limits.get("limit_upload"), 0)), incoming, upload.received
            ))
            running_parts[upload.id] = storing
            uploads.active_staging.add(upload.folder)
            try:
                await storing
            except (ClientDisconnect, asyncio.CancelledError):
                if asyncio.current_task().cancelling():
                    raise
            finally:
                running_parts.pop(upload.id, None)
                try:
                    await asyncio.shield(_save_part(pool, upload, incoming, hashed))
                finally:
                    uploads.active_staging.discard(upload.folder)
        except uploads.UploadCancelled:
            await _drop_partial(pool, upload)
            return uploads._upload_cancelled_response()
        except OSError as exc:
            raise uploads._upload_failure(exc) from exc
        return JSONResponse({"received": upload.received})


def _part_delete_token(key: str, file_id: str) -> str:
    return hmac.new(key.encode(), f"delete:{file_id}".encode(), hashlib.sha256).hexdigest()[:32]


@router.post("/upload/finish")
async def finish_upload_in_parts(request: Request, x_upload_key: str = Header(None, alias="X-Upload-Key")):
    pool = await uploads._uploads_open()
    await refusals.enforce_ip_allowed(pool, addresses.request_client_ip(request))
    async with _partial_upload(pool, x_upload_key) as upload:
        delete_token = _part_delete_token(x_upload_key, upload.file_id)
        if not upload.done_at:
            if upload.received != upload.size:
                return _wrong_offset(upload)
            options = None if upload.drop_box_id else await uploads._upload_options(pool, request.headers)
            await _publish_parts(pool, upload, delete_token, options)
        return PlainTextResponse(
            content=f"{upload.file_id}:{delete_token}",
            headers={"X-File-Id": upload.file_id, "X-Delete-Token": delete_token},
        )


async def _publish_parts(pool, upload: PartialUpload, delete_token: str, options: dict | None) -> None:
    if upload.user_id:
        async with pool.acquire() as conn, conn.cursor() as cur:
            await cur.execute(f"SELECT 1 FROM `{db._tables()}users` WHERE `id` = %s AND `is_active` = 1", (upload.user_id,))
            if not await cur.fetchone():
                raise HTTPException(status_code=403, detail="User is inactive")
    uploads.active_staging.add(upload.folder)
    try:
        known = part_digests.get(upload.id)
        sha256 = known[1].hexdigest() if known else await asyncio.to_thread(storage._sha256_file, upload.path)
        stored = uploads.StoredFile(upload.file_id, delete_token, upload.file_name, filenames.guess_mime(upload.file_name), upload.size)
        await uploads._finish_publishing(uploads.commit_staged_upload(
            config.STAGING_DIR / upload.folder, config.UPLOADS_DIR / upload.file_id, upload.file_id, upload.file_name, stored.mime,
            stored.size, uploads.hash_delete_token(delete_token), upload.ip_address, upload.user_id, sha256, upload.id,
            options, upload.drop_box_id,
        ))
    except refusals.RefusedContent:
        await _drop_partial(pool, upload)
        raise
    finally:
        uploads.active_staging.discard(upload.folder)
    part_digests.pop(upload.id, None)
    await live_uploads.register_upload_end(upload.live_row)
    await uploads.release_upload_capacity(upload.reservation_id)
    await uploads._announce_upload(upload.user_id, stored, upload.drop_box_id)
    metrics.METRICS["uploads"] += 1


@router.post("/upload/cancel")
async def cancel_upload_in_parts(request: Request, x_upload_key: str = Header(None, alias="X-Upload-Key")):
    pool = await uploads._uploads_open()
    await refusals.enforce_ip_allowed(pool, addresses.request_client_ip(request))
    async with _partial_upload(pool, x_upload_key) as upload:
        if not upload.done_at:
            await _drop_partial(pool, upload)
    return JSONResponse({"success": True})


async def settle_quiet_uploads() -> int:
    pool = await storage.require_storage_ready()
    now = int(time.time())
    kept = max(QUIET_PART_SECONDS, settings.settings_cache["upload_resume_hours"] * 3600)
    async with pool.acquire() as conn, conn.cursor() as cur:
        await cur.execute(
            f"SELECT {PARTIAL_COLUMNS} FROM `{db._tables()}upload_parts` "
            f"WHERE (`done_at` IS NULL AND `updated_at` < %s) OR `done_at` < %s",
            (now - kept, now - DONE_PART_SECONDS),
        )
        over = [PartialUpload(*row) for row in await cur.fetchall()]
        await cur.execute(
            f"SELECT `id`, `reservation_id`, `received` FROM `{db._tables()}upload_parts` "
            f"WHERE `done_at` IS NULL AND `updated_at` < %s",
            (now - QUIET_PART_SECONDS,),
        )
        quiet = [row[1:] for row in await cur.fetchall() if row[0] not in running_parts]
        for reservation_id, received in quiet:
            await cur.execute(
                f"UPDATE `{db._tables()}upload_storage_reservations` SET `size` = %s WHERE `id` = %s AND `size` > %s",
                (received, reservation_id, received),
            )
            if reservation_id in uploads.guest_uploads:
                uploads.guest_uploads[reservation_id] = (uploads.guest_uploads[reservation_id][0], db.safe_int(received))
    dropped = 0
    for upload in over:
        if upload.id in running_parts:
            continue
        async with part_locks.setdefault(upload.id, asyncio.Lock()):
            unchanged = await _write(
                pool, f"DELETE FROM `{db._tables()}upload_parts` WHERE `id` = %s AND `updated_at` = %s", (upload.id, upload.updated_at)
            )
            if unchanged and upload.done_at is None:
                await _drop_partial(pool, upload)
                dropped += 1
        part_locks.pop(upload.id, None)
    if dropped:
        print(f"Unfinished uploads given up: {dropped}")
    return dropped
