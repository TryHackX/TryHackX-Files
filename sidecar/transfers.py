import asyncio
import re
import time
from pathlib import Path

import aiofiles
from fastapi import HTTPException

from . import accounting, config, db, metrics, notifications, webhooks

DOWNLOAD_HEARTBEAT_SECONDS = max(1.0, min(15.0, accounting.DOWNLOAD_LEASE_SECONDS / 3))
# How often a running download looks for an administrator's kill (one indexed read).
KILL_CHECK_SECONDS = 1.0


async def _emit_completed_download_side_effects(context: dict) -> None:
    """Publish best-effort observability only after the durable completion commit."""
    completion = context.get("completion")
    if not isinstance(completion, dict):
        return
    kind = completion.get("kind")
    resource_id = str(completion.get("resource_id") or "")
    await notifications.remember_last_download(completion.get("file_ids") or [])
    if kind == "file" and resource_id:
        await notifications.notify_file_download(
            resource_id,
            completion.get("viewer_id"),
            completion.get("owner_id"),
            completion.get("name"),
        )
        await webhooks.enqueue_webhook_event(
            completion.get("owner_id"),
            "download",
            {
                "file": {
                    "id": resource_id,
                    "name": completion.get("name"),
                    "mime": completion.get("mime"),
                    "size": completion.get("size"),
                }
            },
        )
        metrics.METRICS["downloads"] += 1
    elif kind == "collection" and resource_id:
        await notifications.notify_collection_download(
            resource_id,
            completion.get("viewer_id"),
            completion.get("owner_id"),
            completion.get("name"),
        )
        metrics.METRICS["collection_zips"] += 1


async def _finalize_download_context(
    context: dict,
    terminal_state: str,
    sent_bytes: int,
) -> None:
    reservation_id = str(context.get("reservation_id") or "")
    delivered = (context.get("transfer_state") or {}).get("delivered") or ()
    try:
        whole = await accounting.finish_download_reservation(reservation_id, terminal_state, sent_bytes, delivered)
    except Exception as exc:
        if terminal_state != "completed":
            raise
        # The bytes that did leave are charged now, not when the reaper finds the row.
        print(
            f"⚠️  Download {reservation_id[:12]} could not be completed "
            f"({type(exc).__name__}: {exc}); settling it as released"
        )
        await accounting.finish_download_reservation(reservation_id, "released", sent_bytes, delivered)
        return
    if whole:
        await _emit_completed_download_side_effects(context)


class ActualTransferAccountingMiddleware:
    """Record response body bytes accepted by ASGI instead of a promised file size."""

    def __init__(self, app):
        self.app = app

    async def __call__(self, scope, receive, send):
        if scope.get("type") != "http":
            await self.app(scope, receive, send)
            return

        sent_bytes = 0
        response_status = 500
        response_content_length = None
        response_body_finished = False
        heartbeat_task = None
        reservation_started = False
        finished_normally = False

        async def renew_lease_periodically():
            # A timer of its own: one send to a slow client may last longer than the whole lease.
            while True:
                await asyncio.sleep(DOWNLOAD_HEARTBEAT_SECONDS)
                context = scope.get("filehost.traffic") or {}
                active_id = db.safe_int(context.get("active_id"), 0)
                if active_id:
                    await heartbeat_download(
                        active_id,
                        str(context.get("reservation_id") or ""),
                        sent_bytes,
                    )

        async def counted_send(message):
            nonlocal sent_bytes, response_status, response_content_length
            nonlocal response_body_finished, heartbeat_task, reservation_started
            if message.get("type") == "http.response.start":
                response_status = db.safe_int(message.get("status"), 500)
                for raw_name, raw_value in message.get("headers") or []:
                    if raw_name.lower() == b"content-length":
                        try:
                            response_content_length = max(0, int(raw_value))
                        except (TypeError, ValueError):
                            response_content_length = None
                        break
            await send(message)
            if (
                message.get("type") == "http.response.body"
                and 200 <= response_status < 400
            ):
                sent_bytes += len(message.get("body") or b"")
                if not message.get("more_body", False):
                    response_body_finished = True
            elif (
                message.get("type") == "http.response.pathsend"
                and 200 <= response_status < 400
            ):
                sent_bytes += max(0, db.safe_int(response_content_length, 0))
                response_body_finished = True
            context = scope.get("filehost.traffic") or {}
            active_id = db.safe_int(context.get("active_id"), 0)
            reservation_id = str(context.get("reservation_id") or "")
            if (
                reservation_id
                and not reservation_started
                and message.get("type") == "http.response.body"
                and len(message.get("body") or b"") > 0
                and 200 <= response_status < 400
            ):
                await accounting.mark_download_reservation_started(reservation_id)
                reservation_started = True
            if active_id and heartbeat_task is None:
                await heartbeat_download(active_id, reservation_id, sent_bytes)
                heartbeat_task = asyncio.create_task(renew_lease_periodically())

        try:
            await self.app(scope, receive, counted_send)
            finished_normally = True
        finally:
            if heartbeat_task is not None:
                # A late renewal does nothing: both sides check that the reservation is still open.
                heartbeat_task.cancel()
            context = scope.get("filehost.traffic")
            if context and sent_bytes > 0 and 200 <= response_status < 400:
                await log_traffic(
                    str(context.get("ip") or "unknown"),
                    sent_bytes,
                    "download",
                    context.get("file_id"),
                    context.get("user_id"),
                )
            reservation_id = str((context or {}).get("reservation_id") or "")
            if reservation_id:
                interrupted = bool(
                    (context.get("transfer_state") or {}).get("interrupted")
                )
                if response_content_length is not None:
                    # Every promised byte was handed over, and that is the end of the download: Apache hangs up as soon as
                    # Content-Length is met, before the closing empty message.
                    body_complete = sent_bytes == response_content_length
                else:
                    # Chunked: only the closing chunk tells the client that the body is over.
                    body_complete = finished_normally and response_body_finished
                response_complete = (
                    200 <= response_status < 400
                    and not interrupted
                    and body_complete
                )
                terminal_state = (
                    "completed" if response_complete else "released"
                )
                try:
                    await asyncio.shield(
                        _finalize_download_context(
                            context,
                            terminal_state,
                            sent_bytes,
                        )
                    )
                except Exception as exc:
                    print(
                        f"⚠️  Download reservation finalization failed "
                        f"({reservation_id[:12]}): {type(exc).__name__}"
                    )


