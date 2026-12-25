import asyncio
import json
import os
import threading
import time
from types import SimpleNamespace

import pytest
import upload_server as us
from fakes import ScriptedCursor, answering, nothing, use_pool

NOBODY = SimpleNamespace(headers={})
FILM = ("holiday.mp4", 4, "video/mp4", None, None, None, 0, 0)


class Gallery:
    def __init__(self, monkeypatch, tmp_path):
        self.uploads, self.thumbs = tmp_path / "uploads", tmp_path / "thumbs"
        self.uploads.mkdir()
        self.thumbs.mkdir()
        self.runs = []
        self.outcome = "done"
        self.delay = 0.0
        self.during = nothing
        self.cursor = ScriptedCursor()
        use_pool(monkeypatch, self.cursor)
        for name, value in (
            ("UPLOADS_DIR", self.uploads), ("THUMBS_DIR", self.thumbs), ("THUMBS_AVAILABLE", True),
            ("update_settings", nothing), ("thumb_locks", {}), ("thumb_negative_cache", {}),
            ("resolve_storage_file", answering(self.uploads / "source")),
            ("_generate_thumbnail_bounded", self._generate),
        ):
            monkeypatch.setattr(us, name, value)
        self.holds(FILM)

    def holds(self, row):
        self.cursor.answers = [("FROM `fh_files`", row)]

    async def _generate(self, _src, _mime, dest, _max_edge):
        self.runs.append(dest.stem)
        await asyncio.sleep(self.delay)
        await self.during()
        if self.outcome == "done":
            dest.write_bytes(b"jpeg")
        return self.outcome

    def ask(self, *ids):
        async def one(file_id):
            try:
                return (await us.thumbnail(NOBODY, file_id)).status_code
            except us.HTTPException as refused:
                if refused.status_code == 503:
                    assert refused.headers == {"Retry-After": "5"}
                return refused.status_code

        async def everybody():
            return await asyncio.gather(*(one(file_id) for file_id in ids))

        return asyncio.run(everybody())

    def forget_like_a_restart(self):
        us.thumb_negative_cache.clear()


@pytest.fixture
def gallery(monkeypatch, tmp_path):
    return Gallery(monkeypatch, tmp_path)


class TestQueue:
    def test_thirty_requests_for_one_broken_film_run_it_once(self, gallery):
        gallery.outcome, gallery.delay = "unreadable", 0.2
        started = time.monotonic()

        answers = gallery.ask(*["film1"] * 30)

        assert gallery.runs == ["film1"]
        assert sorted(answers) == [404] * us.THUMB_QUEUE_PER_FILE + [503] * (30 - us.THUMB_QUEUE_PER_FILE)
        assert time.monotonic() - started < 1.5
        assert us.thumb_locks == {}

    def test_three_requests_for_a_good_one_share_a_run(self, gallery):
        gallery.delay = 0.05

        assert gallery.ask("film1", "film1", "film1") == [200, 200, 200]
        assert gallery.runs == ["film1"]

    def test_all_files_together_have_a_limit(self, gallery):
        gallery.delay = 0.05
        files = [f"film{number}" for number in range(us.THUMB_QUEUE_TOTAL + 3)]

        answers = gallery.ask(*files)

        assert answers == [200] * us.THUMB_QUEUE_TOTAL + [503] * 3
        assert gallery.ask(files[-1]) == [200], "a refused file is not remembered as broken"


