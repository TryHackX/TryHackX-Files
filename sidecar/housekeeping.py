import asyncio
import subprocess
import time
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path

from . import accounting, config, db, deletion, settings, storage, upload_parts

MAINTENANCE_EXECUTOR = ThreadPoolExecutor(
    max_workers=1, thread_name_prefix="filehost-maintenance"
)

# The same scripts/cleanup.php a system cron would run. Off until it is switched on in the panel, so
# that an installation with a cron entry does not have two.
CLEANUP_SCRIPT = config.APP_DIR / "scripts" / "cleanup.php"


def _find_php_binary() -> str | None:
    """The PHP CLI: the setting, or whatever `php` resolves to."""
    configured = (settings.settings_cache.get('cron_php_binary') or '').strip()
    if configured:
        return configured if Path(configured).exists() else None
    from shutil import which
    return which('php')


async def _run_cleanup_once() -> tuple[bool, str]:
    """One run of scripts/cleanup.php in a thread, with a time limit. Returns (ok, last line of output)."""
    ok, line = await _start_cleanup()
    if not ok and "cleanup: FAILED" not in line:
        await _save_cleanup_error(line)
    return ok, line


async def _save_cleanup_error(message: str) -> None:
    try:
        pool = await db.get_db_pool()
        prefix = db.db_config_cache.get("prefix", "") if db.db_config_cache else ""
        async with pool.acquire() as conn:
            async with conn.cursor() as cur:
                for key, value in (("cron_last_attempt", str(int(time.time()))), ("cron_last_error", message[:1000])):
                    await cur.execute(
                        f"INSERT INTO `{prefix}settings` (`setting_key`, `setting_value`) VALUES (%s, %s) "
                        f"ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`)",
                        (key, value),
                    )
    except Exception as exc:
        print(f"The housekeeping error could not be saved: {type(exc).__name__}: {exc}", flush=True)


async def _start_cleanup() -> tuple[bool, str]:
    php = _find_php_binary()
    if not php:
        return False, "no PHP program found (its path can be given in Settings, System tab)"
    if not CLEANUP_SCRIPT.exists():
        return False, f"missing {CLEANUP_SCRIPT}"

    def _run():
        return subprocess.run(
            [php, str(CLEANUP_SCRIPT)],
            capture_output=True, encoding="utf-8", errors="replace", timeout=300,
            cwd=str(config.APP_DIR),
        )

    try:
        proc = await asyncio.get_running_loop().run_in_executor(MAINTENANCE_EXECUTOR, _run)
    except subprocess.TimeoutExpired:
        return False, "timed out after 300 s"
    except Exception as e:
        return False, str(e)

    output = (proc.stdout or proc.stderr or "").strip().splitlines()
    return proc.returncode == 0, (output[-1] if output else "no output")


class HousekeepingTimer:

    def __init__(self):
        self.started_at = None
        self.failures = 0

    def due(self, now: float, minutes: int) -> bool:
        if self.started_at is None:
            return True
        wait = min(minutes, 2 ** min(self.failures - 1, 10)) if self.failures else minutes
        return now - self.started_at >= wait * 60 - 1

    async def run(self, now: float) -> tuple[bool, str]:
        self.started_at = now
        ok, line = await _run_cleanup_once()
        self.failures = 0 if ok else self.failures + 1
        return ok, line


async def cleanup_scheduler():
    """Housekeeping on a timer, when it is switched on in the panel. The interval is read again before every run."""
    await asyncio.sleep(20)  # never compete with startup
    due = dict.fromkeys(("reaper", "limit", "quiet", "unfinished", "report"), 0.0)
    housekeeping = HousekeepingTimer()
    while True:
        try:
            await settings.update_settings()
            for job, every, work in (
                ("reaper", 0, accounting.reap_expired_download_reservations),
                ("limit", 0, deletion.finish_deletions_after_limit),
                ("quiet", 300, upload_parts.settle_quiet_uploads),
                ("unfinished", 3600, upload_parts.discard_interrupted_uploads),
                ("report", 86400, storage.reconcile_upload_storage),
            ):
                if time.monotonic() < due[job]:
                    continue
                due[job] = time.monotonic() + every
                try:
                    await work()
                except Exception as e:
                    # Its own guard: one failed job must not stop the maintenance below.
                    print(f"⚠️  scheduled job {job} failed: {type(e).__name__}: {e}", flush=True)
            if settings.settings_cache.get('cron_enabled'):
                minutes = max(1, int(settings.settings_cache.get('cron_interval', 15) or 15))
                if housekeeping.due(time.monotonic(), minutes):
                    ok, line = await housekeeping.run(time.monotonic())
                    # Flushed: output redirected to a file is buffered.
                    if ok:
                        config.info_log(f"cleanup: {line}")
                    else:
                        print(f"Cleanup warning: {line}", flush=True)
        except Exception as e:
            print(f"⚠️  cleanup scheduler error: {e}", flush=True)
        await asyncio.sleep(60)
