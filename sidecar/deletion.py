import json
import time
from datetime import date, datetime
from decimal import Decimal

from . import config, db, webhooks

QUARANTINE_MANIFEST_VERSION = 1


def _manifest_value(value):
    """A column value the way PHP's PDO hands it to json_encode() in a quarantine manifest."""
    if isinstance(value, (bytes, bytearray)):
        return bytes(value).decode("utf-8", errors="replace")
    if isinstance(value, Decimal):
        return str(value)
    if isinstance(value, datetime):
        return value.strftime("%Y-%m-%d %H:%M:%S")
    if isinstance(value, date):
        return value.isoformat()
    return value


def _quarantine_manifest(
    file_row: dict,
    memberships: list,
    deleted_at: int,
    reason: str,
    actor_type: str,
    actor_id: str | None = None,
) -> str:
    """The manifest FileQuarantine::enqueue() writes and restore() reads; tests/fixtures/sidecar-quarantine.json pins it."""
    return json.dumps(
        {
            "version": QUARANTINE_MANIFEST_VERSION,
            "file": {column: _manifest_value(value) for column, value in file_row.items()},
            "collections": [
                {column: _manifest_value(value) for column, value in membership.items()}
                for membership in memberships
            ],
            "deleted_at": deleted_at,
            "reason": reason,
            "actor": {"type": actor_type, "id": actor_id},
        },
        ensure_ascii=False,
        separators=(",", ":"),
    )


async def _enqueue_file_quarantine(cur, prefix: str, file_id: str, file_row: dict, now: int) -> bool:
    """The mirror of FileQuarantine::enqueue(), inside the caller's deletion transaction."""
    await cur.execute(
        f"SELECT `setting_value` FROM `{prefix}settings` "
        f"WHERE `setting_key` = 'file_quarantine_days'"
    )
    row = await cur.fetchone()
    days = max(0, min(3650, db.safe_int(row[0] if row else 0, 0)))
    if days < 1:
        return False
    await cur.execute(
        f"SELECT `collection_id`, `position` FROM `{prefix}collection_files` "
        f"WHERE `file_id` = %s ORDER BY `collection_id`, `position`",
        (file_id,),
    )
    memberships = [
        {"collection_id": collection_id, "position": position}
        for collection_id, position in await cur.fetchall()
    ]
    manifest = _quarantine_manifest(file_row, memberships, now, "download_limit", "system")
    values = (
        manifest, "download_limit", "system", None, db.safe_int(file_row.get("size"), 0),
        now + days * 86400, file_row.get("user_id"), str(file_row.get("original_name") or "")[:255],
    )
    await cur.execute(
        f"INSERT INTO `{prefix}file_quarantine` "
        f"(`file_id`, `manifest_json`, `reason`, `actor_type`, `actor_id`, `size`, "
        f"`quarantine_until`, `owner_id`, `file_name`, `created_at`, `updated_at`, "
        f"`checksum`, `state`, `attempts`, `next_attempt_at`, `last_error`) "
        f"VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, NULL, 'pending', 0, 0, NULL) "
        f"ON DUPLICATE KEY UPDATE `manifest_json` = %s, `reason` = %s, `actor_type` = %s, "
        f"`actor_id` = %s, `size` = %s, `quarantine_until` = %s, `owner_id` = %s, `file_name` = %s, "
        f"`created_at` = %s, `updated_at` = %s, `checksum` = NULL, `state` = 'pending', "
        f"`attempts` = 0, `next_attempt_at` = 0, `last_error` = NULL, `restore_requested_at` = NULL",
        (file_id, *values, now, now, *values, now, now),
    )
    return True


