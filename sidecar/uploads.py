import asyncio
import errno
import hashlib
import re
import secrets
import shutil
import time
from dataclasses import dataclass, field as dataclass_field
from pathlib import Path
from urllib.parse import unquote

import aiofiles
from fastapi import APIRouter, Header, HTTPException, Request
from fastapi.responses import JSONResponse, PlainTextResponse
from starlette.requests import ClientDisconnect

from . import (
    addresses, config, db, drop_boxes, filenames, live_uploads, metrics, refusals, settings, storage, transfers, webhooks,
)

router = APIRouter()


def generate_file_id() -> str:
    """A new file id: the upload time in hex plus 32 random bits."""
    timestamp = hex(int(time.time()))[2:]
    random_part = secrets.token_hex(4)
    return f"{timestamp}{random_part}"


def generate_delete_token() -> str:
    """A new delete token (only its digest is stored, see hash_delete_token)."""
    return secrets.token_hex(16)


def hash_delete_token(token: str) -> str:
    """128 random bits need no slow password hash. Read by FilePasswords::tokenMatches() in PHP."""
    return "sha256:" + hashlib.sha256(token.encode()).hexdigest()


def _upload_failure(exc: Exception) -> HTTPException:
    """Log why an upload broke and tell the client only that it did: the error names paths of the server."""
    if not isinstance(exc, ClientDisconnect):
        print(f"Upload failed: {type(exc).__name__}: {exc}")
    if isinstance(exc, OSError) and exc.errno in (errno.ENOSPC, errno.EDQUOT):
        return HTTPException(status_code=507, detail="Server storage limit reached")
    return HTTPException(status_code=500, detail="Upload failed")


async def authorize_upload_identity(token: str | None, ip: str):
    """Fail-closed decision about the upload token, without taking the upload slot yet."""
    if not token:
        return False, None, None
    pool = await storage.require_storage_ready()
    prefix = db.db_config_cache.get("prefix", "") if db.db_config_cache else ""
    now = int(time.time())
    try:
        async with pool.acquire() as conn:
            async with conn.cursor() as cur:
                await cur.execute(
                    f"SELECT `setting_key`, `setting_value` FROM `{prefix}settings` "
                    f"WHERE `setting_key` IN "
                    f"('recaptcha_token_lifetime','recaptcha_max_files_per_session_guest',"
                    f"'recaptcha_max_files_per_session_auth')"
                )
                policy = {str(key): value for key, value in await cur.fetchall()}

                lifetime = max(1, db.safe_int(policy.get("recaptcha_token_lifetime"), 120))
                await cur.execute(
                    f"SELECT `user_id`, `ip_address`, `drop_box_id` FROM `{prefix}upload_tokens` "
                    f"WHERE `token` = %s AND `created_at` > %s",
                    (token, now - lifetime * 60),
                )
                row = await cur.fetchone()
                if row and addresses.throttle_key(str(row[1])) == addresses.throttle_key(ip):
                    default_limit_key = (
                        "recaptcha_max_files_per_session_auth"
                        if row[0]
                        else "recaptcha_max_files_per_session_guest"
                    )
                    return True, (int(row[0]) if row[0] else None), {
                        "token": token,
                        "default_limit": max(0, db.safe_int(policy.get(default_limit_key), 0)),
                        "drop_box": row[2],
                    }
                # A supplied but invalid capability is never silently downgraded to guest.
                return False, None, None
    except HTTPException:
        raise
    except Exception as exc:
        print(f"Upload authorization unavailable: {type(exc).__name__}: {exc}")
        raise HTTPException(status_code=503, detail="Upload authorization unavailable")


