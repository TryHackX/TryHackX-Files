from fastapi import APIRouter, HTTPException, Request
from fastapi.responses import JSONResponse

from . import addresses, config, db, settings, storage

router = APIRouter()


@router.get("/live")
async def live_check():
    return {"status": "ok", "version": config.SERVER_VERSION}


async def _readiness_state(force: bool) -> dict:
    await storage.require_storage_ready(force=force)
    await settings.update_settings()
    if not settings.settings_cache.get("checked_at") or settings.settings_cache.get("blocked_extensions") is None:
        raise HTTPException(status_code=503, detail="Upload settings unavailable")
    return {
        "status": "ready",
        "version": config.SERVER_VERSION,
        "schema_version": config.SUPPORTED_SCHEMA_VERSION,
    }


@router.get("/ready")
async def ready_check():
    """Readiness for the operator (never proxied): always checks afresh and says what failed."""
    try:
        state = await _readiness_state(force=True)
    except HTTPException as exc:
        body = {"status": "unavailable", "version": config.SERVER_VERSION, "detail": str(exc.detail)}
        problem = getattr(exc, "problem", None)
        if problem:
            body["storage"] = problem
        return JSONResponse(status_code=exc.status_code, content=body)
    return {**state, "uploads_dir": str(config.UPLOADS_DIR)}


@router.get("/health")
async def health_check():
    """Unhealthy parts answer 503. PHP passes a summary on to the public, so no paths here."""
    try:
        ready = await _readiness_state(force=False)
        return {
            **ready,
            "status": "ok",
            "database_configured": bool(config.load_php_config().get("database")),
            "database_connected": True,
        }
    except HTTPException as exc:
        return JSONResponse(
            status_code=503,
            content={
                "status": "unavailable",
                "version": config.SERVER_VERSION,
                "detail": str(exc.detail),
                "database_configured": bool(config.load_php_config().get("database")),
                "database_connected": getattr(exc, "problem", None) is not None,
            },
        )


@router.api_route("/reload", methods=["GET", "POST"])
async def reload_config(request: Request):
    """Read config.local.php again after the web installer. Local callers only."""

    if not addresses.request_is_direct_loopback(request):
        raise HTTPException(status_code=403, detail="Reload is restricted to local callers")

    async with db.db_pool_lock:
        db.db_config_mtime = -1  # forces a re-read; the pool is replaced only if it differs
        settings.settings_cache['checked_at'] = 0
        storage.readiness_cache["pool"] = None
        pool = await db._get_db_pool_unlocked()

    return {
        "status": "reloaded",
        "database_connected": pool is not None
    }
