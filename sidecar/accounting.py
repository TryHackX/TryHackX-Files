import hashlib
import os
import re
import secrets
import time
from datetime import datetime, timedelta, UTC

from fastapi import HTTPException

from . import addresses, config, db, deletion

try:
    DOWNLOAD_LEASE_SECONDS = max(
        5,
        min(600, int(os.getenv("FILEHOST_DOWNLOAD_LEASE_SECONDS", "120"))),
    )
except (TypeError, ValueError):
    DOWNLOAD_LEASE_SECONDS = 120


async def _apply_download_start_effects(
    cur,
    prefix: str,
    reservation_id: str,
    now: int,
    strict: bool = True,
):
    """Spend the token and the one-time claims when the first byte is accepted. `strict` stops the transfer when a claim is gone."""
    effects = f"{prefix}download_reservation_effects"
    tokens = f"{prefix}download_tokens"
    await cur.execute(
        f"SELECT `resource_type`, `resource_id` FROM `{effects}` "
        f"WHERE `reservation_id` = %s AND `effect_type` = 'one_time' "
        f"AND `applied_at` IS NULL FOR UPDATE",
        (reservation_id,),
    )
    for resource_type, resource_id in await cur.fetchall():
        if resource_type not in {"file", "collection"}:
            if strict:
                raise RuntimeError("Invalid one-time download effect")
            print(f"⚠️  Ignoring an invalid one-time effect of download {reservation_id[:12]}")
            continue
        table = f"{prefix}{'files' if resource_type == 'file' else 'collections'}"
        await cur.execute(
            f"UPDATE `{table}` SET `consumed_at` = %s, "
            f"`consume_reservation_id` = NULL "
            f"WHERE `id` = %s AND `consumed_at` IS NULL "
            f"AND `consume_reservation_id` = %s",
            (now, resource_id, reservation_id),
        )
        if cur.rowcount != 1:
            if strict:
                raise RuntimeError(
                    f"Lost one-time claim for {resource_type}:{resource_id}"
                )
            print(f"⚠️  One-time claim for {resource_type}:{resource_id} was gone when its download ended")

    await cur.execute(
        f"UPDATE `{effects}` SET `applied_at` = %s "
        f"WHERE `reservation_id` = %s AND `effect_type` = 'one_time' "
        f"AND `applied_at` IS NULL",
        (now, reservation_id),
    )
    await cur.execute(
        f"UPDATE `{tokens}` SET `used` = 1, `used_at` = COALESCE(`used_at`, %s), "
        f"`reserved_until` = NULL "
        f"WHERE `reservation_id` = %s AND `used` = 1",
        (now, reservation_id),
    )


async def _release_unstarted_download_effects(
    cur,
    prefix: str,
    reservation_id: str,
):
    """Return claims only while they are still owned and no response byte was sent."""
    effects = f"{prefix}download_reservation_effects"
    tokens = f"{prefix}download_tokens"
    await cur.execute(
        f"SELECT `resource_type`, `resource_id` FROM `{effects}` "
        f"WHERE `reservation_id` = %s AND `effect_type` = 'one_time' "
        f"AND `applied_at` IS NULL FOR UPDATE",
        (reservation_id,),
    )
    for resource_type, resource_id in await cur.fetchall():
        if resource_type not in {"file", "collection"}:
            continue
        table = f"{prefix}{'files' if resource_type == 'file' else 'collections'}"
        await cur.execute(
            f"UPDATE `{table}` SET `consume_reservation_id` = NULL "
            f"WHERE `id` = %s AND `consumed_at` IS NULL "
            f"AND `consume_reservation_id` = %s",
            (resource_id, reservation_id),
        )
    await cur.execute(
        f"UPDATE `{tokens}` SET `used` = 0, `reservation_id` = NULL, "
        f"`reserved_until` = NULL "
        f"WHERE `reservation_id` = %s AND `used_at` IS NULL",
        (reservation_id,),
    )


async def _spent_effects(cur, prefix: str, fingerprint: str) -> set:
    await cur.execute(
        f"SELECT DISTINCT e.`effect_type`, e.`resource_type`, e.`resource_id` "
        f"FROM `{prefix}download_reservations` r JOIN `{prefix}download_reservation_effects` e "
        f"ON e.`reservation_id` = r.`id` WHERE r.`token_fingerprint` = %s AND e.`applied_at` IS NOT NULL",
        (fingerprint,),
    )
    return {(str(effect), str(kind), str(resource_id)) for effect, kind, resource_id in await cur.fetchall()}


