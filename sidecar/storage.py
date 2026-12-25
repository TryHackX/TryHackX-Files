import asyncio
import errno
import hashlib
import hmac
import json
import os
import re
import secrets
import time
from pathlib import Path

from fastapi import HTTPException

from . import config, db

STORAGE_MANIFEST_NAME = ".filehost-storage-v1.json"
STORAGE_MARKER_NAME = ".filehost-storage"
INSTANCE_LOCK_FILE = config.DATA_DIR / "upload-server.lock"
STORAGE_REPORT_FILE = config.DATA_DIR / "storage-report.json"
# The readiness probe (schema check and a trial write) is kept this long; /ready itself always asks afresh.
READINESS_CACHE_SECONDS = 5.0
# (pool object, monotonic time) of the last successful readiness probe.
readiness_cache = {"pool": None, "checked_at": 0.0}


class StorageNotWritable(HTTPException):
    """The upload storage probe failed: 503 for every caller, with the cause kept for /ready."""

    def __init__(self, problem: dict):
        super().__init__(status_code=503, detail="Upload storage is not writable")
        self.problem = problem


_STORAGE_HINTS = {
    "EROFS": (
        "The upload service may write only the paths its systemd unit allows (ReadWritePaths=). "
        "Re-render the unit with the installer (FILEHOST_UNITS_ONLY=1 bash scripts/install-debian.sh) "
        "so it opens this path, then restart filehost-upload."
    ),
    "EACCES": "The upload service's account cannot write here: check the owner and mode of the directory.",
    "EPERM": "The upload service's account cannot write here: check the owner and mode of the directory.",
    "ENOENT": "A directory on this path does not exist.",
    "ENOTDIR": "Part of this path is a file, not a directory.",
    "ENOSPC": "The disk is full.",
    "EDQUOT": "The disk quota of the upload service's account is used up.",
}


def _storage_problem(exc: Exception, path: Path) -> dict:
    """Which path failed the readiness probe, with what error, and what usually fixes it."""
    code = getattr(exc, "errno", None)
    name = errno.errorcode.get(code, "") if isinstance(code, int) else ""
    return {
        "path": str(getattr(exc, "filename", None) or path),
        "error": name or type(exc).__name__,
        "reason": str(getattr(exc, "strerror", None) or exc),
        "hint": _STORAGE_HINTS.get(name, ""),
    }


async def _require_stored_files(cur, prefix: str) -> None:
    marker = config.UPLOADS_DIR / STORAGE_MARKER_NAME
    if await asyncio.to_thread(marker.is_file):
        return
    await cur.execute(f"SELECT `id` FROM `{prefix}files` ORDER BY `uploaded_at` DESC LIMIT 5")
    newest = [str(row[0]) for row in await cur.fetchall()]
    if newest and not any((config.UPLOADS_DIR / file_id).is_dir() for file_id in newest):
        print(f"Readiness storage check failed: the stored files are not in {config.UPLOADS_DIR}")
        raise StorageNotWritable({
            "path": str(config.UPLOADS_DIR),
            "error": "NOT_MOUNTED",
            "reason": "None of the newest files is in this folder",
            "hint": "The disk with the files is probably not mounted. Mount it; no restart is needed.",
        })
    try:
        config.UPLOADS_DIR.mkdir(parents=True, exist_ok=True)
        marker.write_text(
            "This file shows that the disk with the stored files is mounted. Do not delete it.\n", encoding="utf-8"
        )
    except OSError:
        pass