async def throttled_iterator(iterator, limit_Bps: int):
    """Pass an upload on at `limit_Bps` bytes per second."""
    
    limit_Bps = max(1024, int(limit_Bps))
    bytes_in_window = 0
    window_start = time.monotonic()
    window_size = 0.1
    bytes_per_window = limit_Bps * window_size
    
    async for chunk in iterator:
        yield chunk
        bytes_in_window += len(chunk)
        
        while bytes_in_window >= bytes_per_window:
            elapsed = time.monotonic() - window_start
            if elapsed < window_size:
                await asyncio.sleep(window_size - elapsed)
            
            bytes_in_window -= bytes_per_window
            window_start = time.monotonic()


async def download_was_killed(active_id: int) -> bool:
    """Has an administrator ended this download? Reads only: the lease is renewed by heartbeat_download()."""
    if not active_id:
        return False
    pool = await db.get_db_pool()
    if not pool:
        return False
    try:
        prefix = db.db_config_cache.get('prefix', '') if db.db_config_cache else ''
        table = f"{prefix}active_downloads"
        async with pool.acquire() as conn:
            async with conn.cursor() as cur:
                await cur.execute(
                    f"SELECT 1 FROM `{table}` "
                    f"WHERE `id` = %s AND `instance_id` = %s LIMIT 1",
                    (active_id, config.INSTANCE_ID),
                )
                return await cur.fetchone() is None
    except Exception:
        return False


async def heartbeat_download(
    active_id: int,
    reservation_id: str = "",
    bytes_sent: int = 0,
) -> bool:
    """Refresh a live transfer lease; false means it was killed or belongs to another worker."""
    if not active_id:
        return False
    pool = await db.get_db_pool()
    if not pool:
        return False
    try:
        prefix = db.db_config_cache.get('prefix', '') if db.db_config_cache else ''
        table = f"{prefix}active_downloads"
        async with pool.acquire() as conn:
            async with conn.cursor() as cur:
                await cur.execute(
                    f"UPDATE `{table}` SET `heartbeat_at` = %s "
                    f"WHERE `id` = %s AND `instance_id` = %s",
                    (int(time.time()), active_id, config.INSTANCE_ID),
                )
                alive = cur.rowcount == 1
                if not alive:
                    # Unchanged timestamps do not mean that an administrator removed the row.
                    await cur.execute(
                        f"SELECT 1 FROM `{table}` "
                        f"WHERE `id` = %s AND `instance_id` = %s LIMIT 1",
                        (active_id, config.INSTANCE_ID),
                    )
                    alive = await cur.fetchone() is not None
                if alive and reservation_id:
                    reservations = f"{prefix}download_reservations"
                    now = int(time.time())
                    await cur.execute(
                        f"UPDATE `{reservations}` SET `lease_until` = %s, "
                        f"`bytes_sent` = GREATEST(`bytes_sent`, %s), `updated_at` = %s "
                        f"WHERE `id` = %s AND `state` IN ('reserved', 'started')",
                        (
                            now + accounting.DOWNLOAD_LEASE_SECONDS,
                            max(0, int(bytes_sent)),
                            now,
                            reservation_id,
                        ),
                    )
                return alive
    except Exception:
        return False