async def _apply_download_counter_effects(
    cur, prefix: str, reservation_id: str, now: int, spent=frozenset(), delivered=None
):
    """Count a complete download. The bytes are gone, so nothing here may undo the finalization."""
    effects = f"{prefix}download_reservation_effects"
    await cur.execute(
        f"SELECT `resource_type`, `resource_id` FROM `{effects}` "
        f"WHERE `reservation_id` = %s AND `effect_type` = 'counter' "
        f"AND `applied_at` IS NULL FOR UPDATE",
        (reservation_id,),
    )
    delete_after_limit = []
    applied = []
    for resource_type, resource_id in await cur.fetchall():
        if delivered is not None and (resource_type != "file" or resource_id not in delivered):
            continue
        applied.append(f"{resource_type}:{resource_id}")
        if ("counter", resource_type, resource_id) in spent:
            continue
        if resource_type not in {"file", "collection"}:
            print(f"⚠️  Ignoring an invalid counter effect of download {reservation_id[:12]}")
            continue
        table = f"{prefix}{'files' if resource_type == 'file' else 'collections'}"
        await cur.execute(
            f"UPDATE `{table}` SET `downloads` = `downloads` + 1 "
            f"WHERE `id` = %s "
            f"AND (`max_downloads` IS NULL OR `downloads` < `max_downloads`)",
            (resource_id,),
        )
        counted = cur.rowcount == 1
        await cur.execute(
            f"SELECT `downloads`, `max_downloads`, `on_limit_action` "
            f"FROM `{table}` WHERE `id` = %s",
            (resource_id,),
        )
        row = await cur.fetchone()
        if row is None:
            config.info_log(f"{resource_type} {resource_id} was deleted during its download; nothing to count")
            continue
        if not counted:
            print(f"⚠️  Download cap of {resource_type}:{resource_id} was already spent; not counted again")
        if (
            row
            and row[1] is not None
            and int(row[0]) >= int(row[1])
            and (row[2] or "keep") == "delete"
        ):
            delete_after_limit.append((resource_type, str(resource_id)))

    if applied:
        await cur.execute(
            f"UPDATE `{effects}` SET `applied_at` = %s "
            f"WHERE `reservation_id` = %s AND `effect_type` = 'counter' AND `applied_at` IS NULL "
            f"AND CONCAT(`resource_type`, ':', `resource_id`) IN ({', '.join(['%s'] * len(applied))})",
            (now, reservation_id, *applied),
        )
    return delete_after_limit


async def _is_whole_download(
    cur, prefix: str, kind: str, resource_id: str, fingerprint: str, reservation_id: str, state: str, sent: int
) -> bool:
    finished = state == "completed"
    if kind != "file":
        await cur.execute(f"SELECT 1 FROM `{prefix}collections` WHERE `id` = %s FOR UPDATE", (resource_id,))
        await cur.fetchone()
        return finished
    await cur.execute(
        f"SELECT `size`, `max_downloads` FROM `{prefix}files` WHERE `id` = %s FOR UPDATE", (resource_id,)
    )
    file = await cur.fetchone()
    if file is None:
        return finished
    await cur.execute(
        f"SELECT COALESCE(SUM(`bytes_sent`), 0), COALESCE(MAX(`state` = 'completed'), 0) "
        f"FROM `{prefix}download_reservations` WHERE `token_fingerprint` = %s AND `id` <> %s",
        (fingerprint, reservation_id),
    )
    other_parts, other_finished = await cur.fetchone() or (0, 0)
    return (finished or bool(other_finished) or not file[1]) and db.safe_int(other_parts) + sent >= db.safe_int(file[0])


