import time

from fastapi import HTTPException

from . import db

THUMB_MAX_DEFAULT = 400  # longest edge in px, when the panel setting is unset or out of range

BLOCKED_EXTENSIONS = frozenset({
    'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar',
    'exe', 'bat', 'cmd', 'sh', 'bash', 'cgi', 'pl', 'py', 'rb',
    'asp', 'aspx', 'jsp', 'jspx', 'cfm',
    'html', 'htm', 'xhtml', 'svg', 'svgz', 'shtml', 'xml',
    'htaccess', 'htpasswd',
    'scr', 'com', 'pif', 'msi', 'lnk', 'hta', 'vbs', 'ps1',
})

settings_cache = {
    'blocked_extensions': None,
    'max_file_size': 5 * 1024 * 1024 * 1024,  # 5 GiB
    'max_upload_folder_mb': 0,  # 0 = unlimited
    'min_free_disk_mb': 5120,
    'guest_daily_upload_mb': 2048,  # 0 = unlimited
    'short_links': True,
    'groups': {},  # {group_id: {limit_upload, limit_download, max_file_size_mb, ...}}
    'default_group_id': None,  # the group of accounts without one
    'thumb_max': THUMB_MAX_DEFAULT,  # longest edge in px
    'collection_counts_files': False,  # does a ZIP count as a download of each file in it?
    'collection_protected_file_policy': 'prompt_skip',
    'download_token_ttl': 900,
    'download_resume_hours': 24,
    'download_finish_minutes': 60,
    'upload_resume_hours': 24,
    'upload_part': 16 * 1024 * 1024,
    'preview_key': '',
    'preview_max_per_ip': 12,
    'embed_cache_minutes': 10,
    'files_per_session': 0,
    'maintenance': False,
    'maintenance_message': '',
    'cron_enabled': False,
    'cron_interval': 15,  # minutes between runs
    'cron_php_binary': '',  # empty = whatever `php` resolves to
    'checked_at': 0
}

SETTING_KEYS = (
    'blocked_extensions', 'system_max_file_size_mb', 'max_upload_folder_mb', 'min_free_disk_mb',
    'guest_daily_upload_mb', 'metrics_token', 'thumbnail_max_px', 'collection_counts_file_downloads',
    'collection_protected_file_policy', 'cron_enabled', 'cron_interval', 'cron_php_binary', 'download_token_ttl',
    'download_resume_hours', 'download_finish_minutes', 'recaptcha_max_files_per_session_auth',
    'upload_resume_hours', 'upload_part_mb', 'preview_key', 'preview_max_per_ip', 'embed_cache_minutes',
    'maintenance_mode', 'maintenance_message', 'short_links',
)


def share_path(page: str, resource: str) -> str:
    short = {"download.php": "f", "collection.php": "c"}[page]
    return f"/{short}/{resource}" if settings_cache["short_links"] else f"/{page}?id={resource}"


