import json
import time

from . import db, settings

MAX_NOTIFICATIONS_PER_USER = 500


async def notification_allowed(cur, prefix: str, user_id: int, notif_type: str) -> bool:
    """May this account be told about `notif_type` in the panel? The mirror of Notifications::allows()."""
    try:
        await cur.execute(
            f"SELECT `setting_value` FROM `{prefix}settings` WHERE `setting_key` = 'notification_defaults'"
        )
        row = await cur.fetchone()
        defaults = json.loads(row[0]) if row and row[0] else {}
    except Exception:
        defaults = {}

    conf = defaults.get(notif_type) if isinstance(defaults, dict) else None
    if isinstance(conf, dict) and not conf.get('enabled', True):
        return False

    try:
        await cur.execute(
            f"SELECT `prefs` FROM `{prefix}notification_prefs` WHERE `user_id` = %s", (user_id,)
        )
        row = await cur.fetchone()
        prefs = json.loads(row[0]) if row and row[0] else {}
    except Exception:
        prefs = {}

    mine = prefs.get(notif_type) if isinstance(prefs, dict) else None
    if isinstance(mine, dict) and 'app' in mine:
        return bool(mine['app'])
    if isinstance(conf, dict) and 'app' in conf:
        return bool(conf['app'])
    return True  # the default in Notifications::TYPES


async def push_notification(cur, prefix: str, user_id: int, notif_type: str,
                            subject: str, link: str, group_key: str):
    """Write one stacked notification with the statements of NotificationRepository::push()."""
    table = f"{prefix}notifications"
    now = int(time.time())
    group_key = group_key[:80]
    await cur.execute(
        f"UPDATE `{table}` SET `open_stack_key` = NULL "
        f"WHERE `user_id` = %s AND `open_stack_key` = %s AND `updated_at` < %s",
        (user_id, group_key, now - 86400),
    )
    await cur.execute(
        f"INSERT INTO `{table}` (`user_id`, `type`, `group_key`, `open_stack_key`, `subject`, `link`, "
        f"`count`, `created_at`, `updated_at`) VALUES (%s, %s, %s, %s, %s, %s, 1, %s, %s) "
        f"ON DUPLICATE KEY UPDATE `count` = `count` + VALUES(`count`), `updated_at` = VALUES(`updated_at`), "
        f"`subject` = VALUES(`subject`), `link` = VALUES(`link`)",
        (user_id, notif_type[:40], group_key, group_key, subject[:255], link[:255], now, now),
    )
    if cur.rowcount != 1:
        return
    await cur.execute(
        f"SELECT COUNT(*) FROM `{table}` WHERE `user_id` = %s AND `hidden_at` IS NULL", (user_id,)
    )
    excess = db.safe_int((await cur.fetchone())[0]) - MAX_NOTIFICATIONS_PER_USER
    if excess > 0:
        await cur.execute(
            f"DELETE FROM `{table}` WHERE `user_id` = %s AND `hidden_at` IS NULL "
            f"ORDER BY (`read_at` IS NULL), `updated_at` LIMIT {excess}",
            (user_id,),
        )


async def remember_last_download(file_ids: list) -> None:
    pool = await db.get_db_pool() if file_ids else None
    if not pool:
        return
    prefix = db.db_config_cache.get("prefix", "") if db.db_config_cache else ""
    try:
        async with pool.acquire() as conn:
            async with conn.cursor() as cur:
                for start in range(0, len(file_ids), 500):
                    ids = tuple(str(file_id) for file_id in file_ids[start:start + 500])
                    await cur.execute(
                        f"UPDATE `{prefix}files` SET `last_download_at` = %s "
                        f"WHERE `id` IN ({', '.join(['%s'] * len(ids))})",
                        (int(time.time()), *ids),
                    )
    except Exception as exc:
        print(f"The last use of {len(file_ids)} file(s) was not noted: {type(exc).__name__}: {exc}")


async def notify_file_download(
    file_id: str,
    viewer_id=None,
    owner_id=None,
    original_name=None,
):
    """Tell the owner about a download, unless the owner is the one downloading."""
    pool = await db.get_db_pool()
    if not pool:
        return

    try:
        prefix = db.db_config_cache.get('prefix', '') if db.db_config_cache else ''
        table = f"{prefix}files"

        async with pool.acquire() as conn:
            async with conn.cursor() as cur:
                if owner_id is None:
                    await cur.execute(
                        f"SELECT `user_id`, `original_name` FROM `{table}` "
                        f"WHERE `id` = %s",
                        (file_id,),
                    )
                    row = await cur.fetchone()
                    if row:
                        owner_id, original_name = row
                if owner_id and int(owner_id) != db.safe_int(viewer_id):
                    user_id, name = int(owner_id), (original_name or file_id)
                    if await notification_allowed(cur, prefix, user_id, 'file.downloaded'):
                        # Root-relative: only the browser knows the address of the site.
                        await push_notification(
                            cur, prefix, user_id, 'file.downloaded', name,
                            settings.share_path("download.php", file_id), f"file.downloaded:{file_id}"
                        )
    except Exception as exc:
        print(f"   Warning: download notification failed ({type(exc).__name__})")


async def notify_collection_download(
    collection_id: str,
    viewer_id=None,
    owner_id=None,
    collection_name=None,
):
    """Send the owner notification after counters and capabilities committed atomically."""
    pool = await db.get_db_pool()
    if not pool:
        return
    try:
        prefix = db.db_config_cache.get('prefix', '') if db.db_config_cache else ''
        table = f"{prefix}collections"
        async with pool.acquire() as conn:
            async with conn.cursor() as cur:
                if owner_id is None:
                    await cur.execute(
                        f"SELECT `user_id`, `name` FROM `{table}` WHERE `id` = %s",
                        (collection_id,),
                    )
                    crow = await cur.fetchone()
                    if crow:
                        owner_id, collection_name = crow
                # Nobody is told about a download of their own.
                if owner_id and int(owner_id) != db.safe_int(viewer_id):
                    owner_user_id = int(owner_id)
                    coll_name = collection_name or collection_id
                    if await notification_allowed(
                        cur, prefix, owner_user_id, 'collection.downloaded'
                    ):
                        await push_notification(
                            cur, prefix, owner_user_id, 'collection.downloaded', coll_name,
                            settings.share_path("collection.php", collection_id),
                            f"collection.downloaded:{collection_id}"
                        )

    except Exception as exc:
        print(f"   Warning: collection notification failed ({type(exc).__name__})")