async def _settle_reserved_quota(cur, prefix: str, quota: tuple, actual_bytes: int, now: int):
    """Turn the allowance a reservation held into the bytes it really sent."""
    subject_type, subject_key, period, period_start, reserved = quota
    if not (subject_type and subject_key and period):
        return
    reserved_bytes = max(0, db.safe_int(reserved, 0))
    await cur.execute(
        f"UPDATE `{prefix}transfer_quota_usage` SET "
        f"`reserved_bytes` = GREATEST(0, `reserved_bytes` - %s), "
        f"`used_bytes` = `used_bytes` + %s, `updated_at` = %s "
        f"WHERE `subject_type` = %s AND `subject_key` = %s "
        f"AND `period` = %s AND `period_start` = %s",
        (
            reserved_bytes,
            min(max(0, actual_bytes), reserved_bytes),
            now,
            subject_type,
            subject_key,
            period,
            period_start,
        ),
    )


async def mark_download_reservation_started(reservation_id: str) -> None:
    if not re.fullmatch(r"[a-f0-9]{32}", reservation_id or ""):
        return
    pool = await db.get_db_pool()
    if not pool:
        raise RuntimeError("Database unavailable while starting download")
    prefix = db.db_config_cache.get('prefix', '') if db.db_config_cache else ''
    table = f"{prefix}download_reservations"
    now = int(time.time())
    try:
        async with pool.acquire() as conn:
            await conn.begin()
            try:
                async with conn.cursor() as cur:
                    await cur.execute(
                        f"SELECT `state` FROM `{table}` WHERE `id` = %s FOR UPDATE",
                        (reservation_id,),
                    )
                    row = await cur.fetchone()
                    if not row or row[0] != "reserved":
                        await conn.commit()
                        return
                    await _apply_download_start_effects(
                        cur, prefix, reservation_id, now
                    )
                    await cur.execute(
                        f"UPDATE `{table}` SET `state` = 'started', "
                        f"`started_at` = COALESCE(`started_at`, %s), "
                        f"`lease_until` = %s, `updated_at` = %s "
                        f"WHERE `id` = %s AND `state` = 'reserved'",
                        (
                            now,
                            now + DOWNLOAD_LEASE_SECONDS,
                            now,
                            reservation_id,
                        ),
                    )
                    if cur.rowcount != 1:
                        raise RuntimeError("Download reservation start race")
                await conn.commit()
            except Exception:
                await conn.rollback()
                raise
    except Exception as exc:
        print(f"⚠️  Download reservation start failed: {type(exc).__name__}")
        raise


async def finish_download_reservation(
    reservation_id: str,
    state: str,
    bytes_sent: int,
    delivered=(),
    require_expired: bool = False,
) -> bool | None:
    if (
        not re.fullmatch(r"[a-f0-9]{32}", reservation_id or "")
        or state not in {"completed", "released"}
    ):
        return None
    pool = await db.get_db_pool()
    if not pool:
        raise RuntimeError("Database unavailable while finalizing download")
    prefix = db.db_config_cache.get('prefix', '') if db.db_config_cache else ''
    table = f"{prefix}download_reservations"
    now = int(time.time())
    delete_after_limit = []
    whole = False
    async with pool.acquire() as conn:
        await conn.begin()
        try:
            async with conn.cursor() as cur:
                expiry_clause = " AND `lease_until` < %s" if require_expired else ""
                params = (
                    (reservation_id, now)
                    if require_expired
                    else (reservation_id,)
                )
                await cur.execute(
                    f"SELECT `state`, `active_download_id`, `quota_subject_type`, "
                    f"`quota_subject_key`, `quota_period`, `quota_period_start`, "
                    f"`quota_reserved_bytes`, `resource_type`, `resource_id`, `token_fingerprint` FROM `{table}` "
                    f"WHERE `id` = %s{expiry_clause} FOR UPDATE",
                    params,
                )
                row = await cur.fetchone()
                if not row or row[0] not in {"reserved", "started"}:
                    await conn.commit()
                    return None
                (
                    previous_state,
                    active_id,
                    quota_subject_type,
                    quota_subject_key,
                    quota_period,
                    quota_period_start,
                    quota_reserved_bytes,
                    kind,
                    resource_id,
                    fingerprint,
                ) = row
                actual_bytes = max(0, int(bytes_sent))

                if previous_state == "reserved" and (
                    actual_bytes > 0 or state == "completed"
                ):
                    await _apply_download_start_effects(
                        cur, prefix, reservation_id, now, strict=False
                    )
                    previous_state = "started"

                if state == "completed" or actual_bytes > 0:
                    whole = await _is_whole_download(
                        cur, prefix, kind, resource_id, fingerprint, reservation_id, state, actual_bytes
                    )
                if whole or delivered:
                    spent = await _spent_effects(cur, prefix, fingerprint)
                    delete_after_limit = await _apply_download_counter_effects(
                        cur, prefix, reservation_id, now, spent, None if whole else delivered
                    )
                    whole = whole and ("counter", kind, resource_id) not in spent
                if previous_state == "reserved" and actual_bytes == 0 and state == "released":
                    await _release_unstarted_download_effects(
                        cur, prefix, reservation_id
                    )

                await _settle_reserved_quota(
                    cur,
                    prefix,
                    (
                        quota_subject_type,
                        quota_subject_key,
                        quota_period,
                        quota_period_start,
                        quota_reserved_bytes,
                    ),
                    actual_bytes,
                    now,
                )

                await cur.execute(
                    f"UPDATE `{table}` SET `state` = %s, "
                    f"`bytes_sent` = GREATEST(`bytes_sent`, %s), "
                    f"`finished_at` = %s, `lease_until` = %s, `updated_at` = %s "
                    f"WHERE `id` = %s AND `state` IN ('reserved', 'started')",
                    (state, actual_bytes, now, now, now, reservation_id),
                )
                if cur.rowcount != 1:
                    raise RuntimeError("Download reservation finalization race")
                if active_id:
                    await cur.execute(
                        f"DELETE FROM `{prefix}active_downloads` WHERE `id` = %s",
                        (active_id,),
                    )
            await conn.commit()
        except Exception:
            await conn.rollback()
            raise

    for resource_type, resource_id in delete_after_limit:
        if resource_type == "file":
            await deletion.delete_file_after_limit(resource_id)
        elif resource_type == "collection":
            await deletion.delete_collection_after_limit(resource_id)
    return whole