class TestFailuresAreRemembered:
    @pytest.mark.parametrize("outcome, days", [("unreadable", 7), ("timeout", 1)])
    def test_across_a_restart(self, gallery, outcome, days):
        gallery.outcome = outcome
        marker = gallery.thumbs / "film1.brak"

        assert gallery.ask("film1") == [404]
        assert marker.stat().st_size == 0
        assert marker.stat().st_mtime == pytest.approx(time.time() + days * 86400, abs=60)

        gallery.forget_like_a_restart()
        assert gallery.ask("film1") == [404]
        assert gallery.runs == ["film1"]

        os.utime(marker, (time.time() - 1,) * 2)
        gallery.forget_like_a_restart()
        gallery.outcome = "done"
        assert gallery.ask("film1") == [200]

    def test_a_failure_of_the_server_itself_is_not_blamed_on_the_file(self, gallery):
        gallery.outcome = "failed"

        assert gallery.ask("film1") == [404]
        assert list(gallery.thumbs.iterdir()) == []
        assert gallery.ask("film1") == [404] and gallery.runs == ["film1"], "but it is not repeated at once"

    def test_the_memory_of_failures_is_bounded(self, gallery):
        for index in range(1100):
            us._remember_thumbnail_failure(f"file-{index}")

        assert len(us.thumb_negative_cache) == 1000
        assert "file-1099" in us.thumb_negative_cache


class TestWhoSeesAThumbnail:
    @pytest.mark.parametrize("row, status", [
        (FILM, 200),
        (("a.jpg", 4, "image/jpeg", None, None, 5, 4, 0), 200),
        (None, 404),
        (("a.jpg", 4, "image/jpeg", "hash", None, None, 0, 0), 403),
        (("a.jpg", 4, "image/jpeg", None, None, None, 0, 1), 403),
        (("a.jpg", 4, "image/jpeg", None, 1000, None, 0, 0), 410),
        (("a.jpg", 4, "image/jpeg", None, None, 5, 5, 0), 410),
        (("a.pdf", 4, "application/pdf", None, None, None, 0, 0), 404),
        (("a.heic", 4, "image/heic", None, None, None, 0, 0), 404),
        (("a.jpg", 10**12, "image/jpeg", None, None, None, 0, 0), 413),
    ])
    def test_the_rules_hold_for_a_cached_one_too(self, gallery, row, status):
        gallery.holds(row)
        assert gallery.ask("abc123") == [status]
        assert gallery.runs == (["abc123"] if status == 200 else [])

        (gallery.thumbs / "abc123.jpg").write_bytes(b"cached")
        assert gallery.ask("abc123") == [200 if status == 413 else status]

    def test_a_database_failure_answers_503(self, gallery, monkeypatch):
        async def no_database():
            raise RuntimeError("Database unavailable while loading settings")

        monkeypatch.setattr(us, "update_settings", no_database)

        with pytest.raises(us.HTTPException) as refused:
            asyncio.run(us.thumbnail(NOBODY, "abc123"))
        assert refused.value.status_code == 503

    @pytest.mark.parametrize("row, status", [
        (None, 404),
        (("holiday.mp4", 4, "video/mp4", "hash", None, None, 0, 0), 403),
    ])
    def test_a_file_deleted_or_protected_meanwhile_leaves_nothing(self, gallery, row, status):
        async def changed():
            gallery.holds(row)

        gallery.during = changed

        assert gallery.ask("film1") == [status]
        assert gallery.runs == ["film1"] and list(gallery.thumbs.iterdir()) == []


class TestSizeSetting:
    @pytest.mark.parametrize("stored, used", [
        ("64", 64), ("800", 800), ("2000", 2000),
        ("0", 400), ("63", 400), ("2001", 400), ("-100", 400), ("big", 400), ("", 400), (None, 400),
    ])
    def test_a_size_out_of_range_never_reaches_the_generator(self, monkeypatch, stored, used):
        cursor = ScriptedCursor(all_answers=[("FROM `fh_settings`", [("thumbnail_max_px", stored)])])
        use_pool(monkeypatch, cursor)
        monkeypatch.setattr(us, "settings_cache", dict(us.settings_cache, checked_at=0, thumb_max=1))

        asyncio.run(us.update_settings())

        assert us.settings_cache["thumb_max"] == used


