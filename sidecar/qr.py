import asyncio
import io
import json
from collections import OrderedDict
from concurrent.futures import ThreadPoolExecutor

from fastapi import APIRouter, HTTPException, Request
from fastapi.responses import Response

from . import db, refusals

router = APIRouter()

QR_POST_MAX_BYTES = 8 * 1024
# An otpauth address carries the name of the site twice, next to a name of up to 50 characters.
QR_DATA_MAX_BYTES = 512
QR_MAX_PENDING = 4
QR_CACHE_ENTRIES = 64
# One thread: segno is pure Python and holds the GIL.
QR_EXECUTOR = ThreadPoolExecutor(max_workers=1, thread_name_prefix="filehost-qr")

_qr_pending = 0
_qr_cache: OrderedDict = OrderedDict()


def _render_qr_svg(data: str, scale: int) -> bytes:
    """Draw one QR code as SVG."""
    import segno

    buf = io.BytesIO()
    segno.make(data, error='m').save(buf, kind='svg', scale=scale, border=2, dark='#111', light='#fff')
    return buf.getvalue()


def _qr_render_finished(future) -> None:
    """Free the render slot when the worker is really done, even if its caller went away."""
    global _qr_pending
    _qr_pending -= 1
    if not future.cancelled():
        future.exception()  # retrieved here, so an abandoned failure is not logged as lost


async def _render_qr(data: str, scale: int, cacheable: bool = True) -> Response:
    """SVG for a link or an otpauth address, drawn outside the event loop."""
    global _qr_pending
    try:
        import segno
    except ImportError:
        raise HTTPException(status_code=501, detail="QR support not installed (pip install segno)")

    if not data or len(data.encode("utf-8", errors="replace")) > QR_DATA_MAX_BYTES:
        raise HTTPException(status_code=400, detail="Invalid data")

    scale = max(2, min(12, scale))
    key = (data, scale)
    body = _qr_cache.get(key) if cacheable else None
    if body is not None:
        _qr_cache.move_to_end(key)
    else:
        if _qr_pending >= QR_MAX_PENDING:
            raise HTTPException(
                status_code=503, detail="QR renderer is busy", headers={"Retry-After": "1"}
            )
        _qr_pending += 1
        future = asyncio.get_running_loop().run_in_executor(
            QR_EXECUTOR, _render_qr_svg, data, scale
        )
        future.add_done_callback(_qr_render_finished)
        try:
            body = await asyncio.shield(future)
        except segno.DataOverflowError:
            raise HTTPException(status_code=400, detail="Invalid data")
        if cacheable:
            _qr_cache[key] = body
            while len(_qr_cache) > QR_CACHE_ENTRIES:
                _qr_cache.popitem(last=False)
    return Response(
        content=body,
        media_type="image/svg+xml",
        headers={
            "Cache-Control": "public, max-age=86400" if cacheable else "no-store",
        },
    )


@router.get("/qr")
async def qr_code(data: str, scale: int = 6):
    """Render an SVG QR code for a link (used by the upload results UI)."""
    return await _render_qr(data, scale)


@router.post("/qr")
async def qr_code_post(request: Request):
    """The text in the body, for secrets that must never be in an address."""
    raw = await refusals.read_bounded_body(request, QR_POST_MAX_BYTES)
    try:
        body = json.loads(raw)
    except (ValueError, UnicodeDecodeError):
        raise HTTPException(status_code=400, detail="Invalid JSON")
    if not isinstance(body, dict):
        raise HTTPException(status_code=400, detail="Invalid JSON")
    return await _render_qr(
        str(body.get("data") or ""), db.safe_int(body.get("scale"), 6), cacheable=False
    )