async def _force_release_download_reservation(reservation_id: str, bytes_sent: int) -> bool:
    """The last resort for a reservation whose finalization keeps failing: released without counting."""
    pool = await db.get_db_pool()
    if not pool:
        raise RuntimeError("Database unavailable while releasing download")
    prefix = db.db_config_cache.get('prefix', '') if db.db_config_cache else ''
    table = f"{prefix}download_reservations"
    effects = f"{prefix}download_reservation_effects"
    tokens = f"{prefix}download_tokens"
    now = int(time.time())
    async with pool.acquire() as conn:
        await conn.begin()
        try:
            async with conn.cursor() as cur:
                await cur.execute(
                    f"SELECT `state`, `active_download_id`, `quota_subject_type`, "
                    f"`quota_subject_key`, `quota_period`, `quota_period_start`, "
                    f"`quota_reserved_bytes`, `bytes_sent` FROM `{table}` "
                    f"WHERE `id` = %s AND `lease_until` < %s FOR UPDATE",
                    (reservation_id, now),
                )
                row = await cur.fetchone()
                if not row or row[0] not in {"reserved", "started"}:
                    await conn.commit()
                    return False
                sent = max(0, int(bytes_sent), db.safe_int(row[7], 0))
                await cur.execute(
                    f"SELECT `resource_type`, `resource_id` FROM `{effects}` "
                    f"WHERE `reservation_id` = %s AND `effect_type` = 'one_time' "
                    f"AND `applied_at` IS NULL",
                    (reservation_id,),
                )
                for resource_type, resource_id in await cur.fetchall():
                    if resource_type not in {"file", "collection"}:
                        continue
                    resource_table = f"{prefix}{'files' if resource_type == 'file' else 'collections'}"
                    consumed = ", `consumed_at` = %s" if sent > 0 else ""
                    await cur.execute(
                        f"UPDATE `{resource_table}` SET `consume_reservation_id` = NULL{consumed} "
                        f"WHERE `id` = %s AND `consume_reservation_id` = %s "
                        f"AND `consumed_at` IS NULL",
                        ((now,) if sent > 0 else ()) + (resource_id, reservation_id),
                    )
                if sent > 0:
                    await cur.execute(
                        f"UPDATE `{tokens}` SET `used` = 1, `used_at` = COALESCE(`used_at`, %s), "
                        f"`reserved_until` = NULL WHERE `reservation_id` = %s",
                        (now, reservation_id),
                    )
                else:
                    await cur.execute(
                        f"UPDATE `{tokens}` SET `used` = 0, `reservation_id` = NULL, "
                        f"`reserved_until` = NULL WHERE `reservation_id` = %s AND `used_at` IS NULL",
                        (reservation_id,),
                    )
                await cur.execute(
                    f"UPDATE `{effects}` SET `applied_at` = %s "
                    f"WHERE `reservation_id` = %s AND `applied_at` IS NULL",
                    (now, reservation_id),
                )
                await _settle_reserved_quota(cur, prefix, tuple(row[2:7]), sent, now)
                await cur.execute(
                    f"UPDATE `{table}` SET `state` = 'released', "
                    f"`bytes_sent` = GREATEST(`bytes_sent`, %s), "
                    f"`finished_at` = %s, `lease_until` = %s, `updated_at` = %s "
                    f"WHERE `id` = %s AND `state` IN ('reserved', 'started')",
                    (sent, now, now, now, reservation_id),
                )
                if row[1]:
                    await cur.execute(
                        f"DELETE FROM `{prefix}active_downloads` WHERE `id` = %s",
                        (row[1],),
                    )
            await conn.commit()
        except Exception:
            await conn.rollback()
            raise
    return True