async def delete_file_after_limit(file_id: str):
    """Remove a file whose last allowed download has just been used, exactly as FileDeletion::deleteLockedFile() does."""
    pool = await db.get_db_pool()
    if not pool:
        return
    quarantined = False
    try:
        prefix = db.db_config_cache.get('prefix', '') if db.db_config_cache else ''
        async with pool.acquire() as conn:
            try:
                async with conn.cursor() as cur:
                    await cur.execute("START TRANSACTION")
                    await cur.execute(
                        f"SELECT * FROM `{prefix}files` WHERE `id` = %s FOR UPDATE",
                        (file_id,),
                    )
                    row = await cur.fetchone()
                    if not row:
                        await cur.execute("ROLLBACK")
                        return
                    file_row = dict(zip((column[0] for column in cur.description), row, strict=True))
                    now = int(time.time())
                    quarantined = await _enqueue_file_quarantine(cur, prefix, file_id, file_row, now)
                    # Same transaction: the event exists only if the deletion commits.
                    await webhooks.enqueue_webhook_event(
                        file_row.get("user_id"),
                        "delete",
                        {"file": {
                            "id": file_id,
                            "name": file_row.get("original_name"),
                            "mime": file_row.get("mime_type"),
                            "size": db.safe_int(file_row.get("size"), 0),
                        }},
                        cursor=cur,
                    )
                    await cur.execute(
                        f"DELETE FROM `{prefix}collection_files` WHERE `file_id` = %s",
                        (file_id,),
                    )
                    await cur.execute(
                        f"INSERT INTO `{prefix}file_deletion_queue` "
                        f"(`file_id`, `attempts`, `next_attempt_at`, `last_error`, `created_at`) "
                        f"VALUES (%s, 0, 0, NULL, %s) "
                        f"ON DUPLICATE KEY UPDATE `next_attempt_at` = 0, `last_error` = NULL",
                        (file_id, int(time.time())),
                    )
                    await cur.execute(
                        f"DELETE FROM `{prefix}files` WHERE `id` = %s",
                        (file_id,),
                    )
                    if cur.rowcount != 1:
                        raise RuntimeError("File changed during post-limit deletion")
                    await cur.execute("COMMIT")
            except Exception:
                await conn.rollback()
                raise
        config.info_log(
            f"{file_id} deleted after reaching its download limit"
            + (" (kept in quarantine)" if quarantined else "")
        )
    except Exception as e:
        print(f"⚠️  Post-limit delete failed for {file_id}: {e}")


async def finish_deletions_after_limit(limit: int = 50) -> int:
    pool = await db.get_db_pool()
    if not pool:
        return 0
    prefix = db.db_config_cache.get('prefix', '') if db.db_config_cache else ''
    effects, reservations = f"{prefix}download_reservation_effects", f"{prefix}download_reservations"
    due = []
    async with pool.acquire() as conn:
        async with conn.cursor() as cur:
            for kind, table in (("file", "files"), ("collection", "collections")):
                await cur.execute(
                    f"SELECT DISTINCT t.`id` FROM `{reservations}` r "
                    f"JOIN `{effects}` e ON e.`reservation_id` = r.`id` "
                    f"AND e.`effect_type` = 'counter' AND e.`resource_type` = %s "
                    f"JOIN `{prefix}{table}` t ON t.`id` = e.`resource_id` "
                    f"WHERE r.`state` = 'completed' AND r.`lease_until` > %s "
                    f"AND t.`on_limit_action` = 'delete' AND t.`max_downloads` > 0 "
                    f"AND t.`downloads` >= t.`max_downloads` "
                    f"AND NOT EXISTS (SELECT 1 FROM `{effects}` le "
                    f"JOIN `{reservations}` lr ON lr.`id` = le.`reservation_id` "
                    f"WHERE le.`effect_type` = 'counter' AND le.`resource_type` = %s "
                    f"AND le.`resource_id` = t.`id` AND lr.`state` IN ('reserved', 'started')) "
                    f"LIMIT %s",
                    (kind, int(time.time()) - 86400, kind, limit),
                )
                due += [(kind, str(row[0])) for row in await cur.fetchall()]
    for kind, resource_id in due:
        await (delete_file_after_limit if kind == "file" else delete_collection_after_limit)(resource_id)
    return len(due)


async def delete_collection_after_limit(collection_id: str):
    """Remove a collection whose last allowed download has just been used. Its files stay."""
    pool = await db.get_db_pool()
    if not pool:
        return
    try:
        prefix = db.db_config_cache.get('prefix', '') if db.db_config_cache else ''
        async with pool.acquire() as conn:
            try:
                async with conn.cursor() as cur:
                    await cur.execute("START TRANSACTION")
                    await cur.execute(
                        f"SELECT `id` FROM `{prefix}collections` "
                        f"WHERE `id` = %s FOR UPDATE",
                        (collection_id,),
                    )
                    if not await cur.fetchone():
                        await cur.execute("ROLLBACK")
                        return
                    await cur.execute(
                        f"DELETE FROM `{prefix}collection_files` "
                        f"WHERE `collection_id` = %s",
                        (collection_id,),
                    )
                    await cur.execute(
                        f"DELETE FROM `{prefix}collections` WHERE `id` = %s",
                        (collection_id,),
                    )
                    if cur.rowcount != 1:
                        raise RuntimeError("Collection changed during post-limit deletion")
                    await cur.execute("COMMIT")
            except Exception:
                await conn.rollback()
                raise
        config.info_log(f"collection {collection_id} deleted after reaching its download limit")
    except Exception as e:
        print(f"⚠️  Post-limit collection delete failed for {collection_id}: {e}")
