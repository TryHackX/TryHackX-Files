import asyncio
import hashlib
import json

import pytest
import upload_server as us
from fakes import UploadDatabase, http_request, nothing, receive_chunks, use_pool

GROUPS = {
    1: {"slug": "user", "max_file_size_mb": 1, "max_files_per_session": 0, "storage_quota_mb": 0,
        "limit_upload": 0},
    2: {"slug": "guest", "max_file_size_mb": 1, "max_files_per_session": 0, "storage_quota_mb": 0,
        "limit_upload": 0},
}
MIB = 1024 * 1024
BODY = b"FH-" * 4000


class Site:
    def __init__(self, monkeypatch, tmp_path, database):
        self.database = database
        self.uploads = tmp_path / "uploads"
        self.staging = self.uploads / ".staging"
        self.staging.mkdir(parents=True)
        use_pool(monkeypatch, database)
        monkeypatch.setattr(us, "UPLOADS_DIR", self.uploads)
        monkeypatch.setattr(us, "STAGING_DIR", self.staging)
        monkeypatch.setattr(us, "update_settings", nothing)
        monkeypatch.setattr(us, "settings_cache", dict(
            us.settings_cache, checked_at=1, blocked_extensions={"php"}, max_file_size=5 * MIB,
            max_upload_folder_mb=0, min_free_disk_mb=0, guest_daily_upload_mb=0,
            groups=GROUPS, default_group_id=1,
        ))
        for name in ("active_staging", "active_reservations"):
            monkeypatch.setattr(us, name, set())
        monkeypatch.setattr(us, "guest_uploads", {})

    def _request(self, path, body, gone):
        receive, self.received = receive_chunks(list(body))

        async def leaving():
            return {**await receive(), "more_body": True}

        return http_request(path, receive=leaving if gone else receive, method="POST")

    def upload(self, body=(BODY,), length=None, token=UploadDatabase.TOKEN, name="report.txt", gone=False):
        length = sum(map(len, body)) if length is None else length
        return asyncio.run(us.stream_upload(self._request("/upload", body, gone), name, length, token, None))

    def sharex(self, body=(BODY,), length=None, key=UploadDatabase.API_KEY, name="report.txt", gone=False):
        length = sum(map(len, body)) if length is None else length
        return asyncio.run(us.sharex_upload(
            self._request("/sharex", body, gone), name, length, f"Bearer {key}", None
        ))

    def stored(self):
        return [path for path in self.uploads.iterdir() if path.name != ".staging"]

    def assert_nothing_left(self):
        assert self.stored() == []
        assert list(self.staging.iterdir()) == []
        assert self.database.reservations == {}
        assert self.database.session_files == 0
        assert us.active_staging == set() and us.active_reservations == set() and us.guest_uploads == {}
        assert "active" not in self.database.live.values()
        assert set(self.database.files) <= {"old"}


@pytest.fixture
def site(monkeypatch, tmp_path):
    def build(**database):
        return Site(monkeypatch, tmp_path, UploadDatabase(**database))

    return build


def refused(call, status):
    with pytest.raises(us.HTTPException) as answer:
        call()
    assert answer.value.status_code == status
    return answer.value