# Failed finalizations in a row per expired reservation, before the reaper releases it by force.
REAPER_FORCE_RELEASE_AFTER = 5
_reaper_failures: dict = {}


async def reap_expired_download_reservations(limit: int = 100) -> int:
    """Release expired leases. Each one on its own: a row that cannot be finalized is logged and skipped."""
    pool = await db.get_db_pool()
    if not pool:
        return 0
    prefix = db.db_config_cache.get('prefix', '') if db.db_config_cache else ''
    table = f"{prefix}download_reservations"
    now = int(time.time())
    async with pool.acquire() as conn:
        async with conn.cursor() as cur:
            await cur.execute(
                f"SELECT `id`, `bytes_sent` FROM `{table}` "
                f"WHERE `state` IN ('reserved', 'started') AND `lease_until` < %s "
                f"ORDER BY `lease_until` ASC LIMIT %s",
                (now, max(1, min(1000, int(limit)))),
            )
            expired = list(await cur.fetchall())

    released = 0
    for reservation_id, bytes_sent in expired:
        key = str(reservation_id)
        try:
            if await finish_download_reservation(
                key, "released", db.safe_int(bytes_sent), require_expired=True
            ) is not None:
                released += 1
            _reaper_failures.pop(key, None)
            continue
        except Exception as exc:
            failures = _reaper_failures.get(key, 0) + 1
            print(
                f"⚠️  Expired download {key[:12]} could not be released "
                f"(attempt {failures}): {type(exc).__name__}: {exc}"
            )
        if failures < REAPER_FORCE_RELEASE_AFTER:
            _reaper_failures[key] = failures
            continue
        try:
            if await _force_release_download_reservation(key, db.safe_int(bytes_sent)):
                released += 1
            _reaper_failures.pop(key, None)
            print(f"⚠️  Expired download {key[:12]} force-released after {failures} failed attempts")
        except Exception as exc:
            _reaper_failures[key] = failures
            print(f"⚠️  Force-release of download {key[:12]} failed: {type(exc).__name__}: {exc}")
    current = {str(reservation_id) for reservation_id, _bytes in expired}
    for key in [key for key in _reaper_failures if key not in current]:
        _reaper_failures.pop(key, None)
    return released