async def require_storage_ready(force: bool = False):
    """Fail closed unless the schema and the staging folder are ready. A successful check is reused for a few seconds."""
    pool = await db.get_db_pool()
    if not pool:
        raise HTTPException(status_code=503, detail="Database unavailable")
    if (
        not force
        and readiness_cache["pool"] is pool
        and time.monotonic() - readiness_cache["checked_at"] < READINESS_CACHE_SECONDS
    ):
        return pool
    readiness_cache["pool"] = None

    try:
        prefix = db.db_config_cache.get("prefix", "") if db.db_config_cache else ""
        async with pool.acquire() as conn:
            async with conn.cursor() as cur:
                await cur.execute(
                    f"SELECT `setting_key`, `setting_value` FROM `{prefix}settings` "
                    f"WHERE `setting_key` IN ('schema_version', 'schema_ready')"
                )
                schema = {str(key): value for key, value in await cur.fetchall()}
                schema_version = int(schema.get("schema_version", 0))
                if schema_version != config.SUPPORTED_SCHEMA_VERSION:
                    raise RuntimeError(
                        f"unsupported schema {schema_version}; expected {config.SUPPORTED_SCHEMA_VERSION}"
                    )
                if str(schema.get("schema_ready", "0")) != "1":
                    raise RuntimeError("schema verification marker is not ready")
                await cur.execute(
                    f"SELECT `password_hash`, `expires_at`, `max_downloads`, `one_time`, "
                    f"`consumed_at`, `consume_reservation_id`, `on_limit_action` "
                    f"FROM `{prefix}files` LIMIT 0"
                )
                await cur.execute(
                    f"SELECT `reservation_id`, `effect_type`, `resource_type`, "
                    f"`resource_id`, `applied_at` "
                    f"FROM `{prefix}download_reservation_effects` LIMIT 0"
                )
                await _require_stored_files(cur, prefix)
    except HTTPException:
        raise
    except Exception as exc:
        print(f"Readiness database check failed: {type(exc).__name__}: {exc}")
        raise HTTPException(status_code=503, detail="Database schema is not ready")

    probe = None
    target = config.STAGING_DIR
    try:
        config.STAGING_DIR.mkdir(parents=True, exist_ok=True)
        target = config.THUMBS_DIR
        config.THUMBS_DIR.mkdir(parents=True, exist_ok=True)
        probe = target = config.STAGING_DIR / f".ready-{os.getpid()}-{secrets.token_hex(8)}"
        descriptor = os.open(probe, os.O_CREAT | os.O_EXCL | os.O_WRONLY, 0o600)
        os.close(descriptor)
        probe.unlink()
    except Exception as exc:
        if probe is not None:
            try:
                probe.unlink(missing_ok=True)
            except Exception:
                pass
        problem = _storage_problem(exc, target)
        print(
            f"Readiness storage check failed: {problem['error']} ({problem['reason']}) "
            f"at {problem['path']}"
        )
        # Public routes answer the generic 503; only /ready (never proxied) shows the cause.
        raise StorageNotWritable(problem)

    readiness_cache["pool"] = pool
    readiness_cache["checked_at"] = time.monotonic()
    return pool


_instance_lock = None


def claim_single_instance() -> bool:
    global _instance_lock
    if _instance_lock is not None:
        return True
    try:
        config.DATA_DIR.mkdir(parents=True, exist_ok=True)
        handle = INSTANCE_LOCK_FILE.open("a+b")
    except OSError as exc:
        print(f"The instance lock could not be opened: {exc.strerror} ({INSTANCE_LOCK_FILE})")
        return False
    try:
        if os.name == "nt":
            import msvcrt

            handle.seek(0)
            msvcrt.locking(handle.fileno(), msvcrt.LK_NBLCK, 1)
        else:
            import fcntl

            fcntl.flock(handle, fcntl.LOCK_EX | fcntl.LOCK_NB)
    except OSError as exc:
        handle.close()
        raise RuntimeError(f"Another upload server is already running with {config.DATA_DIR}") from exc
    _instance_lock = handle
    return True


def release_single_instance() -> None:
    global _instance_lock
    if _instance_lock is not None:
        _instance_lock.close()
        _instance_lock = None


def _stored_folders(older_than: float) -> dict[str, int]:
    folders = {}
    for path in config.UPLOADS_DIR.iterdir():
        if path.is_symlink() or not path.is_dir() or not re.fullmatch(r"[A-Za-z0-9_-]{1,32}", path.name):
            continue
        try:
            if path.stat().st_mtime < older_than:
                folders[path.name] = sum(entry.stat().st_size for entry in path.iterdir() if entry.is_file())
        except OSError:
            continue
    return folders


def _write_storage_report(report: dict) -> None:
    temporary = STORAGE_REPORT_FILE.with_suffix(".tmp")
    try:
        temporary.write_text(json.dumps(report), encoding="utf-8")
        os.replace(temporary, STORAGE_REPORT_FILE)
    except OSError as exc:
        print(f"The storage report could not be written: {exc.strerror}")