async def reserve_upload_slot(reservation: dict | None, group_limits: dict | None) -> bool:
    """Atomically reserve one token/session slot after every size/quota precondition passed."""
    if not reservation:
        return False
    limit = max(0, db.safe_int(reservation.get("default_limit"), 0))
    if group_limits and db.safe_int(group_limits.get("max_files_per_session"), 0) > 0:
        limit = db.safe_int(group_limits.get("max_files_per_session"), 0)

    pool = await storage.require_storage_ready()
    prefix = db.db_config_cache.get("prefix", "") if db.db_config_cache else ""
    async with pool.acquire() as conn:
        async with conn.cursor() as cur:
            if limit > 0:
                await cur.execute(
                    f"UPDATE `{prefix}upload_tokens` SET `files_count` = `files_count` + 1 "
                    f"WHERE `token` = %s AND `files_count` < %s",
                    (reservation["token"], limit),
                )
            else:
                await cur.execute(
                    f"UPDATE `{prefix}upload_tokens` SET `files_count` = `files_count` + 1 "
                    f"WHERE `token` = %s",
                    (reservation["token"],),
                )
            if cur.rowcount != 1:
                raise HTTPException(status_code=429, detail="Upload session file limit reached")
    return True


async def release_upload_slot(reservation: dict | None):
    if not reservation:
        return
    try:
        pool = await db.get_db_pool()
        if not pool:
            return
        prefix = db.db_config_cache.get("prefix", "") if db.db_config_cache else ""
        async with pool.acquire() as conn:
            async with conn.cursor() as cur:
                await cur.execute(
                    f"UPDATE `{prefix}upload_tokens` "
                    f"SET `files_count` = GREATEST(`files_count` - 1, 0) "
                    f"WHERE `token` = %s",
                    (reservation["token"],),
                )
    except Exception as exc:
        print(f"Upload slot release failed: {type(exc).__name__}: {exc}")


active_staging: set[str] = set()
active_reservations: set[str] = set()
guest_uploads: dict[str, tuple[str, int]] = {}


async def _guest_bytes_today(cur, prefix: str, client_key: str) -> int:
    await cur.execute(
        f"SELECT `ip_address`, SUM(`transfer_size`) FROM `{prefix}traffic_logs` "
        f"WHERE `created_at` > %s AND `transfer_type` = 'upload' AND `user_id` IS NULL GROUP BY `ip_address`",
        (int(time.time()) - 86400,),
    )
    stored = sum(
        db.safe_int(size) for address, size in await cur.fetchall()
        if addresses.throttle_key(str(address or "")) == client_key
    )
    return stored + sum(size for key, size in guest_uploads.values() if key == client_key)