async def _reserve_download_slot_with_cursor(
    cur,
    prefix: str,
    ip: str,
    user_id: int | None,
    file_id: str,
    group_limits: dict,
) -> int:
    active_table = f"{prefix}active_downloads"
    now = int(time.time())
    group_files = db.safe_int(group_limits.get('concurrent_downloads'), 0)
    group_conn = db.safe_int(group_limits.get('concurrent_connections_per_file'), 0)
    limit_files = max(0, group_files)
    limit_conn = max(0, group_conn)
    same_client, client_params = addresses._same_client_condition("ip_address", ip)

    if limit_conn > 0:
        await cur.execute(
            f"SELECT COUNT(*) FROM `{active_table}` "
            f"WHERE {same_client} AND `file_id` = %s AND `heartbeat_at` >= %s AND `instance_id` NOT LIKE 'php-%%'",
            (*client_params, file_id, now - 3600),
        )
        if db.safe_int((await cur.fetchone() or (0,))[0]) >= limit_conn:
            raise HTTPException(
                status_code=429,
                detail="Too many concurrent connections for this file.",
            )

    if limit_files > 0:
        await cur.execute(
            f"SELECT COUNT(DISTINCT `file_id`) FROM `{active_table}` "
            f"WHERE {same_client} AND `file_id` <> %s AND `heartbeat_at` >= %s AND `instance_id` NOT LIKE 'php-%%'",
            (*client_params, file_id, now - 3600),
        )
        if db.safe_int((await cur.fetchone() or (0,))[0]) >= limit_files:
            raise HTTPException(status_code=429, detail="Too many concurrent downloads.")

    await cur.execute(
        f"INSERT INTO `{active_table}` "
        f"(`ip_address`, `file_id`, `started_at`, `instance_id`, `heartbeat_at`) "
        f"VALUES (%s, %s, %s, %s, %s)",
        (ip, file_id, now, config.INSTANCE_ID, now),
    )
    active_id = db.safe_int(cur.lastrowid)
    if active_id < 1:
        raise HTTPException(status_code=503, detail="Could not reserve download slot")
    return active_id


def _quota_period_window(period: str, now: int | None = None) -> tuple[int, int]:
    """UTC calendar window used consistently by reservations and the PHP status view."""
    current = datetime.fromtimestamp(now or int(time.time()), UTC)
    if period == "day":
        start = current.replace(hour=0, minute=0, second=0, microsecond=0)
        end = start + timedelta(days=1)
    elif period == "month":
        start = current.replace(day=1, hour=0, minute=0, second=0, microsecond=0)
        end = (
            start.replace(year=start.year + 1, month=1)
            if start.month == 12
            else start.replace(month=start.month + 1)
        )
    elif period == "year":
        start = current.replace(month=1, day=1, hour=0, minute=0, second=0, microsecond=0)
        end = start.replace(year=start.year + 1)
    else:
        period = "week"
        midnight = current.replace(hour=0, minute=0, second=0, microsecond=0)
        start = midnight - timedelta(days=midnight.weekday())
        end = start + timedelta(days=7)
    return int(start.timestamp()), int(end.timestamp())


async def _reserve_transfer_quota_with_cursor(
    cur,
    prefix: str,
    user_id: int | None,
    ip: str,
    group_limits: dict,
    requested_bytes: int,
) -> dict | None:
    limit = max(0, db.safe_int(group_limits.get("transfer_quota_bytes"), 0))
    requested = max(0, db.safe_int(requested_bytes, 0))
    if limit <= 0 or requested <= 0:
        return None
    period = str(group_limits.get("transfer_quota_period") or "week")
    if period not in {"day", "week", "month", "year"}:
        period = "week"
    period_start, _ = _quota_period_window(period)
    # The same rows as TransferQuotaRepository.php: a guest is one throttle key.
    subject_type = "user" if user_id else "ip"
    subject_key = str(user_id) if user_id else addresses.throttle_key(ip)
    table = f"{prefix}transfer_quota_usage"
    now = int(time.time())
    await cur.execute(
        f"INSERT INTO `{table}` (`subject_type`, `subject_key`, `period`, "
        f"`period_start`, `used_bytes`, `reserved_bytes`, `updated_at`) "
        f"VALUES (%s, %s, %s, %s, 0, 0, %s) "
        f"ON DUPLICATE KEY UPDATE `updated_at` = VALUES(`updated_at`)",
        (subject_type, subject_key, period, period_start, now),
    )
    await cur.execute(
        f"SELECT `used_bytes`, `reserved_bytes` FROM `{table}` "
        f"WHERE `subject_type` = %s AND `subject_key` = %s AND `period` = %s "
        f"AND `period_start` = %s FOR UPDATE",
        (subject_type, subject_key, period, period_start),
    )
    used, reserved = await cur.fetchone() or (0, 0)
    if db.safe_int(used) + db.safe_int(reserved) + requested > limit:
        raise HTTPException(
            status_code=429,
            detail="Transfer allowance exceeded for the current period.",
        )
    await cur.execute(
        f"UPDATE `{table}` SET `reserved_bytes` = `reserved_bytes` + %s, "
        f"`updated_at` = %s WHERE `subject_type` = %s AND `subject_key` = %s "
        f"AND `period` = %s AND `period_start` = %s",
        (requested, now, subject_type, subject_key, period, period_start),
    )
    return {
        "subject_type": subject_type,
        "subject_key": subject_key,
        "period": period,
        "period_start": period_start,
        "reserved_bytes": requested,
    }


