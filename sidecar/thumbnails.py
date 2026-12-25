import asyncio
import importlib.util
import os
import re
import signal
import subprocess
import sys
import time
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path

from fastapi import APIRouter, HTTPException, Request, Response
from fastapi.responses import FileResponse

from . import config, db, metrics, settings, storage

router = APIRouter()

THUMB_WORKER = config.APP_DIR / "scripts" / "thumbnail_worker.py"
THUMBS_AVAILABLE = THUMB_WORKER.is_file() and all(
    importlib.util.find_spec(module) for module in ("PIL", "imageio_ffmpeg")
)
if not THUMBS_AVAILABLE:
    print("Warning: thumbnails disabled (Pillow, imageio-ffmpeg or scripts/thumbnail_worker.py is missing)")
THUMB_GENERATION_TIMEOUT = 20
THUMB_NEGATIVE_TTL = 300
THUMB_FAILED_SUFFIX = ".brak"
THUMB_RETRY_SECONDS = {"unreadable": 7 * 86400, "timeout": 86400, "failed": THUMB_NEGATIVE_TTL}
THUMB_QUEUE_PER_FILE = 4
THUMB_QUEUE_TOTAL = 16
THUMB_LOG_INTERVAL = 60
THUMB_IMAGE_TYPES = frozenset({
    "image/jpeg", "image/png", "image/apng", "image/gif", "image/webp", "image/avif",
    "image/bmp", "image/x-ms-bmp", "image/tiff",
})
THUMB_MAX_OUTPUT_BYTES = 16 * 1024 * 1024
try:
    THUMB_MAX_INPUT_BYTES = max(
        1024 * 1024,
        min(1024 * 1024 * 1024, int(os.getenv("FILEHOST_THUMB_MAX_INPUT_BYTES", str(256 * 1024 * 1024)))),
    )
except (TypeError, ValueError):
    THUMB_MAX_INPUT_BYTES = 256 * 1024 * 1024
try:
    THUMB_MAX_SOURCE_PIXELS = max(
        1_000_000,
        min(100_000_000, int(os.getenv("FILEHOST_THUMB_MAX_SOURCE_PIXELS", "40000000"))),
    )
except (TypeError, ValueError):
    THUMB_MAX_SOURCE_PIXELS = 40_000_000
try:
    THUMB_WORKERS = max(1, min(4, int(os.getenv("FILEHOST_THUMB_WORKERS", "2"))))
except (TypeError, ValueError):
    THUMB_WORKERS = 2
thumb_semaphore = asyncio.Semaphore(THUMB_WORKERS)
thumb_locks = {}
thumb_negative_cache = {}
thumb_log_state = {"next": 0.0}

_thumb_memory_mb = int(config._env_number("FILEHOST_THUMB_MAX_MEMORY_MB", 1024, 0, 8192))
THUMB_MAX_MEMORY_MB = max(256, _thumb_memory_mb) if _thumb_memory_mb > 0 else 0
THUMB_EXECUTOR = ThreadPoolExecutor(
    max_workers=THUMB_WORKERS, thread_name_prefix="filehost-thumb"
)


def _kill_worker_tree(proc, posix: bool | None = None) -> None:
    """Kill a thumbnail worker together with any ffmpeg it started: the worker leads a process group of its own."""
    if posix is None:
        posix = os.name != "nt"
    pid = getattr(proc, "pid", None)
    if posix and isinstance(pid, int) and pid > 0:
        try:
            os.killpg(pid, signal.SIGKILL)
        except (ProcessLookupError, PermissionError, OSError):
            pass
    proc.kill()


def _thumbnail_worker_environment() -> dict:
    kept = {name: os.environ[name] for name in ("PATH", "SYSTEMROOT", "IMAGEIO_FFMPEG_EXE") if name in os.environ}
    return {**kept, "LANG": os.environ.get("LANG") or "C.UTF-8"}


def _log_thumbnail_failure(file_id: str, how: str, detail: str) -> None:
    now = time.monotonic()
    if now < thumb_log_state["next"]:
        return
    thumb_log_state["next"] = now + THUMB_LOG_INTERVAL
    print(f"Thumbnail of {file_id} failed ({how}): {detail[:200] or 'no reason given'}", flush=True)


