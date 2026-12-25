import asyncio
import hashlib
import os
import time
from dataclasses import dataclass
from pathlib import Path

from fastapi import APIRouter, BackgroundTasks, HTTPException, Request
from fastapi.responses import StreamingResponse

from . import addresses, config, db, download_tokens, filenames, refusals, settings, storage, transfers

router = APIRouter()

try:
    CI_PREBODY_DELAY_SECONDS = (
        max(
            0,
            min(5_000, int(os.getenv("FILEHOST_CI_PREBODY_DELAY_MS", "0"))),
        ) / 1000
        if os.getenv("FILEHOST_CI_SMOKE") == "1"
        else 0
    )
except (TypeError, ValueError):
    CI_PREBODY_DELAY_SECONDS = 0


@dataclass(slots=True)
class FileTransfer:
    file_id: str
    name: str
    mime: str
    size: int
    path: Path
    range_spec: tuple[int, int] | None
    limit_Bps: int
    user_id: int | None
    owner_id: int | None
    active_id: int
    reservation_id: str
    etag: str
    in_parts: bool


@router.get("/download")
async def download_file(token: str, request: Request, background_tasks: BackgroundTasks):
    """Stream a full or Range download with bounded memory and an administrative kill check."""
    client_ip = addresses.request_client_ip(request)
    token_fingerprint = hashlib.sha256(token.encode()).hexdigest()[:12]

    try:
        await settings.update_settings()
    except Exception as e:
        print(f"❌ update_settings error: {e}")
        raise HTTPException(status_code=503, detail="Settings unavailable")
    
    pool = await storage.require_storage_ready()
    transfer_state = {"interrupted": False}

    async def reserve(cur, prefix, locks) -> FileTransfer:
        claim = await download_tokens._load_download_token(cur, prefix, token, client_ip)
        if not claim:
            raise HTTPException(status_code=403, detail="Invalid token")
        file_id, user_id = claim.resource_id, claim.user_id
        await refusals.refuse_during_maintenance(cur, prefix, user_id)
        # An outdated schema is a readiness failure, never a reason to skip expiry, limits or one-time links.
        await cur.execute(
            f"SELECT `original_name`, `mime_type`, `size`, `expires_at`, `max_downloads`, `downloads`, "
            f"`one_time`, `consumed_at`, `consume_reservation_id`, `user_id` "
            f"FROM `{prefix}files` WHERE `id` = %s FOR UPDATE",
            (file_id,),
        )
        row = await cur.fetchone()
        if not row:
            raise HTTPException(status_code=404, detail="File info not found")
        name, mime, size, expires_at, max_downloads, downloads, one_time, consumed_at, consumer, owner_id = row
        size = db.safe_int(size)
        effects = []
        limited = False
        if not download_tokens._is_owner(user_id, owner_id):
            limited = bool(max_downloads or one_time)
            counter, single = ("counter", "file", file_id), ("one_time", "file", file_id)
            effects = [counter, single] if one_time else [counter]
            if expires_at and int(expires_at) < int(time.time()):
                raise HTTPException(status_code=410, detail="This link has expired")
            if max_downloads and counter not in claim.spent and not await download_tokens._downloads_left(
                cur, prefix, "file", file_id, downloads, max_downloads, size, claim.fingerprint
            ):
                raise HTTPException(status_code=410, detail="Download limit reached")
            if one_time and single not in claim.spent and (consumed_at is not None or consumer is not None):
                raise HTTPException(status_code=410, detail="This one-time link has already been used")

        path = await storage.resolve_storage_file(file_id, str(name), size)
        if not path:
            raise HTTPException(status_code=404, detail="File content missing")
        etag = await storage._storage_etag(path)
        same_file = request.headers.get("if-range", etag).strip() == etag
        range_spec = transfers.parse_single_range_header(request.headers.get("range", "") if same_file else "", size)
        first, last = range_spec or (0, size - 1)
        expected = last - first + 1
        if not (
            claim.may_finish(size, first, expected)
            if limited and claim.used
            else claim.is_current() and claim.sent + expected <= download_tokens.TOKEN_COPIES * size
        ):
            raise HTTPException(status_code=403, detail="Invalid token")
        limits = await settings.get_user_group_limits(user_id, cur)
        active_id, reservation_id = await download_tokens._reserve_transfer(
            cur, prefix, locks, client_ip, limits, "file", file_id, claim, effects, expected, limited,
        )
        return FileTransfer(
            file_id=file_id, name=str(name), mime=mime or "application/octet-stream", size=size, path=path,
            range_spec=range_spec, limit_Bps=max(0, db.safe_int(limits.get("limit_download"), 0)), user_id=user_id,
            owner_id=owner_id, active_id=active_id, reservation_id=reservation_id, etag=etag,
            in_parts=not limited and settings.settings_cache["download_resume_hours"] > 0,
        )

    def register(transfer: FileTransfer) -> None:
        # Registered as soon as the reservation is durable: the accounting middleware settles it whatever happens next.
        request.scope["filehost.traffic"] = {
            "ip": client_ip,
            "file_id": transfer.file_id,
            "user_id": transfer.user_id,
            "active_id": transfer.active_id,
            "reservation_id": transfer.reservation_id,
            "transfer_state": transfer_state,
            "completion": {
                "kind": "file",
                "resource_id": transfer.file_id,
                "file_ids": [transfer.file_id],
                "viewer_id": transfer.user_id,
                "owner_id": transfer.owner_id,
                "name": transfer.name,
                "mime": transfer.mime,
                "size": transfer.size,
            },
        }

    transfer = await download_tokens._in_download_transaction(pool, reserve, register)
    original_name, file_size, active_id = transfer.name, transfer.size, transfer.active_id

    # Works only in the isolated container of the CI.
    if (
        CI_PREBODY_DELAY_SECONDS > 0
        and request.headers.get("x-filehost-ci-prebody") == "1"
    ):
        await asyncio.sleep(CI_PREBODY_DELAY_SECONDS)
    background_tasks.add_task(transfers.register_download_end, active_id)

    headers = {
        "Content-Disposition": filenames._content_disposition("attachment", original_name),
        "Content-Length": str(file_size),
        "X-Content-Type-Options": "nosniff",
    }
    if transfer.etag:
        headers["ETag"] = transfer.etag
    if transfer.in_parts:
        headers["Accept-Ranges"] = "bytes"

    # The token only by its fingerprint, and never the visitor's file name.
    config.info_log(f"Download {token_fingerprint}: file {transfer.file_id}")
    status_code = 200
    range_start = 0
    range_end = None
    if transfer.range_spec is not None:
        range_start, range_end = transfer.range_spec
        headers["Content-Range"] = f"bytes {range_start}-{range_end}/{file_size}"
        headers["Content-Length"] = str(range_end - range_start + 1)
        status_code = 206
    # A generator that is not read to its end never runs its exit: the descriptor leaks, and on Windows
    # the file cannot be deleted. Closing it here is what guarantees the exit.
    reader = transfers.throttled_file_reader(
        transfer.path,
        transfer.limit_Bps,
        active_id,
        range_start,
        range_end,
        transfer_state,
    )
    background_tasks.add_task(transfers.close_stream_reader, reader)

    return StreamingResponse(
        reader,
        status_code=status_code,
        media_type=transfer.mime,
        headers=headers,
    )