async def reserve_upload_capacity(
    pool,
    user_id: int | None,
    group_limits: dict | None,
    incoming_size: int,
    client_ip: str,
    lifetime: int = 24 * 3600,
    again: str | None = None,
    on_disk: int = 0,
    drop_box: str | None = None,
):
    """Reserve bytes atomically so concurrent uploads cannot all pass the same quota check."""
    prefix = db.db_config_cache.get("prefix", "") if db.db_config_cache else ""
    folder_limit_mb = settings.settings_cache["max_upload_folder_mb"]
    kept_free = settings.settings_cache["min_free_disk_mb"] * 1024 * 1024
    guest_daily = settings.settings_cache["guest_daily_upload_mb"] * 1024 * 1024
    reservation_id = again or secrets.token_hex(16)
    others, own = (" WHERE `id` <> %s", (again,)) if again else ("", ())
    lock_name = db.build_lock_name("upload-storage")
    conn = None
    locked = False
    try:
        conn = await pool.acquire()
        async with conn.cursor() as cur:
                await cur.execute("SELECT GET_LOCK(%s, 5)", (lock_name,))
                lock_row = await cur.fetchone()
                if not lock_row or db.safe_int(lock_row[0]) != 1:
                    raise HTTPException(status_code=503, detail="Upload capacity limiter is busy")
                locked = True
                await cur.execute("START TRANSACTION")
                now = int(time.time())
                reservations = f"{prefix}upload_storage_reservations"
                await cur.execute(
                    f"DELETE FROM `{reservations}` WHERE `expires_at` < %s",
                    (now,),
                )

                await cur.execute(
                    f"SELECT COALESCE(SUM(`size`), 0) FROM `{reservations}`{others}", own or None
                )
                reserved_global = db.safe_int((await cur.fetchone() or (0,))[0])
                if folder_limit_mb > 0:
                    await cur.execute(f"SELECT COALESCE(SUM(`size`), 0) FROM `{prefix}files`")
                    row = await cur.fetchone()
                    used = db.safe_int(row[0]) if row else 0
                    if (
                        used + reserved_global + incoming_size
                        > folder_limit_mb * 1024 * 1024
                    ):
                        raise HTTPException(status_code=507, detail="Server storage limit reached")
                if kept_free > 0:
                    free = (await asyncio.to_thread(shutil.disk_usage, config.UPLOADS_DIR)).free
                    if free - reserved_global - incoming_size + on_disk < kept_free:
                        print(f"Upload refused: {free // (1024 * 1024)} MiB free, "
                              f"{kept_free // (1024 * 1024)} MiB is kept free")
                        raise HTTPException(status_code=507, detail="Server storage limit reached")

                if not user_id and guest_daily > 0:
                    client_key = addresses.throttle_key(client_ip)
                    counted = guest_uploads.get(again, ("", 0))
                    before = await _guest_bytes_today(cur, prefix, client_key) - (counted[1] if counted[0] == client_key else 0)
                    if before + incoming_size > guest_daily:
                        raise HTTPException(status_code=507, detail="Daily guest limit reached")

                if user_id:
                    await cur.execute(
                        f"SELECT `storage_limit` FROM `{prefix}users` "
                        f"WHERE `id` = %s AND `is_active` = 1",
                        (user_id,),
                    )
                    row = await cur.fetchone()
                    if not row:
                        raise HTTPException(status_code=403, detail="User is inactive")
                    limit = db.safe_int(row[0])
                    if limit <= 0 and group_limits:
                        limit = db.safe_int(group_limits.get("storage_quota_mb"), 0) * 1024 * 1024
                    if limit > 0:
                        await cur.execute(
                            f"SELECT COALESCE(SUM(`size`), 0) FROM `{prefix}files` "
                            f"WHERE `user_id` = %s",
                            (user_id,),
                        )
                        usage_row = await cur.fetchone()
                        used = db.safe_int(usage_row[0]) if usage_row else 0
                        await cur.execute(
                            f"SELECT COALESCE(SUM(`size`), 0) FROM `{reservations}` "
                            f"WHERE `user_id` = %s{' AND `id` <> %s' if again else ''}",
                            (user_id, *own),
                        )
                        reserved_user = db.safe_int((await cur.fetchone() or (0,))[0])
                        if used + reserved_user + incoming_size > limit:
                            raise HTTPException(status_code=507, detail="Storage quota exceeded")

                if drop_box:
                    await drop_boxes.refuse_when_closed_or_full(cur, drop_box, incoming_size, reservation_id)
                await cur.execute(
                    f"INSERT INTO `{reservations}` "
                    f"(`id`, `user_id`, `size`, `expires_at`, `created_at`, `drop_box_id`) "
                    f"VALUES (%s, %s, %s, %s, %s, %s) "
                    f"ON DUPLICATE KEY UPDATE `size` = VALUES(`size`), `expires_at` = VALUES(`expires_at`)",
                    (reservation_id, user_id, incoming_size, now + lifetime, now, drop_box),
                )
                active_reservations.add(reservation_id)
                await cur.execute("COMMIT")
                if not user_id:
                    guest_uploads[reservation_id] = (addresses.throttle_key(client_ip), incoming_size)
                return reservation_id
    except HTTPException:
        if conn is not None:
            try:
                await conn.rollback()
            except Exception:
                pass
        raise
    except Exception as exc:
        active_reservations.discard(reservation_id)
        if conn is not None:
            try:
                await conn.rollback()
            except Exception:
                pass
        print(f"Upload capacity check failed: {type(exc).__name__}: {exc}")
        raise HTTPException(status_code=503, detail="Upload capacity unavailable")
    finally:
        if conn is not None:
            try:
                if locked:
                    async with conn.cursor() as cur:
                        await cur.execute("SELECT RELEASE_LOCK(%s)", (lock_name,))
            except Exception:
                pass
            finally:
                pool.release(conn)