def _run_thumbnail_worker(src: Path, mime: str, dest: Path, max_edge: int) -> str:
    """Run all untrusted media parsing in a killable child process."""
    creation_flags = subprocess.CREATE_NO_WINDOW if os.name == "nt" else 0
    try:
        proc = subprocess.Popen(
            [
                sys.executable,
                "-I",
                str(THUMB_WORKER),
                str(src),
                mime,
                str(dest),
                str(config.UPLOADS_DIR),
                str(config.THUMBS_DIR),
                str(max_edge),
                str(THUMB_MAX_INPUT_BYTES),
                str(THUMB_MAX_SOURCE_PIXELS),
                str(THUMB_MAX_MEMORY_MB),
            ],
            stdin=subprocess.DEVNULL,
            stdout=subprocess.DEVNULL,
            stderr=subprocess.PIPE,
            env=_thumbnail_worker_environment(),
            creationflags=creation_flags,
            start_new_session=os.name != "nt",
        )
    except OSError as exc:
        _log_thumbnail_failure(dest.stem, "not started", type(exc).__name__)
        return "failed"
    try:
        _, detail = proc.communicate(timeout=THUMB_GENERATION_TIMEOUT)
    except subprocess.TimeoutExpired:
        _kill_worker_tree(proc)
        proc.communicate()
        dest.with_suffix(".tmp").unlink(missing_ok=True)
        _log_thumbnail_failure(dest.stem, "timeout", f"no thumbnail after {THUMB_GENERATION_TIMEOUT} s")
        return "timeout"
    code = proc.returncode
    try:
        if code == 0 and 0 < dest.stat().st_size <= THUMB_MAX_OUTPUT_BYTES:
            return "done"
        dest.with_suffix(".tmp").unlink(missing_ok=True)
    except OSError:
        pass
    _log_thumbnail_failure(dest.stem, f"exit {code}", (detail or b"").decode("utf-8", errors="replace"))
    if code == 1:
        return "unreadable"
    return "timeout" if code == 2 or code < 0 else "failed"


async def _generate_thumbnail_bounded(
    src: Path,
    mime: str,
    dest: Path,
    max_edge: int,
) -> str:
    """Keep the event loop responsive and cap global child-process concurrency."""
    async with thumb_semaphore:
        return await asyncio.get_running_loop().run_in_executor(
            THUMB_EXECUTOR,
            _run_thumbnail_worker,
            src,
            mime,
            dest,
            max_edge,
        )


def _remember_thumbnail_failure(file_id: str, seconds: int = THUMB_NEGATIVE_TTL) -> None:
    """Bound the negative cache even during a spray of distinct invalid media IDs."""
    thumb_negative_cache[file_id] = time.monotonic() + min(seconds, THUMB_NEGATIVE_TTL)
    if len(thumb_negative_cache) > 1000:
        for key in sorted(thumb_negative_cache, key=thumb_negative_cache.get)[:-1000]:
            thumb_negative_cache.pop(key, None)
    if seconds <= THUMB_NEGATIVE_TTL:
        return
    marker = config.THUMBS_DIR / f"{file_id}{THUMB_FAILED_SUFFIX}"
    until = time.time() + seconds
    try:
        marker.touch()
        os.utime(marker, (until, until))
    except OSError:
        pass


def _thumbnail_failed_before(file_id: str) -> bool:
    if thumb_negative_cache.get(file_id, 0) > time.monotonic():
        return True
    thumb_negative_cache.pop(file_id, None)
    try:
        return (config.THUMBS_DIR / f"{file_id}{THUMB_FAILED_SUFFIX}").stat().st_mtime > time.time()
    except OSError:
        return False


async def _thumbnail_subject(file_id: str) -> tuple[str, int, str]:
    pool = await db.get_db_pool()
    if not pool:
        raise HTTPException(status_code=503, detail="Database unavailable")
    prefix = db.db_config_cache.get('prefix', '') if db.db_config_cache else ''
    try:
        async with pool.acquire() as conn:
            async with conn.cursor() as cur:
                await cur.execute(
                    f"SELECT `original_name`, `size`, `mime_type`, `password_hash`, `expires_at`, "
                    f"`max_downloads`, `downloads`, `one_time` "
                    f"FROM `{prefix}files` WHERE `id` = %s",
                    (file_id,),
                )
                row = await cur.fetchone()
    except HTTPException:
        raise
    except Exception:
        raise HTTPException(status_code=500, detail="DB error")

    if not row:
        raise HTTPException(status_code=404, detail="Not found")
    password_hash, expires_at, max_downloads, downloads, one_time = row[3:]
    if password_hash:
        raise HTTPException(status_code=403, detail="Protected thumbnail requires authorization")
    if one_time:
        raise HTTPException(status_code=403, detail="A one-time file has no thumbnail")
    if expires_at and int(expires_at) < int(time.time()):
        raise HTTPException(status_code=410, detail="This link has expired")
    if max_downloads and int(downloads or 0) >= int(max_downloads):
        raise HTTPException(status_code=410, detail="Download limit reached")
    return str(row[0]), db.safe_int(row[1], -1), (row[2] or "").lower()