class TestUploadFromThePage:
    def test_the_whole_way_of_one_file(self, site):
        page = site()

        response = page.upload(body=(BODY[:5000], BODY[5000:]))

        file_id, delete_token = response.body.decode().split(":")
        directory = page.uploads / file_id
        assert page.stored() == [directory]
        assert (directory / "report.txt").read_bytes() == BODY
        manifest = json.loads((directory / us.STORAGE_MANIFEST_NAME).read_text(encoding="utf-8"))
        assert manifest["sha256"] == hashlib.sha256(BODY).hexdigest() and manifest["size"] == len(BODY)
        row = next(p for q, p in page.database.queries if q.startswith("INSERT INTO `fh_files`"))
        assert row[:4] == (file_id, "report.txt", "text/plain", len(BODY))
        assert row[4] == "sha256:" + hashlib.sha256(delete_token.encode()).hexdigest()
        assert row[6] == "203.0.113.9" and row[7] is None
        assert page.database.session_files == 1
        assert page.database.reservations == {} and page.database.live == {}
        assert list(page.staging.iterdir()) == []

    @pytest.mark.parametrize("token", [None, "", "d" * 64])
    def test_no_valid_token(self, site, token):
        page = site()

        refused(lambda: page.upload(token=token), 403)

        assert page.received["calls"] == 0, "refused before the body is read"
        page.assert_nothing_left()

    def test_a_banned_address(self, site):
        page = site()
        page.database.banned = True

        refused(page.upload, 403)

        page.assert_nothing_left()

    def test_a_size_over_the_group_limit_is_refused_unread(self, site):
        page = site()

        refused(lambda: page.upload(length=MIB + 1), 413)

        assert page.received["calls"] == 0
        page.assert_nothing_left()

    def test_more_bytes_than_the_limit_on_the_way(self, site):
        page = site()

        refused(lambda: page.upload(body=[b"x" * 400_000] * 4, length=1000), 413)

        page.assert_nothing_left()

    @pytest.mark.parametrize("announced", [len(BODY) + 1, len(BODY) - 1])
    def test_a_length_other_than_announced(self, site, announced):
        page = site()

        refused(lambda: page.upload(length=announced), 400)

        page.assert_nothing_left()

    def test_an_empty_file(self, site):
        page = site()

        refused(lambda: page.upload(body=(b"",), length=0), 400)

        page.assert_nothing_left()

    def test_a_connection_lost_half_way(self, site):
        page = site()

        refused(lambda: page.upload(body=(BODY[:3000],), length=len(BODY), gone=True), 500)

        page.assert_nothing_left()

    def test_an_administrator_stops_it(self, site):
        page = site()
        page.database.killed = True

        response = page.upload(body=[b"x" * 1000] * 50)

        assert response.status_code == 409
        assert json.loads(response.body)["code"] == "cancelled"
        assert page.received["calls"] < 50, "the rest of the body is not read"
        assert page.database.live == {5: "cancelled"}, "the page still sees why it stopped"
        page.assert_nothing_left()

    def test_a_full_session(self, site):
        page = site(session_limit=1)
        page.database.session_files = 1

        refused(page.upload, 429)

        assert page.database.session_files == 1
        assert page.stored() == [] and list(page.staging.iterdir()) == []
        assert page.database.reservations == {}

    def test_the_database_refuses_the_row(self, site):
        page = site()
        page.database.fail_on = "INSERT INTO `fh_files`"

        refused(page.upload, 503)

        page.assert_nothing_left()

    def test_the_group_speed_limit_is_applied(self, site, monkeypatch):
        page = site()
        monkeypatch.setitem(us.settings_cache, "groups", {**GROUPS, 2: {**GROUPS[2], "limit_upload": 4096}})
        limits = []
        throttled = us.throttled_iterator

        def recording(iterator, limit):
            limits.append(limit)
            return throttled(iterator, 10 * MIB)

        monkeypatch.setattr(us, "throttled_iterator", recording)

        assert page.upload().status_code == 200
        assert limits == [4096]


class TestAccountSpace:
    @pytest.mark.parametrize("stored, limit, fits", [
        (10**12, 0, True),
        (0, len(BODY), True),
        (1, len(BODY), False),
        (5000, 4000, False),
    ])
    def test_the_account_limit(self, site, stored, limit, fits):
        page = site(user_id=7, storage_limit=limit, stored=stored)

        if fits:
            assert page.upload().status_code == 200
        else:
            assert refused(page.upload, 507).detail == "Storage quota exceeded"
            page.assert_nothing_left()

    def test_bytes_of_running_uploads_count(self, site):
        page = site(user_id=7, storage_limit=2 * len(BODY))
        page.database.reservations["running"] = len(BODY) + 1

        assert refused(page.upload, 507).detail == "Storage quota exceeded"

        assert page.database.reservations == {"running": len(BODY) + 1}

    def test_the_group_quota_applies_without_a_limit_of_the_account(self, site, monkeypatch):
        page = site(user_id=7, stored=MIB)
        monkeypatch.setitem(us.settings_cache, "groups", {**GROUPS, 1: {**GROUPS[1], "storage_quota_mb": 1}})

        refused(page.upload, 507)

        page.assert_nothing_left()

    def test_the_folder_limit_counts_everybody(self, site, monkeypatch):
        page = site(stored=MIB)
        monkeypatch.setitem(us.settings_cache, "max_upload_folder_mb", 1)

        assert refused(page.upload, 507).detail == "Server storage limit reached"

        page.assert_nothing_left()


