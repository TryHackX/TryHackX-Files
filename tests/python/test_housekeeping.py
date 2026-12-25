import asyncio
import sys

import pytest
import upload_server as us


def minutes_of_runs(monkeypatch, results, interval=15, length=60):
    answers = iter(results)
    monkeypatch.setattr(us, "_run_cleanup_once", lambda: _ready((next(answers, True), "line")))
    timer, runs = us.HousekeepingTimer(), []
    for minute in range(length):
        now = 1000.0 + minute * 60
        if timer.due(now, interval):
            runs.append(minute)
            asyncio.run(timer.run(now))
    return runs


async def _ready(value):
    return value


@pytest.mark.parametrize("results, runs", [
    ([True] * 9, [0, 15, 30, 45]),
    ([False] * 9, [0, 1, 3, 7, 15, 30, 45]),
    ([False, False, True, True], [0, 1, 3, 18, 33, 48]),
])
def test_a_failed_housekeeping_is_repeated_soon_and_then_less_often(monkeypatch, results, runs):
    assert minutes_of_runs(monkeypatch, results) == runs


def test_a_short_interval_is_never_exceeded(monkeypatch):
    assert minutes_of_runs(monkeypatch, [False] * 99, interval=2, length=9) == [0, 1, 3, 5, 7]


@pytest.mark.parametrize("script, ok, line, saved", [
    ("print('[x] cleanup: done in 5 ms')", True, "[x] cleanup: done in 5 ms", []),
    ("print('[x] cleanup: FAILED (storage) in 5 ms'); raise SystemExit(1)", False,
     "[x] cleanup: FAILED (storage) in 5 ms", []),
    ("import sys; sys.stderr.write('refuses to run as root'); raise SystemExit(77)", False,
     "refuses to run as root", ["refuses to run as root"]),
    (None, False, "no PHP program found (its path can be given in Settings, System tab)",
     ["no PHP program found (its path can be given in Settings, System tab)"]),
])
def test_only_what_the_script_could_not_say_itself_is_saved(monkeypatch, tmp_path, script, ok, line, saved):
    file = tmp_path / "cleanup.php"
    file.write_text(script or "", encoding="utf-8")
    monkeypatch.setattr(us, "CLEANUP_SCRIPT", file)
    monkeypatch.setattr(us, "_find_php_binary", lambda: sys.executable if script else None)
    errors = []

    async def save(message):
        errors.append(message)

    monkeypatch.setattr(us, "_save_cleanup_error", save)

    assert asyncio.run(us._run_cleanup_once()) == (ok, line)
    assert errors == saved


def test_every_background_job_runs_even_when_the_one_before_it_fails(monkeypatch, capsys):
    done = []

    def job(name):
        async def run():
            done.append(name)
            raise RuntimeError(f"{name} is broken")

        return run

    async def nap(seconds):
        if seconds == 60:
            raise asyncio.CancelledError

    monkeypatch.setattr(us, "update_settings", lambda: _ready(None))
    monkeypatch.setitem(us.settings_cache, "cron_enabled", True)
    names = ["reap_expired_download_reservations", "finish_deletions_after_limit", "discard_interrupted_uploads",
             "reconcile_upload_storage", "_run_cleanup_once"]
    for name in names:
        monkeypatch.setattr(us, name, job(name))
    monkeypatch.setattr(us.asyncio, "sleep", nap)

    with pytest.raises(asyncio.CancelledError):
        asyncio.run(us.cleanup_scheduler())

    assert done == names
    assert "finish_deletions_after_limit is broken" in capsys.readouterr().out