async def release_upload_capacity(reservation_id: str | None):
    """Release an upload byte reservation after commit, refusal or disconnect."""
    if not reservation_id:
        return
    guest_uploads.pop(reservation_id, None)
    active_reservations.discard(reservation_id)
    try:
        pool = await db.get_db_pool()
        if not pool:
            return
        prefix = db.db_config_cache.get("prefix", "") if db.db_config_cache else ""
        async with pool.acquire() as conn:
            async with conn.cursor() as cur:
                await cur.execute(
                    f"DELETE FROM `{prefix}upload_storage_reservations` WHERE `id` = %s",
                    (reservation_id,),
                )
    except Exception as exc:
        print(f"Upload capacity release failed: {type(exc).__name__}: {exc}")


async def _refuse_upload_during_maintenance(pool, user_id: int | None) -> None:
    if settings.settings_cache['maintenance']:
        async with pool.acquire() as conn, conn.cursor() as cur:
            await refusals.refuse_during_maintenance(cur, (db.db_config_cache or {}).get("prefix", ""), user_id)


async def _refuse_blocked_content(pool, prefix: str, sha256: str, user_id: int | None, client_ip: str) -> None:
    async with pool.acquire() as conn:
        async with conn.cursor() as cur:
            await cur.execute(f"SELECT 1 FROM `{prefix}blocked_hashes` WHERE `sha256` = %s", (sha256,))
            if not await cur.fetchone():
                return
            await cur.execute(
                f"UPDATE `{prefix}blocked_hashes` SET `attempts` = `attempts` + 1, `last_attempt_at` = %s, "
                f"`last_user_id` = %s, `last_ip` = %s WHERE `sha256` = %s",
                (int(time.time()), user_id, client_ip, sha256),
            )
    raise refusals.RefusedContent(status_code=403, detail="This file breaks the rules of this site and is not accepted")


async def commit_staged_upload(
    staging_dir: Path,
    final_dir: Path,
    file_id: str,
    filename: str,
    mime_type: str,
    received_size: int,
    hashed_token: str,
    client_ip: str,
    user_id: int | None,
    storage_sha256: str,
    partial_id: str | None = None,
    options: dict | None = None,
    drop_box: str | None = None,
):
    """Publish filesystem bytes and their DB row as one externally visible operation."""
    pool = await storage.require_storage_ready()
    prefix = db.db_config_cache.get("prefix", "") if db.db_config_cache else ""
    published = False
    try:
        await _refuse_blocked_content(pool, prefix, storage_sha256, user_id, client_ip)
        if not await asyncio.to_thread(
            storage._seal_staged_upload,
            staging_dir,
            filename,
            received_size,
            storage_sha256,
        ):
            raise RuntimeError("storage manifest could not be written")
        async with pool.acquire() as conn:
            await conn.begin()
            try:
                now = int(time.time())
                shared = dict(options or {})
                if "expiry_days" in shared:
                    days = shared.pop("expiry_days")
                    shared["expires_at"] = now + days * 86400 if days else None
                async with conn.cursor() as cur:
                    await cur.execute(
                        f"INSERT INTO `{prefix}files` "
                        f"(`id`,`original_name`,`mime_type`,`size`,`delete_token`,`uploaded_at`,"
                        f"`uploaded_ip`,`downloads`,`user_id`,`sha256`{''.join(f',`{column}`' for column in shared)}) "
                        f"VALUES (%s,%s,%s,%s,%s,%s,%s,0,%s,%s{',%s' * len(shared)})",
                        (
                            file_id,
                            filename,
                            mime_type,
                            received_size,
                            hashed_token,
                            now,
                            client_ip,
                            user_id,
                            storage_sha256,
                            *shared.values(),
                        ),
                    )
                    await transfers.log_traffic(
                        client_ip,
                        received_size,
                        "upload",
                        file_id,
                        user_id,
                        cursor=cur,
                    )
                    if drop_box:
                        await drop_boxes.put_in(cur, drop_box, file_id)
                    if partial_id:
                        await cur.execute(
                            f"UPDATE `{prefix}upload_parts` SET `done_at` = %s, `updated_at` = %s WHERE `id` = %s",
                            (int(time.time()), int(time.time()), partial_id),
                        )
                await asyncio.to_thread(staging_dir.replace, final_dir)
                published = True
                await conn.commit()
            except Exception:
                await conn.rollback()
                raise
    except Exception as exc:
        if isinstance(exc, refusals.RefusedContent) or not partial_id:
            await storage.remove_upload_directory(final_dir if published else staging_dir)
        elif published:
            await asyncio.to_thread(final_dir.replace, staging_dir)
        if isinstance(exc, refusals.RefusedContent):
            raise
        print(f"Upload publish failed: {type(exc).__name__}: {exc}")
        raise HTTPException(status_code=503, detail="Upload could not be committed")