def _apply_settings(stored: dict) -> None:
    def number(key: str, default: int) -> int:
        value = stored.get(key)
        return max(0, db.safe_int(value, default)) if value not in (None, '') else default

    extensions = {ext.strip().lower() for ext in str(stored.get('blocked_extensions') or '').split(',') if ext.strip()}
    settings_cache['blocked_extensions'] = extensions or set(BLOCKED_EXTENSIONS)
    largest = number('system_max_file_size_mb', 0)
    if largest > 0:
        settings_cache['max_file_size'] = largest * 1024 * 1024
    settings_cache['max_upload_folder_mb'] = number('max_upload_folder_mb', 0)
    settings_cache['min_free_disk_mb'] = number('min_free_disk_mb', 5120)
    settings_cache['guest_daily_upload_mb'] = number('guest_daily_upload_mb', 2048)
    settings_cache['download_token_ttl'] = number('download_token_ttl', 900) or 900
    settings_cache['download_resume_hours'] = number('download_resume_hours', 24)
    settings_cache['download_finish_minutes'] = number('download_finish_minutes', 60)
    settings_cache['upload_resume_hours'] = number('upload_resume_hours', 24)
    settings_cache['upload_part'] = max(1, number('upload_part_mb', 16)) * 1024 * 1024
    settings_cache['preview_key'] = str(stored.get('preview_key') or '')
    settings_cache['preview_max_per_ip'] = max(1, number('preview_max_per_ip', 12))
    settings_cache['embed_cache_minutes'] = min(1440, number('embed_cache_minutes', 10))
    settings_cache['files_per_session'] = number('recaptcha_max_files_per_session_auth', 0)
    settings_cache['short_links'] = str(stored.get('short_links') or '1') == '1'
    settings_cache['maintenance'] = str(stored.get('maintenance_mode') or '0') == '1'
    settings_cache['maintenance_message'] = str(stored.get('maintenance_message') or '').strip()
    # Bearer token of /metrics; empty = only from this machine.
    settings_cache['metrics_token'] = stored.get('metrics_token') or ''
    # Limited, so a bad value cannot ask Pillow for a gigapixel.
    thumb_px = db.safe_int(stored.get('thumbnail_max_px'), 0)
    settings_cache['thumb_max'] = thumb_px if 64 <= thumb_px <= 2000 else THUMB_MAX_DEFAULT
    settings_cache['collection_counts_files'] = str(stored.get('collection_counts_file_downloads')) == '1'
    policy = str(stored.get('collection_protected_file_policy') or 'prompt_skip')
    settings_cache['collection_protected_file_policy'] = (
        policy if policy in {'prompt_skip', 'remember_access', 'require_collection_password'} else 'prompt_skip'
    )
    settings_cache['cron_enabled'] = str(stored.get('cron_enabled')) == '1'
    settings_cache['cron_interval'] = db.safe_int(stored.get('cron_interval'), 15) or 15
    settings_cache['cron_php_binary'] = (stored.get('cron_php_binary') or '').strip()


async def update_settings():
    """Update settings from database"""
    global settings_cache
    
    if time.time() - settings_cache['checked_at'] < 60 and settings_cache['blocked_extensions'] is not None:
        return

    pool = await db.get_db_pool()
    if not pool:
        raise RuntimeError("Database unavailable while loading settings")

    try:
        prefix = db.db_config_cache.get('prefix', '') if db.db_config_cache else ''
        table = f"{prefix}settings"

        async with pool.acquire() as conn:
            async with conn.cursor() as cur:
                await cur.execute(
                    f"SELECT `setting_key`, `setting_value` FROM `{table}` "
                    f"WHERE `setting_key` IN ({', '.join(['%s'] * len(SETTING_KEYS))})",
                    SETTING_KEYS,
                )
                _apply_settings({str(key): value for key, value in await cur.fetchall()})

                # A missing table must not stop the rest from loading.
                try:
                    groups_table = f"{prefix}groups"
                    await cur.execute(
                        f"SELECT `id`, `slug`, `max_file_size_mb`, `max_files_per_session`, `storage_quota_mb`, "
                        f"`limit_upload`, `limit_download`, `concurrent_downloads`, "
                        f"`concurrent_connections_per_file`, `transfer_quota_bytes`, "
                        f"`transfer_quota_period`, `is_default` "
                        f"FROM `{groups_table}`"
                    )
                    grows = await cur.fetchall()
                    groups_map = {}
                    default_gid = None
                    for r in grows:
                        gid = r[0]
                        groups_map[gid] = {
                            'slug': str(r[1] or ''),
                            'max_file_size_mb': db.safe_int(r[2]),
                            'max_files_per_session': db.safe_int(r[3]),
                            'storage_quota_mb': db.safe_int(r[4]),
                            'limit_upload': db.safe_int(r[5]),
                            'limit_download': db.safe_int(r[6]),
                            'concurrent_downloads': db.safe_int(r[7]),
                            'concurrent_connections_per_file': db.safe_int(r[8]),
                            'transfer_quota_bytes': db.safe_int(r[9]),
                            'transfer_quota_period': str(r[10] or 'week'),
                        }
                        if r[11]:
                            default_gid = gid
                    settings_cache['groups'] = groups_map
                    settings_cache['default_group_id'] = default_gid
                except Exception as ge:
                    # Transfers refuse to run without group limits (503), never unthrottled.
                    print(f"⚠️  Failed to load groups: {ge}")

                settings_cache['checked_at'] = time.time()

    except Exception as e:
        print(f"⚠️  Failed to update settings: {e}")
        if settings_cache['blocked_extensions'] is None:
            settings_cache['blocked_extensions'] = set(BLOCKED_EXTENSIONS)


