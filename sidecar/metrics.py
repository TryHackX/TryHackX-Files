import hmac
import time

from fastapi import APIRouter, HTTPException, Request
from fastapi.responses import PlainTextResponse

from . import addresses, config, db, settings

router = APIRouter()

# Counters of this process; they start again with it, as Prometheus expects.
METRICS = {"uploads": 0, "downloads": 0, "sharex_uploads": 0, "collection_zips": 0, "thumbs_generated": 0}
_START_TIME = time.time()


def _metric(name: str, help_text: str, mtype: str, value, labels: str = "") -> str:
    return (f"# HELP {name} {help_text}\n"
            f"# TYPE {name} {mtype}\n"
            f"{name}{labels} {value}\n")


@router.get("/metrics")
async def metrics(request: Request):
    """For Prometheus. With a `metrics_token` it asks for it, without one it answers only this machine."""
    # A scrape has to survive an outage of the database: that is when it is needed.
    try:
        await settings.update_settings()
    except Exception as exc:  # noqa: BLE001
        config.info_log(f"/metrics: settings refresh failed, serving cached values ({exc})")

    token = (settings.settings_cache.get('metrics_token') or '').strip()

    if token:
        supplied = (request.headers.get('authorization') or '').strip()
        if supplied.lower().startswith('bearer '):
            supplied = supplied[7:].strip()
        if not hmac.compare_digest(supplied.encode(), token.encode()):
            raise HTTPException(status_code=401, detail="Invalid metrics token")
    elif not addresses.request_is_direct_loopback(request):
        raise HTTPException(status_code=403, detail="Metrics restricted to loopback (set metrics_token to scrape remotely)")

    out = [_metric("filehost_up", "1 when the upload server is serving", "gauge", 1)]
    out.append(_metric("filehost_uptime_seconds", "Seconds since the upload server started", "gauge", int(time.time() - _START_TIME)))

    for key, desc in (("uploads", "Files uploaded via the web uploader since start"),
                      ("sharex_uploads", "Files uploaded via the API/ShareX endpoint since start"),
                      ("downloads", "Downloads served since start"),
                      ("collection_zips", "Collection ZIPs streamed since start"),
                      ("thumbs_generated", "Thumbnails generated since start")):
        out.append(_metric(f"filehost_{key}_total", desc, "counter", METRICS[key]))

    pool = await db.get_db_pool()
    if pool:
        try:
            prefix = db.db_config_cache.get('prefix', '') if db.db_config_cache else ''
            async with pool.acquire() as conn:
                async with conn.cursor() as cur:
                    await cur.execute(f"SELECT COUNT(*), COALESCE(SUM(`size`),0), COALESCE(SUM(`downloads`),0) FROM `{prefix}files`")
                    files, size, dls = await cur.fetchone()
                    out.append(_metric("filehost_files", "Files currently stored", "gauge", int(files)))
                    out.append(_metric("filehost_storage_bytes", "Bytes currently stored", "gauge", int(size)))
                    out.append(_metric("filehost_downloads_all_time", "Lifetime download count across stored files", "gauge", int(dls)))

                    await cur.execute(f"SELECT COUNT(*) FROM `{prefix}users`")
                    out.append(_metric("filehost_users", "Registered users", "gauge", int((await cur.fetchone())[0])))

                    await cur.execute(f"SELECT COUNT(*) FROM `{prefix}active_downloads`")
                    out.append(_metric("filehost_active_downloads", "Downloads in flight right now", "gauge", int((await cur.fetchone())[0])))

                    try:
                        await cur.execute(f"SELECT `status`, COUNT(*) FROM `{prefix}webhook_deliveries` GROUP BY `status`")
                        rows = await cur.fetchall()
                        seen = {r[0]: int(r[1]) for r in rows}
                        # One HELP/TYPE per metric family, then a line per label value.
                        block = ("# HELP filehost_webhook_deliveries Webhook deliveries by status\n"
                                 "# TYPE filehost_webhook_deliveries gauge\n")
                        for st in ("pending", "processing", "delivered", "failed"):
                            block += f'filehost_webhook_deliveries{{status="{st}"}} {seen.get(st, 0)}\n'
                        out.append(block)
                    except Exception:
                        pass

                    try:
                        await cur.execute(
                            f"SELECT `status`, COUNT(*) FROM `{prefix}mail_outbox` GROUP BY `status`"
                        )
                        rows = await cur.fetchall()
                        seen = {r[0]: int(r[1]) for r in rows}
                        block = ("# HELP filehost_mail_outbox E-mail outbox rows by status\n"
                                 "# TYPE filehost_mail_outbox gauge\n")
                        for st in ("pending", "sending", "sent", "dead"):
                            block += f'filehost_mail_outbox{{status="{st}"}} {seen.get(st, 0)}\n'
                        out.append(block)
                        await cur.execute(
                            f"SELECT MIN(`created_at`) FROM `{prefix}mail_outbox` "
                            "WHERE `status` = 'pending'"
                        )
                        oldest = (await cur.fetchone())[0]
                        oldest_age = max(0, int(time.time()) - int(oldest)) if oldest else 0
                        out.append(_metric(
                            "filehost_mail_outbox_oldest_pending_seconds",
                            "Age of the oldest pending e-mail",
                            "gauge",
                            oldest_age,
                        ))
                    except Exception:
                        pass
        except Exception as e:
            print(f"⚠️  metrics DB error: {e}")

    return PlainTextResponse("".join(out), media_type="text/plain; version=0.0.4; charset=utf-8")