class UploadCancelled(Exception):
    pass


@dataclass(slots=True)
class StoredFile:
    id: str
    delete_token: str
    name: str
    mime: str
    size: int


@dataclass(slots=True)
class Incoming:
    live_row: int | None = None
    received: int = 0
    reported_at: float = 0.0
    digest: "hashlib._Hash" = dataclass_field(default_factory=hashlib.sha256)


async def _uploads_open():
    pool = await storage.require_storage_ready()
    await settings.update_settings()
    if not settings.settings_cache.get("checked_at") or settings.settings_cache.get("blocked_extensions") is None:
        raise HTTPException(status_code=503, detail="Upload settings unavailable")
    return pool


def largest_allowed_file(limits: dict) -> int:
    group = max(0, db.safe_int(limits.get("max_file_size_mb"), 0)) * 1024 * 1024
    return min(settings.settings_cache["max_file_size"], group) if group else settings.settings_cache["max_file_size"]


async def _store_body(
    request: Request, path: Path, largest: int, limit_Bps: int, incoming: Incoming, offset: int | None = None
) -> None:
    source = request.stream()
    if limit_Bps > 0:
        source = transfers.throttled_iterator(source, limit_Bps)
    async with aiofiles.open(path, "wb" if offset is None else "r+b") as target:
        if offset is not None:
            await target.seek(offset)
            await target.truncate()
        async for chunk in source:
            await target.write(chunk)
            incoming.digest.update(chunk)
            incoming.received += len(chunk)
            if incoming.received > largest:
                raise HTTPException(status_code=413, detail="File too large")
            # At most once a second: the progress and the check for an administrator's kill.
            now = time.time()
            if incoming.live_row and now - incoming.reported_at >= 1.0:
                incoming.reported_at = now
                await live_uploads.update_upload_progress(incoming.live_row, incoming.received)
                if await live_uploads.upload_was_killed(incoming.live_row):
                    config.info_log(f"Upload {incoming.live_row} severed by admin")
                    raise UploadCancelled


async def _abandon_upload(staging_dir: Path, capacity: str, slot: dict | None) -> None:
    try:
        await storage.remove_upload_directory(staging_dir)
    except (OSError, RuntimeError) as exc:
        print(f"Unfinished upload could not be removed: {type(exc).__name__}: {exc}")
    await release_upload_slot(slot)
    await release_upload_capacity(capacity)


@dataclass(slots=True)
class StagedUpload:
    file_id: str
    folder: Path
    name: str
    size: int
    capacity: str
    slot: dict | None = None
    live_row: int | None = None