def _thumbnail_answer(request: Request, dest: Path) -> Response:
    kept = dest.stat()
    headers = {
        "Cache-Control": "private, no-cache",
        "ETag": f'"{kept.st_mtime_ns:x}-{kept.st_size:x}"',
        "X-Content-Type-Options": "nosniff",
    }
    known = [tag.strip().removeprefix("W/") for tag in request.headers.get("if-none-match", "").split(",")]
    if headers["ETag"] in known:
        return Response(status_code=304, headers=headers)
    return FileResponse(dest, media_type="image/jpeg", headers=headers)


@router.get("/thumb")
async def thumbnail(request: Request, id: str):
    """Serve a cached JPEG thumbnail for an image/video, generating it on first hit. 404 for non-media / unsupported /
    failure — the UI then falls back to an icon."""
    if not THUMBS_AVAILABLE:
        raise HTTPException(status_code=404, detail="Thumbnails unavailable")
    if not re.fullmatch(r'[A-Za-z0-9_-]{1,32}', id or ''):
        raise HTTPException(status_code=400, detail="Invalid id")

    try:
        await settings.update_settings()
    except Exception as exc:
        print(f"Thumbnail settings error: {type(exc).__name__}: {exc}")
        raise HTTPException(status_code=503, detail="Settings unavailable")
    max_edge = settings.settings_cache.get('thumb_max', settings.THUMB_MAX_DEFAULT)

    original_name, file_size, mime = await _thumbnail_subject(id)
    if not mime.startswith("video/") and mime not in THUMB_IMAGE_TYPES:
        raise HTTPException(status_code=404, detail="No thumbnail for this type")

    dest = config.THUMBS_DIR / f"{id}.jpg"
    if dest.exists():
        return _thumbnail_answer(request, dest)
    if _thumbnail_failed_before(id):
        raise HTTPException(status_code=404, detail="Thumbnail generation recently failed")
    if file_size > THUMB_MAX_INPUT_BYTES:
        raise HTTPException(status_code=413, detail="Media is too large for thumbnail generation")

    entry = thumb_locks.get(id)
    if (
        (entry is not None and entry[1] >= THUMB_QUEUE_PER_FILE)
        or sum(waiting for _lock, waiting in thumb_locks.values()) >= THUMB_QUEUE_TOTAL
    ):
        raise HTTPException(
            status_code=503, detail="Thumbnail generator is busy", headers={"Retry-After": "5"}
        )
    if entry is None:
        entry = thumb_locks[id] = [asyncio.Lock(), 0]
    entry[1] += 1
    try:
        async with entry[0]:
            if dest.exists():
                return _thumbnail_answer(request, dest)
            if _thumbnail_failed_before(id):
                raise HTTPException(status_code=404, detail="Thumbnail generation recently failed")
            src = await storage.resolve_storage_file(id, original_name, file_size)
            if not src:
                raise HTTPException(status_code=404, detail="File content missing")
            outcome = await _generate_thumbnail_bounded(src, mime, dest, max_edge)
            if outcome != "done" or not dest.exists():
                _remember_thumbnail_failure(id, THUMB_RETRY_SECONDS.get(outcome, THUMB_NEGATIVE_TTL))
                raise HTTPException(status_code=404, detail="Could not generate thumbnail")
            try:
                await _thumbnail_subject(id)
            except HTTPException:
                dest.unlink(missing_ok=True)
                raise
    finally:
        entry[1] -= 1
        if entry[1] == 0 and thumb_locks.get(id) is entry:
            thumb_locks.pop(id, None)
    metrics.METRICS["thumbs_generated"] += 1
    return _thumbnail_answer(request, dest)