async def _create_download_reservation_with_cursor(
    cur,
    prefix: str,
    resource_type: str,
    resource_id: str,
    token: str,
    active_id: int,
    user_id: int | None,
    ip: str,
    effects_to_reserve: list[tuple[str, str, str]],
    quota_reservation: dict | None = None,
    token_used: bool = False,
) -> str:
    if resource_type not in {"file", "collection"}:
        raise HTTPException(status_code=503, detail="Invalid download reservation type")
    reservation_id = secrets.token_hex(16)
    now = int(time.time())
    table = f"{prefix}download_reservations"
    token_table = f"{prefix}download_tokens"
    effects_table = f"{prefix}download_reservation_effects"

    if token_used:
        await cur.execute(
            f"UPDATE `{token_table}` SET `used_at` = COALESCE(`used_at`, %s) WHERE `token` = %s",
            (now, token),
        )
    else:
        await cur.execute(
            f"UPDATE `{token_table}` SET `used` = 1, `reservation_id` = %s, "
            f"`reserved_until` = %s, `used_at` = NULL "
            f"WHERE `token` = %s AND `used` = 0",
            (reservation_id, now + DOWNLOAD_LEASE_SECONDS, token),
        )
        if cur.rowcount != 1:
            raise HTTPException(status_code=403, detail="Invalid download token")

    await cur.execute(
        f"INSERT INTO `{table}` "
        f"(`id`, `resource_type`, `resource_id`, `token_fingerprint`, "
        f"`active_download_id`, `user_id`, `ip_address`, `state`, `bytes_sent`, "
        f"`lease_until`, `created_at`, `updated_at`, `quota_subject_type`, "
        f"`quota_subject_key`, `quota_period`, `quota_period_start`, "
        f"`quota_reserved_bytes`) "
        f"VALUES (%s, %s, %s, %s, %s, %s, %s, 'reserved', 0, %s, %s, %s, "
        f"%s, %s, %s, %s, %s)",
        (
            reservation_id,
            resource_type,
            resource_id,
            hashlib.sha256(token.encode()).hexdigest(),
            active_id,
            user_id,
            ip,
            now + DOWNLOAD_LEASE_SECONDS,
            now,
            now,
            quota_reservation.get("subject_type") if quota_reservation else None,
            quota_reservation.get("subject_key") if quota_reservation else None,
            quota_reservation.get("period") if quota_reservation else None,
            quota_reservation.get("period_start") if quota_reservation else None,
            quota_reservation.get("reserved_bytes", 0) if quota_reservation else 0,
        ),
    )
    if cur.rowcount != 1:
        raise HTTPException(status_code=503, detail="Could not create download reservation")

    unique_effects = sorted(set(effects_to_reserve))
    for effect_type, effect_resource_type, effect_resource_id in unique_effects:
        if (
            effect_type not in {"counter", "one_time"}
            or effect_resource_type not in {"file", "collection"}
        ):
            raise HTTPException(status_code=503, detail="Invalid download effect")
        if effect_type == "one_time":
            resource_table = (
                f"{prefix}files"
                if effect_resource_type == "file"
                else f"{prefix}collections"
            )
            await cur.execute(
                f"UPDATE `{resource_table}` SET `consume_reservation_id` = %s "
                f"WHERE `id` = %s AND `consumed_at` IS NULL "
                f"AND `consume_reservation_id` IS NULL",
                (reservation_id, effect_resource_id),
            )
            if cur.rowcount != 1:
                raise HTTPException(
                    status_code=410,
                    detail="A one-time link is already reserved or consumed",
                )
        await cur.execute(
            f"INSERT INTO `{effects_table}` "
            f"(`reservation_id`, `effect_type`, `resource_type`, `resource_id`, `applied_at`) "
            f"VALUES (%s, %s, %s, %s, NULL)",
            (
                reservation_id,
                effect_type,
                effect_resource_type,
                effect_resource_id,
            ),
        )
    return reservation_id