async def _open_staged_upload(
    pool,
    user_id: int | None,
    limits: dict,
    name: str,
    declared_size: int,
    client_ip: str,
    slot: dict | None,
    client_upload_id: str | None,
    lifetime: int = 24 * 3600,
) -> StagedUpload:
    largest = largest_allowed_file(limits)
    if declared_size > largest:
        raise HTTPException(status_code=413, detail=f"File too large (Max {largest / 1024 / 1024:.0f} MiB)")
    if declared_size <= 0:
        raise HTTPException(status_code=400, detail="Empty file")

    filename = await filenames.sanitize_filename_async(unquote(name))
    file_id = generate_file_id()
    while (config.UPLOADS_DIR / file_id).exists() or any(config.STAGING_DIR.glob(file_id + "-*")):
        file_id = generate_file_id()
    capacity = await reserve_upload_capacity(
        pool, user_id, limits, declared_size, client_ip, lifetime, drop_box=(slot or {}).get("drop_box")
    )
    staged = StagedUpload(file_id, config.STAGING_DIR / f"{file_id}-{secrets.token_hex(8)}", filename, declared_size, capacity)
    active_staging.add(staged.folder.name)
    try:
        staged.folder.mkdir(parents=False, exist_ok=False)
        if await reserve_upload_slot(slot, limits):
            staged.slot = slot
        staged.live_row = await live_uploads.register_upload_start(client_ip, filename, declared_size, user_id, client_upload_id)
    except BaseException as exc:
        await _give_up(staged, exc)
    return staged


async def _give_up(staged: StagedUpload, exc: BaseException):
    try:
        await asyncio.shield(_abandon_upload(staged.folder, staged.capacity, staged.slot))
    finally:
        active_staging.discard(staged.folder.name)
    if isinstance(exc, (HTTPException, UploadCancelled)) or not isinstance(exc, Exception):
        raise exc
    raise _upload_failure(exc) from exc


async def _finish_publishing(publishing) -> None:
    task = asyncio.ensure_future(publishing)
    try:
        await asyncio.shield(task)
    except asyncio.CancelledError:
        await asyncio.wait({task})
        raise


async def receive_file(
    request: Request,
    pool,
    user_id: int | None,
    limits: dict,
    name: str,
    declared_size: int,
    client_ip: str,
    slot: dict | None = None,
    client_upload_id: str | None = None,
    options: dict | None = None,
) -> StoredFile:
    staged = await _open_staged_upload(
        pool, user_id, limits, name, declared_size, client_ip, slot, client_upload_id
    )
    drop_box = (slot or {}).get("drop_box")
    incoming = Incoming(live_row=staged.live_row)
    try:
        cancelled = False
        try:
            await _store_body(
                request, staged.folder / staged.name, largest_allowed_file(limits),
                max(0, db.safe_int(limits.get("limit_upload"), 0)), incoming,
            )
        except UploadCancelled:
            cancelled = True
            raise
        finally:
            await asyncio.shield(live_uploads.register_upload_end(incoming.live_row, cancelled, incoming.received))
        if incoming.received != declared_size:
            raise HTTPException(
                status_code=400,
                detail=f"Size mismatch: expected {declared_size}, got {incoming.received}",
            )

        delete_token = generate_delete_token()
        stored = StoredFile(staged.file_id, delete_token, staged.name, filenames.guess_mime(staged.name), incoming.received)
        await _finish_publishing(commit_staged_upload(
            staged.folder, config.UPLOADS_DIR / staged.file_id, staged.file_id, staged.name, stored.mime, stored.size,
            hash_delete_token(delete_token), client_ip, user_id, incoming.digest.hexdigest(), options=options, drop_box=drop_box,
        ))
    except BaseException as exc:
        await _give_up(staged, exc)
    active_staging.discard(staged.folder.name)
    await release_upload_capacity(staged.capacity)
    await _announce_upload(user_id, stored, drop_box)
    return stored


async def _announce_upload(user_id: int | None, stored: StoredFile, drop_box: str | None = None) -> None:
    if drop_box:
        await drop_boxes.tell_owner(drop_box)
    await webhooks.enqueue_webhook_event(
        user_id,
        'upload',
        {'file': {'id': stored.id, 'name': stored.name, 'mime': stored.mime, 'size': stored.size}},
    )


def _upload_cancelled_response() -> JSONResponse:
    # The browser stops sending when it sees this state, so the rest of the request is not read.
    return JSONResponse(
        status_code=409,
        content={"detail": "Upload cancelled by an administrator", "code": "cancelled"},
    )