def parse_single_range_header(value: str, size: int):
    """Return an inclusive (start, end), ignore multi-range, reject malformed single ranges."""
    if not value:
        return None
    if ',' in value:
        return None
    match = re.fullmatch(r"bytes=(\d{0,19})-(\d{0,19})", value.strip())
    if not match or size < 1:
        raise HTTPException(
            status_code=416,
            detail="Invalid byte range",
            headers={"Content-Range": f"bytes */{max(0, size)}"},
        )
    first, last = match.groups()
    if first == '' and last == '':
        raise HTTPException(
            status_code=416,
            detail="Invalid byte range",
            headers={"Content-Range": f"bytes */{size}"},
        )
    if first == '':
        suffix = int(last)
        if suffix <= 0:
            raise HTTPException(
                status_code=416,
                detail="Invalid byte range",
                headers={"Content-Range": f"bytes */{size}"},
            )
        start = max(0, size - suffix)
        end = size - 1
    else:
        start = int(first)
        end = int(last) if last != '' else size - 1
    if start >= size or end < start:
        raise HTTPException(
            status_code=416,
            detail="Range not satisfiable",
            headers={"Content-Range": f"bytes */{size}"},
        )
    return start, min(end, size - 1)


async def close_stream_reader(reader) -> None:
    """Has to stay an `async def`: Starlette would run a bare `reader.aclose` in a worker thread."""
    try:
        await reader.aclose()
    except Exception as exc:  # noqa: BLE001
        config.info_log(f"Stream reader close failed: {exc}")


async def throttled_file_reader(
    path: Path,
    limit_Bps: int,
    active_id: int = 0,
    start: int = 0,
    end: int | None = None,
    transfer_state: dict | None = None,
):
    """Read a byte range with optional throttling and an admin kill check."""
    limit_Bps = max(0, int(limit_Bps))
    if limit_Bps > 0:
        chunk_size = max(1024, min(64 * 1024, limit_Bps // 10))
        chunk_delay = chunk_size / limit_Bps
    else:
        chunk_size = 512 * 1024
        chunk_delay = 0.0
    last_kill_check = 0.0

    async with aiofiles.open(path, 'rb') as f:
        if start > 0:
            await f.seek(start)
        remaining = None if end is None else end - start + 1
        while True:
            start_time = time.monotonic()
            if active_id and start_time - last_kill_check >= KILL_CHECK_SECONDS:
                last_kill_check = start_time
                if await download_was_killed(active_id):
                    if transfer_state is not None:
                        transfer_state["interrupted"] = True
                    config.info_log(f"Download {active_id} severed by admin")
                    break

            read_size = chunk_size if remaining is None else min(chunk_size, remaining)
            if read_size <= 0:
                break
            chunk = await f.read(read_size)
            if not chunk:
                break

            yield chunk
            if remaining is not None:
                remaining -= len(chunk)

            elapsed = time.monotonic() - start_time
            wait_time = chunk_delay - elapsed

            if wait_time > 0:
                await asyncio.sleep(wait_time)


async def register_download_end(active_id: int, instance: str = config.INSTANCE_ID):
    """Drop a finished download's live row (no-op if the finalization already did)."""
    if not active_id:
        return
        
    pool = await db.get_db_pool()
    if not pool:
        return
        
    try:
        prefix = db.db_config_cache.get('prefix', '') if db.db_config_cache else ''
        table = f"{prefix}active_downloads"
        
        async with pool.acquire() as conn:
            async with conn.cursor() as cur:
                await cur.execute(
                    f"DELETE FROM `{table}` WHERE `id` = %s AND `instance_id` = %s",
                    (active_id, instance),
                )
    except Exception as e:
        print(f"Download deregistration failed: {e}")


async def log_traffic(
    ip: str,
    size: int,
    transfer_type: str,
    file_id: str = None,
    user_id: int = None,
    cursor=None,
):
    """Log bandwidth usage"""
    try:
        prefix = db.db_config_cache.get('prefix', '') if db.db_config_cache else ''
        table = f"{prefix}traffic_logs"

        async def insert_row(active_cursor):
            await active_cursor.execute(
                f"INSERT INTO `{table}` (`ip_address`, `transfer_size`, `transfer_type`, `file_id`, `user_id`, `created_at`) VALUES (%s, %s, %s, %s, %s, %s)",
                (ip, size, transfer_type, file_id, user_id, int(time.time()))
            )

        # The caller's cursor: a second connection here could exhaust the pool and end in a deadlock.
        if cursor is not None:
            await insert_row(cursor)
            return

        pool = await db.get_db_pool()
        if not pool:
            return

        async with pool.acquire() as conn:
            async with conn.cursor() as cur:
                await insert_row(cur)
    except Exception as e:
        print(f"⚠️  Traffic log error: {e}")
