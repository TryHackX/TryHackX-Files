import hashlib
import time

from fastapi import APIRouter, Header, HTTPException, Request
from fastapi.responses import JSONResponse

from . import addresses, db, metrics, refusals, settings, uploads

router = APIRouter()


async def resolve_api_key(raw: str | None, scope: str = "upload") -> int | None:
    """The user of an API key, and a note of its last use. Only the SHA-256 of a key is stored."""
    if not raw:
        return None
    key = raw.strip()
    if key.lower().startswith('bearer '):
        key = key[7:].strip()
    if not key:
        return None

    pool = await db.get_db_pool()
    if not pool:
        raise HTTPException(status_code=503, detail="Database unavailable")

    key_hash = hashlib.sha256(key.encode()).hexdigest()
    try:
        prefix = db.db_config_cache.get('prefix', '') if db.db_config_cache else ''
        table = f"{prefix}api_keys"
        users_table = f"{prefix}users"
        async with pool.acquire() as conn:
            async with conn.cursor() as cur:
                await cur.execute(
                    f"SELECT k.`id`, k.`user_id`, k.`scopes`, k.`expires_at` FROM `{table}` k "
                    f"INNER JOIN `{users_table}` u ON u.`id` = k.`user_id` "
                    f"WHERE k.`key_hash` = %s AND u.`is_active` = 1",
                    (key_hash,)
                )
                row = await cur.fetchone()
                if not row:
                    return None
                if row[3] is not None and row[3] <= time.time():
                    raise HTTPException(status_code=401, detail="This API key has expired")
                if row[2] is not None and scope not in row[2].split(","):
                    raise HTTPException(status_code=403, detail="This API key is not allowed to do that")
                await cur.execute(f"UPDATE `{table}` SET `last_used_at` = %s WHERE `id` = %s", (int(time.time()), row[0]))
                return int(row[1])
    except HTTPException:
        raise
    except Exception as exc:
        print(f"❌ API key lookup error: {type(exc).__name__}: {exc}")
        raise HTTPException(status_code=503, detail="API key check unavailable") from exc


@router.post("/sharex")
async def sharex_upload(
    request: Request,
    x_filename: str = Header(None, alias="X-Filename"),
    content_length: int = Header(0, alias="Content-Length"),
    authorization: str = Header(None, alias="Authorization"),
    x_api_key: str = Header(None, alias="X-API-Key"),
):
    """Upload for programs: the raw file in the body, an API key in the header, JSON back."""
    pool = await uploads._uploads_open()

    user_id = await resolve_api_key(authorization or x_api_key)
    if not user_id:
        raise HTTPException(status_code=401, detail="Invalid or missing API key")
    if not x_filename:
        raise HTTPException(status_code=400, detail="Missing X-Filename header")
    options = uploads.sharing_options(request.headers)

    client_ip = addresses.request_client_ip(request)
    await refusals.enforce_ip_allowed(pool, client_ip)
    await uploads._refuse_upload_during_maintenance(pool, user_id)
    limits = await settings.get_user_group_limits(user_id)
    try:
        stored = await uploads.receive_file(request, pool, user_id, limits, x_filename, content_length, client_ip, options=options)
    except uploads.UploadCancelled:
        return uploads._upload_cancelled_response()
    metrics.METRICS["sharex_uploads"] += 1
    return JSONResponse({
        "success": True,
        "id": stored.id,
        "delete_token": stored.delete_token,
    })
