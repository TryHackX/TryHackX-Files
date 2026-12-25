#!/usr/bin/env python3
import importlib
import io
import os
import subprocess
import sys
from pathlib import Path

DONE, UNREADABLE, TIMED_OUT, FAILED, REFUSED = 0, 1, 2, 3, 64

IMAGE_FORMATS = ("JPEG", "PNG", "GIF", "WEBP", "BMP", "TIFF", "AVIF")
VIDEO_CONTAINERS = "mov,matroska,avi,mpegts,mpeg,ogg,flv,asf"
VIDEO_ATTEMPTS = (("1", 8), ("0", 4))
CPU_SECONDS = 15
MAX_FRAME_BYTES = 16 * 1024 * 1024
MAX_REPORT_CHARS = 200


class Unreadable(Exception):
    pass


class TooSlow(Exception):
    pass


class Unavailable(Exception):
    pass


class NotSaved(Exception):
    pass


def limit_resources(memory_mb: int, cpu_seconds: int = CPU_SECONDS) -> None:
    try:
        import resource
    except ImportError:
        return

    def lower(kind, value):
        hard = resource.getrlimit(kind)[1]
        if hard != resource.RLIM_INFINITY:
            value = min(value, hard)
        resource.setrlimit(kind, (value, value))

    lower(resource.RLIMIT_CPU, cpu_seconds)
    if memory_mb > 0:
        lower(resource.RLIMIT_AS, memory_mb * 1024 * 1024)


def video_command(executable: str, source: Path, seek: str, max_edge: int, max_pixels: int) -> list[str]:
    return [
        executable, "-nostdin", "-loglevel", "error", "-threads", "1",
        "-filter_threads", "1", "-filter_complex_threads", "1",
        "-probesize", "5000000", "-analyzeduration", "5000000",
        "-protocol_whitelist", "file", "-format_whitelist", VIDEO_CONTAINERS,
        "-max_pixels", str(max_pixels),
        "-ss", seek, "-i", str(source), "-frames:v", "1", "-an", "-sn", "-dn",
        "-vf", f"scale={max_edge}:{max_edge}:force_original_aspect_ratio=decrease",
        "-f", "image2pipe", "-vcodec", "mjpeg", "-",
    ]


def video_frame(source: Path, max_edge: int, max_pixels: int):
    from PIL import Image

    try:
        import imageio_ffmpeg

        executable = imageio_ffmpeg.get_ffmpeg_exe()
    except (ImportError, RuntimeError) as missing:
        raise Unavailable(str(missing)) from missing
    reason = b""
    slow = False
    for seek, seconds in VIDEO_ATTEMPTS:
        try:
            result = subprocess.run(
                video_command(executable, source, seek, max_edge, max_pixels),
                stdin=subprocess.DEVNULL,
                capture_output=True,
                timeout=seconds,
                creationflags=subprocess.CREATE_NO_WINDOW if os.name == "nt" else 0,
            )
        except subprocess.TimeoutExpired:
            slow = True
            continue
        if 0 < len(result.stdout) <= MAX_FRAME_BYTES:
            return Image.open(io.BytesIO(result.stdout), formats=("JPEG",))
        reason = result.stderr or reason
    if slow:
        raise TooSlow("ffmpeg ran out of time")
    raise Unreadable(reason.decode("utf-8", errors="replace") or "ffmpeg returned no frame")


def picture(source: Path):
    from PIL import Image

    for name in ("Avif", "Tiff", "WebP"):
        importlib.import_module(f"PIL.{name}ImagePlugin")
    return Image.open(source, formats=IMAGE_FORMATS)


def render(source: Path, mime: str, max_edge: int, max_pixels: int):
    from PIL import Image, ImageOps

    Image.MAX_IMAGE_PIXELS = max_pixels
    frame = video_frame(source, max_edge, max_pixels) if mime.startswith("video/") else picture(source)
    width, height = frame.size
    if width < 1 or height < 1 or width * height > max_pixels:
        raise Unreadable(f"{width}x{height} is over the pixel limit")
    frame.thumbnail((max_edge, max_edge))
    frame = ImageOps.exif_transpose(frame)
    if frame.mode in ("RGBA", "LA", "P"):
        frame = frame.convert("RGBA")
        flat = Image.new("RGB", frame.size, (255, 255, 255))
        flat.paste(frame, mask=frame.split()[-1])
        return flat
    return frame.convert("RGB")


def save(frame, target: Path) -> None:
    temporary = target.with_suffix(".tmp")
    try:
        frame.save(temporary, "JPEG", quality=80, optimize=True)
        temporary.replace(target)
    except OSError as failed:
        raise NotSaved(f"{type(failed).__name__}: {failed.strerror}") from failed


def accepted(source: Path, mime: str, target: Path, uploads: Path, thumbs: Path, max_edge: int, max_bytes: int) -> bool:
    try:
        source.relative_to(uploads.resolve(strict=True))
        return (
            target.parent.resolve(strict=True) == thumbs.resolve(strict=True)
            and 64 <= max_edge <= 2000
            and mime.startswith(("image/", "video/"))
            and source.is_file()
            and source.stat().st_size <= max_bytes
        )
    except (OSError, ValueError):
        return False


def report(stream, source: Path, reason: BaseException) -> None:
    text = " ".join((str(reason) or type(reason).__name__).split())
    for hidden in (str(source), source.name):
        text = text.replace(hidden, "the file")
    os.write(stream, text[:MAX_REPORT_CHARS].encode("utf-8", errors="replace"))


def main(arguments: list[str]) -> int:
    if len(arguments) != 9:
        return REFUSED
    mime = arguments[1].lower()
    target, uploads, thumbs = map(Path, arguments[2:5])
    try:
        source = Path(arguments[0]).resolve(strict=True)
        max_edge, max_bytes, max_pixels, memory_mb = map(int, arguments[5:])
    except (OSError, ValueError):
        return REFUSED
    if not accepted(source, mime, target, uploads, thumbs, max_edge, max_bytes):
        return REFUSED

    stream = os.dup(2)
    silent = os.open(os.devnull, os.O_WRONLY)
    os.dup2(silent, 2)
    os.close(silent)
    limit_resources(memory_mb)
    try:
        frame = render(source, mime, max_edge, max_pixels)
        save(frame, target)
    except TooSlow as slow:
        report(stream, source, slow)
        return TIMED_OUT
    except (Unavailable, NotSaved, ImportError) as failed:
        report(stream, source, failed)
        return FAILED
    except Exception as broken:
        report(stream, source, broken)
        return UNREADABLE
    return DONE


if __name__ == "__main__":
    raise SystemExit(main(sys.argv[1:]))