UPLOAD_PASSWORD_SECONDS = 86400


def sharing_options(headers) -> dict:
    def number(name: str, highest: int) -> int:
        value = headers.get(name, "").strip()
        if value and not (value.isascii() and value.isdigit() and len(value) < 11 and int(value) <= highest):
            raise HTTPException(status_code=400, detail=f"{name} takes a whole number from 0 to {highest}")
        return int(value or 0)

    def word(name: str, words: dict[str, object]):
        value = headers.get(name, "").strip().lower()
        if value not in words:
            raise HTTPException(status_code=400, detail=f"{name} takes one of: {', '.join(filter(None, words))}")
        return words[value]

    return {
        "expiry_days": number("X-Expiry-Days", 36500),
        "max_downloads": number("X-Max-Downloads", 2_147_483_647) or None,
        "one_time": word("X-One-Time", {"": 0, "0": 0, "false": 0, "1": 1, "true": 1}),
        "on_limit_action": word("X-On-Limit-Action", {"": "keep", "keep": "keep", "delete": "delete"}),
    }


async def _upload_options(pool, headers) -> dict | None:
    options = sharing_options(headers)
    key = headers.get("X-Upload-Password", "")
    if key:
        async with pool.acquire() as conn, conn.cursor() as cur:
            await cur.execute(
                f"SELECT `password_hash` FROM `{db._tables()}upload_passwords` WHERE `id` = %s AND `created_at` > %s",
                (hashlib.sha256(key.encode()).hexdigest(), int(time.time()) - UPLOAD_PASSWORD_SECONDS),
            )
            row = await cur.fetchone()
        if not row:
            raise refusals.PasswordForgotten(status_code=403, detail="Give the password for this file again")
        options["password_hash"] = str(row[0])
    chosen = any(options.get(name) for name in ("expiry_days", "max_downloads", "one_time", "password_hash"))
    return options if chosen else None


async def _admit_upload(request: Request, pool, x_filename: str | None, x_upload_token: str | None, x_upload_id: str | None):
    if not x_filename:
        raise HTTPException(status_code=400, detail="Missing filename header")

    client_ip = addresses.request_client_ip(request)
    await refusals.enforce_ip_allowed(pool, client_ip)
    token_valid, user_id, slot = await authorize_upload_identity(x_upload_token, client_ip)
    if not token_valid:
        raise HTTPException(status_code=403, detail="Invalid or missing upload token. Please verify reCAPTCHA.")
    await _refuse_upload_during_maintenance(pool, user_id)

    limits = await settings.get_user_group_limits(user_id)
    client_upload_id = (
        x_upload_id.lower() if x_upload_id and re.fullmatch(r"[a-fA-F0-9]{32}", x_upload_id) else None
    )
    return client_ip, user_id, slot, limits, client_upload_id


@router.post("/upload")
async def stream_upload(
    request: Request,
    x_filename: str = Header(None, alias="X-Filename"),
    content_length: int = Header(0, alias="Content-Length"),
    x_upload_token: str = Header(None, alias="X-Upload-Token"),
    x_upload_id: str = Header(None, alias="X-Upload-ID"),
):
    """Upload endpoint: streams request data directly to disk."""
    pool = await _uploads_open()
    client_ip, user_id, slot, limits, client_upload_id = await _admit_upload(
        request, pool, x_filename, x_upload_token, x_upload_id
    )
    options = None if slot["drop_box"] else await _upload_options(pool, request.headers)
    try:
        stored = await receive_file(
            request, pool, user_id, limits, x_filename, content_length, client_ip, slot, client_upload_id, options
        )
    except UploadCancelled:
        return _upload_cancelled_response()
    metrics.METRICS["uploads"] += 1
    return PlainTextResponse(
        content=f"{stored.id}:{stored.delete_token}",
        headers={"X-File-Id": stored.id, "X-Delete-Token": stored.delete_token},
    )
