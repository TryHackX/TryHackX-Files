import time

from . import db


async def register_upload_start(
    ip: str, filename: str, size: int, user_id=None, client_id: str | None = None
):
    """Announce an upload that has just begun, so the dashboard can show it. Returns the row id or None."""
    pool = await db.get_db_pool()
    if not pool:
        return None
    try:
        prefix = db.db_config_cache.get('prefix', '') if db.db_config_cache else ''
        now = int(time.time())
        async with pool.acquire() as conn:
            async with conn.cursor() as cur:
                await cur.execute(
                    f"INSERT INTO `{prefix}active_uploads` "
                    f"(`ip_address`, `user_id`, `filename`, `size`, `received`, "
                    f"`started_at`, `updated_at`, `client_id`, `status`) "
                    f"VALUES (%s, %s, %s, %s, 0, %s, %s, %s, 'active')",
                    (
                        ip,
                        user_id,
                        filename[:255],
                        max(0, db.safe_int(size)),
                        now,
                        now,
                        client_id,
                    )
                )
                return cur.lastrowid
    except Exception:
        # An upload must not fail over a progress row.
        return None


async def update_upload_progress(row_id, received: int):
    """How far along an upload is."""
    if not row_id:
        return
    pool = await db.get_db_pool()
    if not pool:
        return
    try:
        prefix = db.db_config_cache.get('prefix', '') if db.db_config_cache else ''
        async with pool.acquire() as conn:
            async with conn.cursor() as cur:
                await cur.execute(
                    f"UPDATE `{prefix}active_uploads` SET `received` = %s, `updated_at` = %s "
                    f"WHERE `id` = %s AND `status` = 'active'",
                    (received, int(time.time()), row_id)
                )
    except Exception:
        pass


async def upload_was_killed(row_id) -> bool:
    """Has an administrator ended this upload? Its `active_uploads` row is the handle."""
    if not row_id:
        return False
    pool = await db.get_db_pool()
    if not pool:
        return False
    try:
        prefix = db.db_config_cache.get('prefix', '') if db.db_config_cache else ''
        async with pool.acquire() as conn:
            async with conn.cursor() as cur:
                await cur.execute(
                    f"SELECT `status` FROM `{prefix}active_uploads` WHERE `id` = %s",
                    (row_id,),
                )
                row = await cur.fetchone()
                return row is None or str(row[0]) != "active"
    except Exception:
        return False  # a hiccup of the database must not break a healthy upload


async def register_upload_end(row_id, cancelled: bool = False, received: int = 0):
    """The transfer is over — finished, refused or aborted."""
    if not row_id:
        return
    pool = await db.get_db_pool()
    if not pool:
        return
    try:
        prefix = db.db_config_cache.get('prefix', '') if db.db_config_cache else ''
        async with pool.acquire() as conn:
            async with conn.cursor() as cur:
                if cancelled:
                    await cur.execute(
                        f"UPDATE `{prefix}active_uploads` SET `status` = 'cancelled', "
                        f"`received` = %s, `updated_at` = %s WHERE `id` = %s",
                        (max(0, db.safe_int(received)), int(time.time()), row_id),
                    )
                else:
                    await cur.execute(
                        f"DELETE FROM `{prefix}active_uploads` WHERE `id` = %s",
                        (row_id,),
                    )
    except Exception:
        pass