class TestWorkerProcess:
    @pytest.fixture(autouse=True)
    def _folders(self, monkeypatch, tmp_path):
        self.source = tmp_path / "uploads" / "abc123" / "secret plan.png"
        self.source.parent.mkdir(parents=True)
        self.thumbs = tmp_path / "thumbs"
        self.thumbs.mkdir()
        monkeypatch.setattr(us, "UPLOADS_DIR", tmp_path / "uploads")
        monkeypatch.setattr(us, "THUMBS_DIR", self.thumbs)
        monkeypatch.setattr(us, "thumb_log_state", {"next": 0.0})

    def _run(self):
        return us._run_thumbnail_worker(self.source, "image/png", self.thumbs / "abc123.jpg", 400)

    def test_the_real_process_makes_a_thumbnail(self, capsys):
        from PIL import Image

        Image.new("RGB", (1200, 600), "red").save(self.source)

        assert self._run() == "done"
        with Image.open(self.thumbs / "abc123.jpg") as thumbnail:
            assert thumbnail.format == "JPEG" and thumbnail.size == (400, 200)
        assert os.listdir(self.thumbs) == ["abc123.jpg"]
        assert capsys.readouterr().out == ""

    def test_the_reason_of_a_failure_is_logged_once_a_minute(self, capsys):
        self.source.write_bytes(b"not a picture")

        assert self._run() == "unreadable"
        assert self._run() == "unreadable"

        lines = capsys.readouterr().out.splitlines()
        assert len(lines) == 1
        assert lines[0].startswith("Thumbnail of abc123 failed (exit 1): cannot identify image file")
        assert "secret" not in lines[0]
        assert list(self.thumbs.iterdir()) == []

    def test_a_file_outside_the_uploads_is_refused(self, tmp_path):
        self.source = tmp_path / "elsewhere.png"
        self.source.write_bytes(b"x")

        assert self._run() == "failed"

    def test_the_process_gets_no_secrets_from_the_service(self, monkeypatch, tmp_path):
        stand_in = tmp_path / "worker.py"
        stand_in.write_text(
            "import json, os, sys\nwith open(sys.argv[3], 'w') as file: json.dump(dict(os.environ), file)\n",
            encoding="utf-8",
        )
        monkeypatch.setattr(us, "THUMB_WORKER", stand_in)
        monkeypatch.setenv("FILEHOST_DB_PASS", "secret")
        monkeypatch.setenv("LANG", "pl_PL.UTF-8")

        assert self._run() == "done"

        environment = json.loads((self.thumbs / "abc123.jpg").read_text())
        assert "FILEHOST_DB_PASS" not in environment
        assert environment["LANG"] == "pl_PL.UTF-8"

    def test_a_process_that_hangs_is_killed(self, monkeypatch):
        state = {"killed": False, "calls": 0}

        class Process:
            returncode = None

            def communicate(self, timeout=None):
                state["calls"] += 1
                if state["calls"] == 1:
                    raise us.subprocess.TimeoutExpired("thumbnail", timeout)
                self.returncode = -1
                return (b"", b"")

            def kill(self):
                state["killed"] = True

        monkeypatch.setattr(us.subprocess, "Popen", lambda *args, **kwargs: Process())

        assert self._run() == "timeout"
        assert state == {"killed": True, "calls": 2}

    def test_the_whole_process_group_is_killed(self, monkeypatch):
        killed = []

        class Process:
            pid = 4242

            def kill(self):
                killed.append("worker")

        monkeypatch.setattr(us.os, "killpg", lambda pid, sig: killed.append(("group", pid, sig)), raising=False)
        monkeypatch.setattr(us.signal, "SIGKILL", 9, raising=False)

        us._kill_worker_tree(Process(), posix=True)

        assert killed == [("group", 4242, 9), "worker"]

    def test_generation_does_not_block_the_event_loop(self, monkeypatch, tmp_path):
        loop_ran = threading.Event()
        monkeypatch.setattr(
            us, "_run_thumbnail_worker", lambda *_args: "done" if loop_ran.wait(10) else "blocked"
        )

        async def scenario():
            monkeypatch.setattr(us, "thumb_semaphore", asyncio.Semaphore(1))
            task = asyncio.create_task(us._generate_thumbnail_bounded(
                tmp_path / "source", "image/jpeg", tmp_path / "dest", 400,
            ))
            await asyncio.sleep(0)
            loop_ran.set()
            return await task

        assert asyncio.run(scenario()) == "done"