async def reconcile_upload_storage():
    try:
        pool = await require_storage_ready()
        prefix = db.db_config_cache.get("prefix", "") if db.db_config_cache else ""
        async with pool.acquire() as conn:
            async with conn.cursor() as cur:
                await cur.execute(f"SELECT `id` FROM `{prefix}files`")
                database_ids = {str(row[0]) for row in await cur.fetchall()}
                await cur.execute(
                    f"SELECT `file_id` FROM `{prefix}file_deletion_queue` "
                    f"UNION SELECT `file_id` FROM `{prefix}file_quarantine` WHERE `state` <> 'restored'"
                )
                leaving_ids = {str(row[0]) for row in await cur.fetchall()}

        settled = await asyncio.to_thread(_stored_folders, time.time() - 24 * 3600)
        present = {path.name for path in await asyncio.to_thread(lambda: list(config.UPLOADS_DIR.iterdir()))}
        missing = sorted(database_ids - present)
        orphans = sorted(set(settled) - database_ids - leaving_ids)
        await asyncio.to_thread(_write_storage_report, {
            "checked_at": int(time.time()),
            "missing_count": len(missing),
            "missing": missing[:20],
            "orphan_count": len(orphans),
            "orphan_bytes": sum(settled[name] for name in orphans),
            "orphans": orphans[:20],
        })
        if missing or orphans:
            print(
                "Upload reconciliation: "
                f"db_without_bytes={len(missing)} {' '.join(missing[:20])}, "
                f"bytes_without_db={len(orphans)} {' '.join(orphans[:20])}"
            )
    except Exception as exc:
        print(f"Upload reconciliation unavailable: {type(exc).__name__}: {exc}")


def cleanup_upload_directory(path: Path):
    """Remove one validated staging/final upload directory without following links."""
    allowed_parents = {config.UPLOADS_DIR.resolve(), config.STAGING_DIR.resolve()}
    try:
        if path.parent.resolve() not in allowed_parents:
            raise RuntimeError("refusing unexpected upload cleanup path")
        if path.is_symlink():
            path.unlink()
            return
        if not path.exists():
            return
        if path.is_file():
            path.unlink()
            return
        for child in path.iterdir():
            if child.is_symlink() or child.is_file():
                child.unlink()
            else:
                raise RuntimeError("refusing nested directory in upload staging")
        path.rmdir()
    except FileNotFoundError:
        return


async def remove_upload_directory(path: Path):
    """cleanup_upload_directory() off the event loop: unlinking gigabytes is not instant."""
    await asyncio.to_thread(cleanup_upload_directory, path)


def _valid_storage_name(name: str) -> bool:
    """One filename component, never the manifest itself."""
    return (
        isinstance(name, str)
        and 0 < len(name.encode("utf-8")) <= 255
        and name not in (".", "..", STORAGE_MANIFEST_NAME)
        and "/" not in name
        and "\\" not in name
        and not any(ord(char) < 32 or ord(char) == 127 for char in name)
    )


def _sha256_file(path: Path) -> str:
    digest = hashlib.sha256()
    with path.open("rb") as source:
        while True:
            chunk = source.read(1024 * 1024)
            if not chunk:
                break
            digest.update(chunk)
    return digest.hexdigest()


def _write_storage_manifest(
    directory: Path,
    name: str,
    size: int,
    sha256: str,
) -> bool:
    """Atomically publish a small, versioned storage identity file."""
    if (
        not _valid_storage_name(name)
        or isinstance(size, bool)
        or not isinstance(size, int)
        or size < 0
        or re.fullmatch(r"[a-f0-9]{64}", sha256 or "") is None
        or directory.is_symlink()
        or not directory.is_dir()
    ):
        return False
    payload = json.dumps(
        {"version": 1, "name": name, "size": size, "sha256": sha256},
        ensure_ascii=False,
        separators=(",", ":"),
    ) + "\n"
    temporary = directory / f".filehost-manifest-{secrets.token_hex(8)}.tmp"
    try:
        with temporary.open("x", encoding="utf-8", newline="\n") as handle:
            handle.write(payload)
            handle.flush()
            os.fsync(handle.fileno())
        os.replace(temporary, directory / STORAGE_MANIFEST_NAME)
        return True
    except OSError:
        return False
    finally:
        try:
            temporary.unlink(missing_ok=True)
        except OSError:
            pass


