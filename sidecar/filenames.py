import mimetypes
import os
import re
from urllib.parse import quote

from . import settings, storage

# A path component has at most 255 bytes, and `.blocked` or `.upload` still has to fit.
FILENAME_MAX_BYTES = 200


def _truncate_utf8(filename: str, limit: int) -> str:
    """Shorten a name to `limit` UTF-8 bytes, keeping its extension and whole characters."""
    if len(filename.encode("utf-8")) <= limit:
        return filename
    name, ext = os.path.splitext(filename)
    if len(ext.encode("utf-8")) > limit // 2:
        name, ext = filename, ""
    budget = limit - len(ext.encode("utf-8"))
    name = name.encode("utf-8")[:budget].decode("utf-8", errors="ignore")
    return name + ext


_DIRECTION_MARKS = dict.fromkeys(
    (0x061C, 0x200E, 0x200F, *range(0x202A, 0x202F), *range(0x2066, 0x206A))
)
BLOCKED_SUFFIX = ".blocked"


def _without_trailing_dots_and_spaces(name: str) -> str:
    end = len(name)
    while end and (name[end - 1] in ".\u180e\ufeff" or name[end - 1].isspace()):
        end -= 1
    return name[:end]


def sanitize_filename(filename: str, blocked_extensions) -> str:
    """One safe path component. Blocked extensions are checked on the name as it is stored, after it was shortened:
    cutting an over-long ending can bring out an inner `.exe`."""
    filename = os.path.basename(filename.translate(_DIRECTION_MARKS))
    filename = re.sub(r'[<>:"/\\|?*\x00-\x1f\x7f]', '_', filename)
    filename = _without_trailing_dots_and_spaces(filename)
    if filename in ("", ".", ".."):
        return "file"

    filename = _without_trailing_dots_and_spaces(_truncate_utf8(filename, FILENAME_MAX_BYTES))
    if not filename:
        return "file"

    ext = filename.rsplit('.', 1)[-1].lower() if '.' in filename else ''
    if ext in blocked_extensions:
        filename = (
            _truncate_utf8(filename, FILENAME_MAX_BYTES - len(BLOCKED_SUFFIX)) + BLOCKED_SUFFIX
        )

    if filename == storage.STORAGE_MANIFEST_NAME:
        filename += ".upload"

    return filename


COMPRESSED_TYPES = {"gzip": "application/gzip", "bzip2": "application/x-bzip2", "xz": "application/x-xz"}


def guess_mime(filename: str) -> str:
    kind, compression = mimetypes.guess_type(filename)
    if compression:
        return COMPRESSED_TYPES.get(compression, "application/octet-stream")
    return kind or "application/octet-stream"


async def sanitize_filename_async(filename: str) -> str:
    """Sanitize filename using dynamic blocked extensions"""
    await settings.update_settings()
    return sanitize_filename(filename, settings.settings_cache['blocked_extensions'] or settings.BLOCKED_EXTENSIONS)


def _content_disposition(kind: str, name: str) -> str:
    plain = name.encode("ascii", "ignore").decode("ascii").strip().replace('"', "'") or "file"
    return f"{kind}; filename=\"{plain}\"; filename*=UTF-8''{quote(name, safe='')}"


def _safe_arcname(name: str, seen: dict) -> str:
    """Basename only, stripped of path separators/control chars, de-duplicated."""
    name = (name or "file").replace("\\", "/").split("/")[-1]
    name = "".join(ch for ch in name if ord(ch) >= 32).strip().strip(".")
    if not name:
        name = "file"
    base = name
    n = seen.get(base, 0)
    if n:
        stem, dot, ext = base.rpartition(".")
        candidate = f"{stem} ({n}){dot}{ext}" if dot else f"{base} ({n})"
        while candidate in seen:
            n += 1
            candidate = f"{stem} ({n}){dot}{ext}" if dot else f"{base} ({n})"
        seen[base] = n + 1
        seen[candidate] = 1
        return candidate
    seen[base] = 1
    return base