class TestDiskSpace:
    @staticmethod
    def _free(monkeypatch, site_, free, kept_mb):
        monkeypatch.setitem(us.settings_cache, "min_free_disk_mb", kept_mb)
        monkeypatch.setattr(us.shutil, "disk_usage", lambda _path: type("Usage", (), {"free": free})())
        return site_

    @pytest.mark.parametrize("spare, fits", [(len(BODY), True), (len(BODY) - 1, False)])
    def test_some_space_always_stays_free(self, site, monkeypatch, capsys, spare, fits):
        page = self._free(monkeypatch, site(), 5 * MIB + spare, 5)

        if fits:
            assert page.upload().status_code == 200
        else:
            assert refused(page.upload, 507).detail == "Server storage limit reached"
            page.assert_nothing_left()
            assert "5 MiB is kept free" in capsys.readouterr().out

    def test_space_promised_to_running_uploads_is_not_free(self, site, monkeypatch):
        page = self._free(monkeypatch, site(), 5 * MIB + len(BODY), 5)
        page.database.reservations["running"] = 1

        refused(page.upload, 507)

    def test_zero_switches_the_reserve_off(self, site, monkeypatch):
        page = self._free(monkeypatch, site(), 0, 0)

        assert page.upload().status_code == 200

    def test_a_disk_that_fills_up_meanwhile(self, site, monkeypatch):
        page = site()

        async def full(*_args):
            raise OSError(us.errno.ENOSPC, "No space left on device", "/srv/uploads/.staging/x")

        monkeypatch.setattr(us, "_store_body", full)

        assert refused(page.upload, 507).detail == "Server storage limit reached"
        page.assert_nothing_left()


class TestDailyLimitOfAGuest:
    @pytest.mark.parametrize("today, fits", [
        ([], True),
        ([("203.0.113.9", MIB - len(BODY))], True),
        ([("203.0.113.9", MIB - len(BODY) + 1)], False),
        ([("203.0.113.8", MIB)], True),
    ])
    def test_one_day_of_one_address(self, site, monkeypatch, today, fits):
        page = site()
        page.database.guests_today = today
        monkeypatch.setitem(us.settings_cache, "guest_daily_upload_mb", 1)

        if fits:
            assert page.upload().status_code == 200
        else:
            assert refused(page.upload, 507).detail == "Daily guest limit reached"
            page.assert_nothing_left()

    def test_an_ipv6_network_is_one_guest_and_running_uploads_count(self, site, monkeypatch):
        page = site()
        page.database.guests_today = [("2001:db8:1:2::5", 100), ("2001:db8:1:3::5", 10_000), (None, 10_000)]
        us.guest_uploads.update({"a": ("2001:db8:1:2::/64", 20), "b": ("198.51.100.1", 10_000)})

        total = asyncio.run(us._guest_bytes_today(page.database, "fh_", "2001:db8:1:2::/64"))

        assert total == 120

    def test_accounts_have_their_own_limits(self, site, monkeypatch):
        page = site(user_id=7)
        page.database.guests_today = [("203.0.113.9", 10 * MIB)]
        monkeypatch.setitem(us.settings_cache, "guest_daily_upload_mb", 1)

        assert page.upload().status_code == 200


