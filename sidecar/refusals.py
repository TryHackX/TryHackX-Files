import re
import time
from urllib.parse import quote

from fastapi import HTTPException, Request
from fastapi.exception_handlers import http_exception_handler
from fastapi.responses import JSONResponse, RedirectResponse

from . import addresses, db, drop_boxes, settings, storage


class ReadBodyBeforeRefusal:
    PATHS = frozenset({"/upload", "/upload/part", "/sharex"})

    def __init__(self, app):
        self.app = app

    async def __call__(self, scope, receive, send):
        if scope.get("type") != "http" or scope.get("method") != "POST" or scope.get("path") not in self.PATHS:
            await self.app(scope, receive, send)
            return
        unread = True
        asked = dict(scope.get("headers") or ()).get(b"expect", b"").lower() != b"100-continue"

        async def counted_receive():
            nonlocal unread, asked
            asked = True
            message = await receive()
            unread = message.get("type") == "http.request" and bool(message.get("more_body"))
            return message

        async def patient_send(message):
            if message.get("type") == "http.response.start" and message["status"] >= 400 and message["status"] != 409:
                while asked and unread:
                    await counted_receive()
            await send(message)

        await self.app(scope, counted_receive, patient_send)


REFUSAL_PAGES = {"/download": ("download.php", "token"), "/collection": ("collection.php", "dt")}


def _is_page_visit(request: Request) -> bool:
    if request.headers.get("range"):
        return False
    mode = request.headers.get("sec-fetch-mode", "")
    return mode == "navigate" if mode else "text/html" in request.headers.get("accept", "")


def _refusal_code(status: int, detail: str) -> str:
    if status == 429:
        return "transfer" if "allowance" in detail else "same_file" if "this file" in detail else "parallel"
    if status == 403:
        return "locked" if "assword" in detail else "stale"
    if status == 410:
        return "limit" if "limit" in detail else ""
    return "" if status == 404 else "busy"


async def _download_token_resource(token: str, client_ip: str) -> str:
    if not re.fullmatch(r"[0-9a-f]{64}", token):
        return ""
    try:
        pool = await storage.require_storage_ready()
        async with pool.acquire() as conn, conn.cursor() as cur:
            await cur.execute(
                f"SELECT `file_id`, `ip_address` FROM `{(db.db_config_cache or {}).get('prefix', '')}download_tokens` "
                f"WHERE `token` = %s",
                (token,),
            )
            row = await cur.fetchone()
    except Exception as exc:
        print(f"Refusal page without its file: {type(exc).__name__}: {exc}")
        return ""
    return str(row[0]) if row and addresses.throttle_key(str(row[1])) == addresses.throttle_key(client_ip) else ""


class SiteClosed(HTTPException):
    pass


class RefusedContent(HTTPException):
    pass


class PasswordForgotten(HTTPException):
    pass


REFUSAL_KINDS = {
    SiteClosed: "maintenance", RefusedContent: "blocked_file", PasswordForgotten: "password", drop_boxes.DropBoxRefusal: "drop_box",
}


async def refuse_request(request: Request, exc: HTTPException):
    page, token_name = REFUSAL_PAGES.get(request.url.path, ("", ""))
    if not page or not _is_page_visit(request):
        kind = REFUSAL_KINDS.get(type(exc))
        if kind:
            return JSONResponse({"detail": exc.detail, "code": kind}, exc.status_code, exc.headers)
        return await http_exception_handler(request, exc)
    code = _refusal_code(exc.status_code, str(exc.detail))
    resource = await _download_token_resource(request.query_params.get(token_name, ""), addresses.request_client_ip(request))
    if resource:
        target = ".." + settings.share_path(page, quote(resource, safe=""))
        if code:
            target += ("&" if "?" in target else "?") + f"refused={code}"
    else:
        target = "../?msg=" + ("dl_busy" if code == "busy" else "dl_stale")
    return RedirectResponse(target, status_code=303, headers={"Cache-Control": "no-store"})


async def refuse_during_maintenance(cur, prefix: str, user_id: int | None) -> None:
    if not settings.settings_cache['maintenance']:
        return
    if user_id:
        await cur.execute(f"SELECT `role` FROM `{prefix}users` WHERE `id` = %s AND `is_active` = 1", (user_id,))
        row = await cur.fetchone()
        if row and row[0] == "admin":
            return
    raise SiteClosed(
        status_code=503,
        detail=settings.settings_cache['maintenance_message'] or "The site is closed for maintenance. Try again later.",
        headers={"Retry-After": "600"},
    )


async def enforce_ip_allowed(pool, ip: str):
    """Refuse a banned address, or any address of a banned IPv6 /64."""
    prefix = db.db_config_cache.get("prefix", "") if db.db_config_cache else ""
    try:
        async with pool.acquire() as conn:
            async with conn.cursor() as cur:
                await cur.execute(
                    f"SELECT 1 FROM `{prefix}blacklists` WHERE `type`='ip' "
                    f"AND `value` IN (%s, %s) "
                    f"AND (`expires_at` IS NULL OR `expires_at` > %s)",
                    (ip, addresses.throttle_key(ip), int(time.time())),
                )
                if await cur.fetchone():
                    raise HTTPException(status_code=403, detail="IP banned")
    except HTTPException:
        raise
    except Exception as exc:
        raise HTTPException(status_code=503, detail="Ban policy unavailable") from exc


async def read_bounded_body(request: Request, limit: int) -> bytes:
    """The only limit of these bodies: Starlette keeps them in memory and Apache applies none."""
    declared = request.headers.get("content-length")
    if declared is not None:
        try:
            declared_size = int(declared)
        except ValueError:
            raise HTTPException(status_code=400, detail="Invalid Content-Length")
        if declared_size > limit:
            raise HTTPException(status_code=413, detail="Request body too large")
    body = bytearray()
    async for chunk in request.stream():
        body += chunk
        if len(body) > limit:
            raise HTTPException(status_code=413, detail="Request body too large")
    return bytes(body)