def _merge_group_limits(primary: dict, staff: dict | None) -> dict:
    """Return the more favourable limits from the plan/default and staff profiles."""
    if not staff:
        return dict(primary)
    merged = dict(primary)
    unlimited_fields = (
        "max_file_size_mb",
        "max_files_per_session",
        "storage_quota_mb",
        "limit_upload",
        "limit_download",
        "concurrent_downloads",
        "concurrent_connections_per_file",
    )
    for field in unlimited_fields:
        inherited = settings_cache["files_per_session"] if field == "max_files_per_session" else 0
        plan_value = max(0, db.safe_int(primary.get(field), 0)) or inherited
        staff_value = max(0, db.safe_int(staff.get(field), 0)) or inherited
        merged[field] = 0 if plan_value == 0 or staff_value == 0 else max(plan_value, staff_value)

    periods = {"day": 86400, "week": 7 * 86400, "month": 30 * 86400, "year": 365 * 86400}
    plan_quota = max(0, db.safe_int(primary.get("transfer_quota_bytes"), 0))
    staff_quota = max(0, db.safe_int(staff.get("transfer_quota_bytes"), 0))
    plan_period = str(primary.get("transfer_quota_period") or "week")
    staff_period = str(staff.get("transfer_quota_period") or "week")
    if plan_quota == 0 or staff_quota == 0:
        merged["transfer_quota_bytes"] = 0
        merged["transfer_quota_period"] = plan_period if plan_quota == 0 else staff_period
    elif staff_quota / periods.get(staff_period, periods["week"]) > plan_quota / periods.get(plan_period, periods["week"]):
        merged["transfer_quota_bytes"] = staff_quota
        merged["transfer_quota_period"] = staff_period
    else:
        merged["transfer_quota_bytes"] = plan_quota
        merged["transfer_quota_period"] = plan_period
    return merged


async def get_user_group_limits(user_id, cur=None):
    """The limits of a registered user's group, or of the default group. A caller that already holds a connection MUST pass its
    cursor, or a full pool ends in a deadlock."""
    groups = settings_cache.get('groups') or {}
    if not groups:
        raise HTTPException(status_code=503, detail="User group limits unavailable")
    if not user_id:
        for limits in groups.values():
            if limits.get('slug') == 'guest':
                return limits
        raise HTTPException(status_code=503, detail="Guest group limits unavailable")

    gid = None
    staff_gid = None
    prefix = db.db_config_cache.get('prefix', '') if db.db_config_cache else ''

    async def lookup(active_cursor):
        await active_cursor.execute(
            f"SELECT `group_id`, `staff_group_id`, `role` FROM `{prefix}users` "
            f"WHERE `id` = %s AND `is_active` = 1",
            (user_id,),
        )
        return await active_cursor.fetchone()

    try:
        if cur is not None:
            row = await lookup(cur)
        else:
            pool = await db.get_db_pool()
            if not pool:
                raise HTTPException(status_code=503, detail="Database unavailable")
            async with pool.acquire() as conn:
                async with conn.cursor() as own_cursor:
                    row = await lookup(own_cursor)
    except HTTPException:
        raise
    except Exception as e:
        raise HTTPException(status_code=503, detail="User group lookup unavailable") from e
    if not row:
        raise HTTPException(status_code=403, detail="User is inactive")
    if row[0]:
        gid = row[0]
    if str(row[2] or "") == "moderator":
        staff_gid = row[1]

    primary = groups.get(gid) if gid else None
    if not primary:
        dgid = settings_cache.get('default_group_id')
        primary = groups.get(dgid) if dgid else None
    if primary:
        staff = groups.get(staff_gid) if staff_gid else None
        if staff_gid and (not staff or staff.get("slug") != "moderator"):
            raise HTTPException(status_code=503, detail="Moderator group limits unavailable")
        return _merge_group_limits(primary, staff)
    raise HTTPException(status_code=503, detail="Default user group is unavailable")