class TestInterruptedUploads:
    @pytest.mark.parametrize("way", ["upload", "sharex"])
    def test_a_stopped_service_leaves_nothing_behind(self, site, way):
        page = site(user_id=7)
        waiting = asyncio.Event()

        async def half():
            if waiting.is_set():
                await asyncio.Event().wait()
            waiting.set()
            return {"type": "http.request", "body": BODY[:1000], "more_body": True}

        async def scenario():
            request = http_request("/", receive=half, method="POST")
            call = (
                us.stream_upload(request, "a.txt", len(BODY), UploadDatabase.TOKEN, None) if way == "upload"
                else us.sharex_upload(request, "a.txt", len(BODY), f"Bearer {UploadDatabase.API_KEY}", None)
            )
            task = asyncio.create_task(call)
            await waiting.wait()
            await asyncio.sleep(0.05)
            assert len(list(page.staging.iterdir())) == 1 and page.database.reservations
            task.cancel()
            with pytest.raises(asyncio.CancelledError):
                await task

        asyncio.run(scenario())

        page.assert_nothing_left()

    def test_a_start_discards_what_no_upload_owns(self, site, monkeypatch, capsys):
        page = site()
        monkeypatch.setattr(us, "_instance_lock", object())
        (page.staging / "file.txt").write_bytes(b"x")
        for name in ("dead-1", "live-1", "odd-1"):
            (page.staging / name).mkdir()
            (page.staging / name / "part.bin").write_bytes(b"part")
        (page.staging / "odd-1" / "nested").mkdir()
        us.active_staging.add("live-1")
        us.active_reservations.add("running")
        page.database.reservations = {"running": 5, "abandoned": 7}

        assert asyncio.run(us.discard_interrupted_uploads()) == 2

        assert sorted(path.name for path in page.staging.iterdir()) == ["live-1", "odd-1"]
        assert page.database.reservations == {"running": 5}
        assert "odd-1 could not be removed" in capsys.readouterr().out

    def test_nothing_is_discarded_without_the_lock(self, site, monkeypatch):
        page = site()
        monkeypatch.setattr(us, "_instance_lock", None)
        (page.staging / "somebody-elses").mkdir()

        assert asyncio.run(us.discard_interrupted_uploads()) == 0
        assert (page.staging / "somebody-elses").is_dir()

    def test_a_second_server_does_not_start(self, monkeypatch, tmp_path):
        monkeypatch.setattr(us, "DATA_DIR", tmp_path)
        monkeypatch.setattr(us, "INSTANCE_LOCK_FILE", tmp_path / "upload-server.lock")
        monkeypatch.setattr(us, "_instance_lock", None)
        assert us.claim_single_instance() is True
        first = us._instance_lock
        monkeypatch.setattr(us, "_instance_lock", None)

        with pytest.raises(RuntimeError, match="already running"):
            us.claim_single_instance()

        first.close()
        assert us.claim_single_instance() is True
        us.release_single_instance()


class TestUploadWithAnApiKey:
    def test_the_whole_way_of_one_file(self, site):
        api = site(user_id=7)

        answer = json.loads(api.sharex().body)

        assert answer["success"] is True
        assert (api.uploads / answer["id"] / "report.txt").read_bytes() == BODY
        row = next(p for q, p in api.database.queries if q.startswith("INSERT INTO `fh_files`"))
        assert row[0] == answer["id"] and row[7] == 7
        assert row[4] == us.hash_delete_token(answer["delete_token"])
        assert api.database.reservations == {} and list(api.staging.iterdir()) == []

    def test_a_header_with_nonsense_refuses_the_file_before_it_is_sent(self):
        for name, value in (("x-expiry-days", "soon"), ("x-expiry-days", "36501"), ("x-expiry-days", "-1"), ("x-max-downloads", "9" * 30),
                            ("x-max-downloads", "²"), ("x-one-time", "maybe"), ("x-on-limit-action", "burn")):
            with pytest.raises(us.HTTPException) as refused:
                us.sharing_options(us.Request({"type": "http", "headers": [(name.encode(), value.encode("utf-8"))]}).headers)
            assert (refused.value.status_code, name) == (400, refused.value.detail.split(" ")[0].lower())

    def test_an_unknown_key(self, site):
        api = site(user_id=7)

        refused(lambda: api.sharex(key="somebody-else"), 401)

        api.assert_nothing_left()

    def test_a_banned_address(self, site):
        api = site(user_id=7)
        api.database.banned = True

        refused(api.sharex, 403)

        api.assert_nothing_left()

    def test_sizes_that_do_not_fit(self, site):
        api = site(user_id=7)

        refused(lambda: api.sharex(length=MIB + 1), 413)
        refused(lambda: api.sharex(body=[b"x" * 400_000] * 4, length=1000), 413)
        refused(lambda: api.sharex(length=len(BODY) + 1), 400)

        api.assert_nothing_left()

    def test_a_connection_lost_half_way(self, site):
        api = site(user_id=7)

        refused(lambda: api.sharex(body=(BODY[:3000],), length=len(BODY), gone=True), 500)

        api.assert_nothing_left()

    def test_a_full_account(self, site):
        api = site(user_id=7, storage_limit=len(BODY) - 1)

        refused(api.sharex, 507)

        api.assert_nothing_left()

    def test_the_database_refuses_the_row(self, site):
        api = site(user_id=7)
        api.database.fail_on = "INSERT INTO `fh_files`"

        refused(api.sharex, 503)

        api.assert_nothing_left()