def _seal_staged_upload(directory: Path, name: str, size: int, sha256: str) -> bool:
    """Flush the bytes, then publish their manifest, so that a crash never leaves a manifest for bytes that are not there."""
    payload = directory / name
    try:
        # r+b, not rb: Windows refuses to flush a handle opened read-only.
        with payload.open("r+b") as handle:
            os.fsync(handle.fileno())
    except OSError:
        return False
    return _write_storage_manifest(directory, name, size, sha256)


def _resolve_storage_file_sync(
    file_id: str,
    expected_name: str,
    expected_size: int,
    *,
    verify_checksum: bool = False,
    repair_legacy: bool = True,
) -> Path | None:
    """Resolve exactly the DB-named object and validate its versioned manifest."""
    if (
        re.fullmatch(r"[A-Za-z0-9_-]{1,32}", file_id or "") is None
        or not _valid_storage_name(expected_name)
        or isinstance(expected_size, bool)
        or not isinstance(expected_size, int)
        or expected_size < 0
    ):
        return None
    try:
        root = config.UPLOADS_DIR.resolve(strict=True)
        directory_candidate = config.UPLOADS_DIR / file_id
        if directory_candidate.is_symlink() or not directory_candidate.is_dir():
            return None
        directory = directory_candidate.resolve(strict=True)
        if directory.parent != root:
            return None

        manifest_path = directory / STORAGE_MANIFEST_NAME
        if not manifest_path.exists():
            if manifest_path.is_symlink() or not repair_legacy:
                return None
            legacy = directory / expected_name
            if legacy.is_symlink() or not legacy.is_file():
                return None
            legacy = legacy.resolve(strict=True)
            if legacy.parent != directory or legacy.stat().st_size != expected_size:
                return None
            checksum = _sha256_file(legacy)
            if not _write_storage_manifest(
                directory, expected_name, expected_size, checksum
            ):
                if verify_checksum:
                    return None
                # On a read-only volume the file stays available; the integrity check goes on reporting the missing manifest.
                return legacy

        if manifest_path.is_symlink() or not manifest_path.is_file():
            return None
        if manifest_path.stat().st_size < 2 or manifest_path.stat().st_size > 4096:
            return None
        manifest = json.loads(manifest_path.read_text(encoding="utf-8"))
        if (
            not isinstance(manifest, dict)
            or manifest.get("version") != 1
            or manifest.get("name") != expected_name
            or isinstance(manifest.get("size"), bool)
            or manifest.get("size") != expected_size
            or not isinstance(manifest.get("sha256"), str)
            or re.fullmatch(r"[a-f0-9]{64}", manifest["sha256"]) is None
        ):
            return None

        candidate = directory / manifest["name"]
        if candidate.is_symlink() or not candidate.is_file():
            return None
        candidate = candidate.resolve(strict=True)
        if candidate.parent != directory or candidate.stat().st_size != expected_size:
            return None
        if verify_checksum and not hmac.compare_digest(
            manifest["sha256"], _sha256_file(candidate)
        ):
            return None
        return candidate
    except (OSError, ValueError, TypeError, json.JSONDecodeError):
        return None


async def resolve_storage_file(
    file_id: str,
    expected_name: str,
    expected_size: int,
    *,
    verify_checksum: bool = False,
    repair_legacy: bool = True,
) -> Path | None:
    """Async boundary around legacy hashing and manifest filesystem I/O."""
    return await asyncio.to_thread(
        _resolve_storage_file_sync,
        file_id,
        expected_name,
        expected_size,
        verify_checksum=verify_checksum,
        repair_legacy=repair_legacy,
    )


async def _storage_etag(path: Path) -> str:
    def read() -> str:
        try:
            manifest = json.loads((path.parent / STORAGE_MANIFEST_NAME).read_text(encoding="utf-8"))
            return f'"{manifest["sha256"]}"'
        except (OSError, ValueError, KeyError, TypeError):
            return ""

    return await asyncio.to_thread(read)
