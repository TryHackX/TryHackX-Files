#!/usr/bin/env python3
"""TryHackX Files Upload Server - Python FastAPI Streaming file transfer backed by MySQL"""

import asyncio
import sys
import time
from concurrent.futures import ThreadPoolExecutor
from contextlib import asynccontextmanager

# Windows consoles may not support the symbols used in diagnostic messages.
if hasattr(sys.stdout, "reconfigure"):
    sys.stdout.reconfigure(encoding="utf-8", errors="replace")
    sys.stderr.reconfigure(encoding="utf-8", errors="replace")

try:
    import uvicorn
    from fastapi import FastAPI, HTTPException

    from sidecar import (
        accounting, collection_zip, config, db, downloads, health, housekeeping, metrics, previews, qr, refusals,
        sharex, storage, thumbnails, transfers, upload_parts, uploads, webhooks,
    )
except ImportError as e:
    print("=" * 60)
    print(f"ERROR: missing Python dependency: {e}")
    print("Run scripts/start-upload-server.bat or scripts/install-debian.sh.")
    print("=" * 60)
    sys.exit(1)


@asynccontextmanager
async def app_lifespan(_app):
    await startup()
    try:
        yield
    finally:
        await shutdown()


app = FastAPI(
    title="TryHackX Files Upload Server",
    docs_url=None,
    redoc_url=None,
    lifespan=app_lifespan,
)

app.add_middleware(transfers.ActualTransferAccountingMiddleware)
app.add_middleware(refusals.ReadBodyBeforeRefusal)
# No CORS on purpose: browsers come through the site's own address, and a wildcard would let any website
# upload with its visitors' browsers and read the delete token.

app.add_exception_handler(HTTPException, refusals.refuse_request)
for part in (uploads, upload_parts, sharex, qr, health, downloads, previews, collection_zip, thumbnails, metrics):
    app.include_router(part.router)

_service_tasks = set()


def _start_service_task(coroutine):
    """Keep a strong reference: the event loop holds running tasks only weakly."""
    task = asyncio.create_task(coroutine)
    _service_tasks.add(task)
    task.add_done_callback(_service_tasks.discard)
    return task


async def startup():
    """Initialize background services and durable state."""
    # aiofiles shares this executor, and its default size is too small for a small server.
    asyncio.get_running_loop().set_default_executor(
        ThreadPoolExecutor(max_workers=config.IO_THREADS, thread_name_prefix="filehost-io")
    )
    config.info_log("=" * 60)
    config.info_log(f"TryHackX Files Upload Server v{config.SERVER_VERSION}")
    config.info_log(f"Uploads directory: {config.UPLOADS_DIR}")
    config.info_log(f"Configuration file: {config.CONFIG_FILE}")
    config.info_log("=" * 60)

    storage.claim_single_instance()
    if config.CONFIG_FILE.exists():
        pool = await db.get_db_pool()
        if pool:
            try:
                await upload_parts.discard_interrupted_uploads()
            except Exception as exc:
                print(f"Unfinished uploads could not be cleaned: {type(exc).__name__}: {exc}")
            config.info_log("Database ready")
            
            config.info_log("Cleaning stale active downloads...")
            try:
                prefix = db.db_config_cache.get('prefix', '') if db.db_config_cache else ''
                table = f"{prefix}active_downloads"
                async with pool.acquire() as conn:
                    async with conn.cursor() as cur:
                        now = int(time.time())
                        await cur.execute(
                            f"DELETE FROM `{table}` WHERE `heartbeat_at` < %s",
                            (now - 3600,),
                        )
                await accounting.reap_expired_download_reservations()
                config.info_log("Stale active downloads cleaned")
            except Exception as e:
                print(f"Stale-download cleanup failed: {e}")
        else:
            print("Could not connect to the database")
    else:
        print("config.local.php is missing; run the web installer")

    _start_service_task(webhooks.webhook_worker())
    config.info_log("Webhook worker started")

    _start_service_task(housekeeping.cleanup_scheduler())
    config.info_log("Cleanup scheduler ready")


async def shutdown():
    """Close the database pool."""
    for task in list(_service_tasks):
        task.cancel()
    for _ in range(50):
        if not uploads.active_staging:
            break
        await asyncio.sleep(0.1)
    storage.release_single_instance()
    storage.readiness_cache["pool"] = None
    if db.db_pool:
        db.db_pool.close()
        await db.db_pool.wait_closed()
        # Forgotten as well, or the next start in the same process would use a closed pool.
        db.db_pool = None
        db.db_config_mtime = 0
        config.info_log("Database pool closed")


def main() -> None:
    uvicorn.run(
        app,
        host=config.HOST,
        port=config.PORT,
        log_level="warning" if config.MINIMAL_LOGS else "info",
        # No access log: Apache has one, and this one would hold whole one-time tokens.
        access_log=False,
        timeout_graceful_shutdown=config.SHUTDOWN_GRACE_SECONDS,
        # request_client_ip() reads X-Forwarded-For by PHP's rules; uvicorn must not change it first.
        proxy_headers=False,
    )


if __name__ == "__main__":
    main()
