import asyncio
import hashlib
import http.client
import io
import json
import secrets
import os
import signal
import socket
import subprocess
import sys
import time
import zipfile
from pathlib import Path

import pytest
import upload_server as us
from fakes import http_request, nothing

pytestmark = pytest.mark.usefixtures("server_database")
DAY = 86400


def _member_token(collection, secret, file_ids):
    payload = json.dumps({"e": int(time.time()) + 60, "i": file_ids}).encode()
    encoded = us.base64.urlsafe_b64encode(payload).decode().rstrip("=")
    mac = us.hmac.new(secret.encode(), f"{collection}|{encoded}".encode(), us.hashlib.sha256).hexdigest()
    return f"{encoded}.{mac}"


class TestStorage:
    def test_an_upload_and_its_download(self, real_site):
        body = b"FH-" * 100_000

        async def scenario():
            sent = await real_site.upload(body, "report.txt")
            assert sent.status == 200, sent.body
            file_id = sent.body.decode().split(":")[0]
            return file_id, await real_site.download(file_id)

        file_id, fetched = real_site.run(scenario)

        assert fetched.status == 200 and fetched.body == body
        assert real_site.sql("SELECT original_name, size, downloads, uploaded_ip FROM fh_files WHERE id=%s", file_id) == (
            ("report.txt", len(body), 1, real_site.ADDRESS),
        )
        assert real_site.value("SELECT COUNT(*) FROM fh_upload_storage_reservations") == 0
        assert real_site.value("SELECT COUNT(*) FROM fh_active_downloads") == 0

    def test_the_daily_limit_of_a_guest_covers_the_whole_network(self, real_site):
        real_site.setting("guest_daily_upload_mb", 1)
        now = int(time.time())
        half = b"x" * 300_000
        for address, columns in (
            ("2001:db8:1:2::1", {}),
            ("2001:db8:1:2:ffff::2", {}),
            ("2001:db8:1:2::3", {"created_at": now - DAY - 60}),
            ("2001:db8:1:2::3", {"transfer_type": "download"}),
            ("2001:db8:1:2::4", {"user_id": real_site.account()}),
            ("2001:db8:9:9::1", {}),
        ):
            real_site.insert("traffic_logs", **{
                "ip_address": address, "transfer_size": len(half), "transfer_type": "upload", "created_at": now, **columns,
            })

        async def scenario():
            address = "2001:db8:1:2::7"
            first = await real_site.upload(half, token=real_site.upload_token(address=address), address=address)
            real_site.sql("DELETE FROM fh_files")
            second = await real_site.upload(half, token=real_site.upload_token(address=address), address=address)
            return first.status, second.status, second.json()["detail"]

        try:
            assert real_site.run(scenario) == (200, 507, "Daily guest limit reached")
        finally:
            real_site.setting("guest_daily_upload_mb", 0)

    def test_the_report_names_folders_and_rows_that_lost_each_other(self, real_site):
        kept, missing = real_site.file(), real_site.file()
        old = time.time() - 2 * DAY
        for name in ("orphan1", "queued1", "trash1", "fresh1"):
            (real_site.uploads / name).mkdir()
            (real_site.uploads / name / "file.bin").write_bytes(b"12345")
            if name != "fresh1":
                us.os.utime(real_site.uploads / name, (old, old))
        us.shutil.rmtree(real_site.uploads / missing)
        real_site.insert("file_deletion_queue", file_id="queued1", created_at=1)
        real_site.insert("file_quarantine", file_id="trash1", manifest_json="{}", reason="x", actor_type="x",
                         quarantine_until=1, created_at=1, updated_at=1)

        real_site.run(us.reconcile_upload_storage)

        report = json.loads((real_site.data / "storage-report.json").read_text(encoding="utf-8"))
        assert (report["orphans"], report["orphan_count"], report["orphan_bytes"]) == (["orphan1"], 1, 5)
        assert (report["missing"], report["missing_count"]) == ([missing], 1)
        assert (real_site.uploads / "orphan1").is_dir() and (real_site.uploads / kept).is_dir()


    def test_a_housekeeping_that_did_not_start_leaves_its_reason(self, real_site, monkeypatch):
        monkeypatch.setattr(us, "_find_php_binary", lambda: None)
        real_site.setting("cron_last_error", "")
        before = int(time.time())

        real_site.run(us._run_cleanup_once)

        assert "no PHP program" in real_site.value(
            "SELECT setting_value FROM fh_settings WHERE setting_key='cron_last_error'"
        )
        assert int(real_site.value(
            "SELECT setting_value FROM fh_settings WHERE setting_key='cron_last_attempt'"
        )) >= before


class TestAMissingDisk:
    def test_nothing_is_stored_until_the_disk_is_back(self, real_site):
        files = [real_site.file() for _ in range(3)]
        marker = real_site.uploads / us.STORAGE_MARKER_NAME
        away = real_site.uploads.with_name("disk")

        async def scenario():
            before = (await real_site.upload()).status
            real_site.uploads.rename(away)
            us.readiness_cache["pool"] = None
            answers = [(await real_site.upload()).status, (await real_site.download(files[0])).status]
            ready = await real_site.call("GET", "/ready")
            us.shutil.rmtree(real_site.uploads, ignore_errors=True)
            away.rename(real_site.uploads)
            return before, answers, ready, (await real_site.upload()).status

        before, answers, ready, after = real_site.run(scenario)

        assert (before, answers, after) == (200, [503, 503], 200)
        assert ready.json()["storage"]["error"] == "NOT_MOUNTED"
        assert marker.is_file()

    def test_the_marker_is_made_once_the_newest_files_are_seen(self, real_site):
        marker = real_site.uploads / us.STORAGE_MARKER_NAME
        for _ in range(6):
            us.shutil.rmtree(real_site.uploads / real_site.file(uploaded_at=100))
        assert real_site.run(lambda: real_site.call("GET", "/ready")).status == 503

        real_site.file()
        assert real_site.run(lambda: real_site.call("GET", "/ready")).status == 200
        assert marker.is_file()


class TestLastUse:
    def test_a_download_and_a_zip_count_as_use(self, real_site):
        alone, first, second, untouched = (real_site.file() for _ in range(4))
        collection = real_site.collection(first, second)
        before = int(time.time())

        async def scenario():
            answers = [await real_site.download(alone), await real_site.zip(collection)]
            assert (await real_site.call("GET", "/download?token=wrong")).status == 403
            return [answer.status for answer in answers]

        assert real_site.run(scenario) == [200, 200]
        used = dict(real_site.sql("SELECT id, last_download_at FROM fh_files"))
        assert all(used[file_id] >= before for file_id in (alone, first, second))
        assert used[untouched] is None
        assert real_site.value("SELECT SUM(downloads) FROM fh_files") == 1, "a ZIP does not raise the counters here"

    def test_a_broken_transfer_is_no_use(self, real_site):
        file_id = real_site.file(b"x" * 3_000_000)

        async def scenario():
            return len((await real_site.download(file_id, stop_after=100_000)).body)

        assert 0 < real_site.run(scenario) < 3_000_000
        assert real_site.value("SELECT last_download_at FROM fh_files") is None


def _hold(patch):
    release = asyncio.Event()
    read = us.throttled_file_reader

    async def held(*arguments):
        async for part in read(*arguments):
            yield part
            await release.wait()

    patch.setattr(us, "throttled_file_reader", held)
    return release


@pytest.fixture(params=["as the server is set up", "snapshots checked, as on MariaDB 11.8"])
def crowd(request, real_site, monkeypatch):
    if request.param.startswith("snapshots"):
        if not real_site.sql("SHOW VARIABLES LIKE 'innodb_snapshot_isolation'"):
            pytest.skip("this server has no snapshot isolation switch")
        create = us.aiomysql.create_pool

        async def strict(**options):
            pool = await create(**{**options, "minsize": 12, "maxsize": 12})
            connections = [await pool.acquire() for _ in range(12)]
            for connection in connections:
                async with connection.cursor() as cursor:
                    await cursor.execute("SET SESSION innodb_snapshot_isolation = ON")
                pool.release(connection)
            return pool

        monkeypatch.setattr(us.aiomysql, "create_pool", strict)
    return real_site


class TestAtTheSameTime:
    @staticmethod
    def _together(site, *calls):
        async def scenario():
            return [answer.status for answer in await asyncio.gather(*(call() for call in calls))]

        return sorted(site.run(scenario))

    def test_different_files(self, crowd):
        for _ in range(10):
            files = [crowd.file() for _ in range(4)]
            assert self._together(crowd, *(lambda file_id=file_id: crowd.download(file_id) for file_id in files)) == [200] * 4
        assert crowd.value("SELECT SUM(downloads) FROM fh_files") == 40

    @pytest.mark.parametrize("columns", [{"max_downloads": 1}, {"one_time": 1}])
    def test_the_last_allowed_download_goes_to_one_visitor(self, crowd, columns):
        for _ in range(5):
            file_id = crowd.file(**columns)
            assert self._together(crowd, *[lambda file_id=file_id: crowd.download(file_id)] * 3) == [200, 410, 410]
        assert crowd.sql("SELECT DISTINCT downloads FROM fh_files") == ((1,),)

    def test_downloads_running_at_once(self, crowd):
        crowd.sql("UPDATE fh_groups SET concurrent_downloads=1 WHERE slug='guest'")
        files = [crowd.file() for _ in range(4)]

        async def visitor(file_id):
            while (answer := await crowd.download(file_id)).status == 503:
                assert "busy" in answer.json()["detail"], "a slow database asks to come back"
            return answer

        async def scenario():
            with crowd.monkeypatch.context() as patch:
                release = _hold(patch)
                running = {asyncio.ensure_future(visitor(file_id)) for file_id in files}
                answers = []
                while len(running) > 1:
                    done, running = await asyncio.wait(running, timeout=120, return_when=asyncio.FIRST_COMPLETED)
                    assert done, "only one of them may still be running"
                    answers += [task.result().status for task in done]
                release.set()
                return answers, [answer.status for answer in await asyncio.gather(*running)]

        assert crowd.run(scenario) == ([429] * 3, [200])

    def test_the_transfer_allowance_is_charged_for_each(self, crowd):
        crowd.sql("UPDATE fh_groups SET transfer_quota_bytes=1000000, transfer_quota_period='day' WHERE slug='guest'")
        for _ in range(5):
            files = [crowd.file(b"x" * 100) for _ in range(4)]
            assert self._together(crowd, *(lambda file_id=file_id: crowd.download(file_id) for file_id in files)) == [200] * 4
        assert crowd.sql("SELECT used_bytes, reserved_bytes FROM fh_transfer_quota_usage") == ((2000, 0),)
        assert crowd.sql("SELECT DISTINCT state FROM fh_download_reservations") == (("completed",),)

    def test_zips_with_a_common_one_time_file(self, crowd):
        for _ in range(5):
            single = crowd.file(name="single.txt", one_time=1)
            zips = [crowd.collection(crowd.file(name="plain.txt"), single) for _ in range(3)]

            async def scenario(zips=zips):
                return await asyncio.gather(*(crowd.zip(collection) for collection in zips))

            answers = crowd.run(scenario)
            assert [answer.status for answer in answers] == [200] * 3
            assert sum(b"single.txt" in answer.body for answer in answers) == 1

    def test_uploads_near_the_end_of_an_account(self, crowd):
        owner = crowd.account("owner", storage_limit=250_000)
        tokens = [crowd.upload_token(owner) for _ in range(4)]
        calls = [lambda token=token: crowd.upload(b"x" * 100_000, token=token) for token in tokens]
        assert self._together(crowd, *calls) == [200, 200, 507, 507]


REFUSALS = json.loads((Path(__file__).parents[1] / "fixtures/upload-refusals.json").read_text(encoding="utf-8"))["cases"]


class TestRefusedUploads:
    @pytest.mark.parametrize("case", REFUSALS, ids=lambda case: case["case"])
    def test_the_answer_is_the_one_the_page_foretold(self, real_site, case):
        user = real_site.account("sender", **case["user"]) if "user" in case else None
        owners = {"guest": None, "user": user}
        for key, value in case.get("settings", {}).items():
            real_site.setting(key, value)
        for column, value in case.get("group", {}).items():
            real_site.sql(f"UPDATE fh_groups SET {column}=%s WHERE {'is_default=1' if user else 'slug=%s'}",
                          value, *([] if user else ["guest"]))
        (real_site.uploads / us.STORAGE_MARKER_NAME).touch()
        for owner, size in case.get("files", {}).items():
            real_site.insert("files", id=f"stored{owner}", original_name="x", size=size, delete_token="!",
                             uploaded_at=1, uploaded_ip="192.0.2.1", user_id=owners[owner])
        for owner, size in case.get("held", {}).items():
            real_site.insert("upload_storage_reservations", id="a" * 32, user_id=owners[owner], size=size,
                             expires_at=int(time.time()) + 60, created_at=1)
        for address, size in case.get("sent", {}).items():
            real_site.insert("traffic_logs", ip_address=address, transfer_size=size, transfer_type="upload",
                             created_at=int(time.time()))

        async def scenario():
            token = real_site.upload_token(user)
            real_site.sql("UPDATE fh_upload_tokens SET files_count=%s", case.get("session_files", 0))
            return await real_site.upload(b"x" * case["size"], token=token)

        answer = real_site.run(scenario)
        if case["expected"] is None:
            assert answer.status == 200
        else:
            assert [answer.status, answer.json()["detail"]] == case["expected"]
            assert answer.unread == 0, "Apache passes the answer on only after the whole body"

    def test_a_banned_address_hears_that_it_is_banned(self, real_site):
        real_site.insert("blacklists", type="ip", value=real_site.ADDRESS, reason="spam", created_at=1)
        answer = real_site.run(lambda: real_site.upload(token="unknown"))
        assert (answer.status, answer.json()["detail"]) == (403, "IP banned")


class TestZips:
    @staticmethod
    def _names(answer):
        with zipfile.ZipFile(io.BytesIO(answer.body)) as archive:
            return archive.namelist()

    def test_closed_files_are_left_out(self, real_site):
        collection = real_site.collection(
            real_site.file(name="plain.txt"), real_site.file(name="late.txt", expires_at=5),
            real_site.file(name="used.txt", one_time=1, consumed_at=5),
            real_site.file(name="capped.txt", max_downloads=2, downloads=2),
            real_site.file(name="locked.txt", password_hash="x"),
        )
        dead = real_site.collection(real_site.file(name="late.txt", expires_at=5))
        secret = "s" * 60
        real_site.sql("UPDATE fh_collections SET delete_token=%s", secret)

        async def scenario():
            allowed = _member_token(collection, secret, [])
            token = real_site.download_token(collection)
            answer = await real_site.call("GET", f"/collection?id={collection}&dt={token}&m={allowed}")
            return answer, (await real_site.zip(dead)).status, (await real_site.zip(collection)).status

        answer, nothing_left, unanswered = real_site.run(scenario)
        assert self._names(answer) == ["plain.txt"]
        assert (nothing_left, unanswered) == (404, 403), "a protected file nobody answered for stops the ZIP"

    @pytest.mark.parametrize("policy, authorized, status", [
        ("remember_access", False, 200), ("require_collection_password", False, 403), ("prompt_skip", True, 200),
    ])
    def test_protected_files_follow_the_setting(self, real_site, monkeypatch, policy, authorized, status):
        locked = real_site.file(name="locked.txt", password_hash="x")
        collection = real_site.collection(locked)
        real_site.sql("UPDATE fh_collections SET delete_token='secret'")
        real_site.sql("UPDATE fh_collection_files SET password_checked=SHA2('x', 256)")
        real_site.setting("collection_protected_file_policy", policy)
        tag = f"&m={_member_token(collection, 'secret', [locked])}" if authorized else ""

        async def scenario():
            token = real_site.download_token(collection)
            return await real_site.call("GET", f"/collection?id={collection}&dt={token}{tag}")

        answer = real_site.run(scenario)
        assert answer.status == status
        assert status != 200 or self._names(answer) == ["locked.txt"]

    def test_a_cap_of_a_file_counts_in_a_zip(self, real_site):
        capped = real_site.file(name="capped.txt", max_downloads=2, on_limit_action="delete")
        plain = real_site.file(name="plain.txt")
        collection = real_site.collection(capped, plain)

        async def scenario():
            return [self._names(await real_site.zip(collection)) for _ in range(3)]

        assert real_site.run(scenario) == [["capped.txt", "plain.txt"], ["capped.txt", "plain.txt"], ["plain.txt"]]
        assert real_site.sql("SELECT id, downloads FROM fh_files") == ((plain, 0),), "deleted after its last download"


class TestABrokenDownload:
    BODY = bytes(range(256)) * 8192

    def _resume(self, site, file_id, token, start, stop_after=None, **headers):
        return site.download(
            file_id, token=token, headers={"range": f"bytes={start}-", **headers}, stop_after=stop_after,
        )

    @staticmethod
    def _counted(site):
        return site.value("SELECT SUM(downloads) FROM fh_files")

    @staticmethod
    async def _held(site, download):
        with site.monkeypatch.context() as patch:
            release = _hold(patch)
            running = asyncio.ensure_future(download)
            for _ in range(1000):
                if site.value("SELECT COUNT(*) FROM fh_download_reservations WHERE state='started'"):
                    break
                await asyncio.sleep(0.01)
        return running, release

    def test_it_goes_on_with_the_same_link_and_counts_once(self, real_site):
        file_id = real_site.file(self.BODY)

        async def scenario():
            token = real_site.download_token(file_id)
            first = await real_site.download(file_id, token=token, stop_after=700_000)
            assert self._counted(real_site) == 0
            rest = await self._resume(real_site, file_id, token, len(first.body) - 1000, **{"if-range": first.headers["etag"]})
            again = await real_site.download(file_id, token=token)
            other = await real_site.download(file_id, token=token, address="198.51.100.77")
            return first, rest, again, other

        first, rest, again, other = real_site.run(scenario)
        assert first.headers["accept-ranges"] == "bytes"
        assert first.headers["etag"] == f'"{hashlib.sha256(self.BODY).hexdigest()}"' == rest.headers["etag"]
        assert rest.status == 206 and first.body[:-1000] + rest.body == self.BODY
        assert (again.status, again.body == self.BODY, other.status) == (200, True, 403)
        assert self._counted(real_site) == 1
        sent = len(first.body) + len(rest.body) + len(again.body)
        assert real_site.value("SELECT SUM(transfer_size) FROM fh_traffic_logs") == sent

    def test_a_changed_file_is_sent_from_the_beginning(self, real_site):
        file_id = real_site.file(self.BODY)

        async def scenario():
            token = real_site.download_token(file_id)
            return await self._resume(real_site, file_id, token, 5, **{"if-range": '"another"'})

        answer = real_site.run(scenario)
        assert (answer.status, answer.body == self.BODY) == (200, True)

    def test_several_parts_at_once_make_one_download(self, real_site):
        file_id = real_site.file(self.BODY, max_downloads=None)
        quarter = len(self.BODY) // 4

        async def scenario():
            token = real_site.download_token(file_id)
            ranges = [f"bytes={start}-{start + quarter - 1}" for start in range(0, len(self.BODY), quarter)]
            return await asyncio.gather(*(
                real_site.download(file_id, token=token, headers={"range": value}) for value in ranges
            ))

        parts = real_site.run(scenario)
        assert b"".join(part.body for part in parts) == self.BODY
        assert self._counted(real_site) == 1

    def test_two_whole_downloads_with_one_link_count_once(self, real_site):
        owner = real_site.account()
        file_id = real_site.file(self.BODY, user_id=owner)

        async def scenario():
            token = real_site.download_token(file_id)
            answers = await asyncio.gather(*(real_site.download(file_id, token=token) for _ in range(2)))
            return [answer.status for answer in answers]

        assert real_site.run(scenario) == [200, 200]
        assert self._counted(real_site) == 1
        assert real_site.value("SELECT SUM(count) FROM fh_notifications") == 1

    def test_a_connection_cut_where_the_next_part_begins(self, real_site):
        file_id = real_site.file(self.BODY)

        async def scenario():
            token = real_site.download_token(file_id)
            end = await self._resume(real_site, file_id, token, 1_000_000)
            before = self._counted(real_site)
            beginning = await real_site.download(file_id, token=token, stop_after=1_000_000)
            return end.status, before, len(beginning.body) < len(self.BODY)

        assert real_site.run(scenario) == (206, 0, True)
        assert self._counted(real_site) == 1

    @pytest.mark.parametrize("columns", [{"one_time": 1}, {"max_downloads": 1}])
    def test_a_limited_link_can_only_be_finished(self, real_site, columns):
        file_id = real_site.file(self.BODY, **columns)

        async def scenario():
            token = real_site.download_token(file_id)
            first = await real_site.download(file_id, token=token, stop_after=len(self.BODY) - 100)
            stranger = await real_site.download(file_id)
            from_zero = [
                (await real_site.download(file_id, token=token, headers=headers)).status
                for headers in ({}, {"range": "bytes=0-"}, {"range": "bytes=9-", "if-range": '"another"'})
            ]
            rest = await self._resume(real_site, file_id, token, len(first.body) - 50)
            late = await real_site.download(file_id)
            return first, stranger, from_zero, rest, late

        first, stranger, from_zero, rest, late = real_site.run(scenario)
        assert "accept-ranges" not in first.headers
        assert (stranger.status, from_zero, rest.status, late.status) == (410, [403] * 3, 206, 410)
        assert first.body[:-50] + rest.body == self.BODY
        assert self._counted(real_site) == 1

    def test_a_limited_link_is_not_sent_over_and_over(self, real_site):
        file_id = real_site.file(self.BODY, one_time=1)

        async def scenario():
            token = real_site.download_token(file_id)
            await real_site.download(file_id, token=token, stop_after=len(self.BODY) - 1)
            return [(await self._resume(real_site, file_id, token, 1)).status for _ in range(3)]

        assert real_site.run(scenario) == [206, 403, 403]

    @pytest.mark.parametrize("columns, minutes, hours, works", [
        ({"one_time": 1}, 59, 0, True), ({"one_time": 1}, 61, 0, False),
        ({}, 0, 23, True), ({}, 0, 25, False),
    ])
    def test_the_time_for_going_on(self, real_site, columns, minutes, hours, works):
        file_id = real_site.file(self.BODY, **columns)

        async def scenario():
            token = real_site.download_token(file_id)
            first = await real_site.download(file_id, token=token, stop_after=700_000)
            real_site.sql("UPDATE fh_download_tokens SET created_at=created_at-%s", hours * 3600)
            real_site.sql("UPDATE fh_download_reservations SET finished_at=finished_at-%s", minutes * 60)
            return (await self._resume(real_site, file_id, token, len(first.body))).status

        assert real_site.run(scenario) == (206 if works else 403)

    @pytest.mark.parametrize("setting, columns", [("download_resume_hours", {}), ("download_finish_minutes", {"one_time": 1})])
    def test_zero_switches_it_off(self, real_site, setting, columns):
        file_id = real_site.file(self.BODY, **columns)
        real_site.setting(setting, 0)

        async def scenario():
            token = real_site.download_token(file_id)
            first = await real_site.download(file_id, token=token, stop_after=700_000)
            return first, (await self._resume(real_site, file_id, token, len(first.body))).status

        first, status = real_site.run(scenario)
        assert (status, "accept-ranges" in first.headers) == (403, False)

    def test_a_file_deleted_during_its_download(self, real_site):
        real_site.sql("UPDATE fh_groups SET transfer_quota_bytes=1000000000, transfer_quota_period='day'")
        file_id = real_site.file(self.BODY)

        async def scenario():
            download, release = await self._held(real_site, real_site.download(file_id))
            real_site.sql("DELETE FROM fh_files")
            release.set()
            return len((await download).body)

        assert real_site.run(scenario) == len(self.BODY)
        assert real_site.sql("SELECT used_bytes, reserved_bytes FROM fh_transfer_quota_usage") == ((len(self.BODY), 0),)
        assert real_site.sql("SELECT state FROM fh_download_reservations") == (("completed",),)

    def test_a_limited_link_goes_on_only_where_it_broke(self, real_site, monkeypatch):
        monkeypatch.setattr(us, "TOKEN_FINISH_OVERLAP", 1000)
        file_id = real_site.file(self.BODY, one_time=1)

        async def scenario():
            token = real_site.download_token(file_id)
            sent = len((await real_site.download(file_id, token=token, stop_after=700_000)).body)
            return [(await self._resume(real_site, file_id, token, start)).status for start in (sent - 1001, sent - 1000)]

        assert real_site.run(scenario) == [403, 206]

    def test_a_zip_can_be_fetched_again_a_few_times(self, real_site):
        plain = real_site.collection(real_site.file())
        capped = real_site.collection(real_site.file(max_downloads=1))
        limited = real_site.collection(real_site.file(), max_downloads=9)

        async def scenario():
            answers = {}
            for collection in (plain, capped, limited):
                token = real_site.download_token(collection)
                answers[collection] = [
                    (await real_site.call("GET", f"/collection?id={collection}&dt={token}")).status for _ in range(6)
                ]
            return [answers[collection] for collection in (plain, capped, limited)]

        assert real_site.run(scenario) == [[200] * 5 + [403], [200] * 2 + [403] * 4, [200] + [403] * 5]
        assert real_site.sql("SELECT DISTINCT downloads FROM fh_collections") == ((1,),)

    @pytest.mark.parametrize("minutes, answer", [(60, (206, True)), (0, (403, False))])
    def test_going_on_ends_a_connection_that_hangs(self, real_site, monkeypatch, minutes, answer):
        monkeypatch.setattr(us, "KILL_CHECK_SECONDS", 0)
        real_site.setting("download_finish_minutes", minutes)
        real_site.sql("UPDATE fh_groups SET concurrent_connections_per_file=1 WHERE slug='guest'")
        file_id = real_site.file(self.BODY, one_time=1)

        async def scenario():
            token = real_site.download_token(file_id)
            hanging, release = await self._held(real_site, real_site.download(file_id, token=token))
            rest = await self._resume(real_site, file_id, token, 1000)
            release.set()
            return rest.status, len((await hanging).body) < len(self.BODY)

        assert real_site.run(scenario) == answer
        assert self._counted(real_site) == 1

    def test_a_file_is_not_deleted_before_its_end_has_left(self, real_site):
        file_id = real_site.file(self.BODY, max_downloads=1, on_limit_action="delete")

        async def scenario():
            token = real_site.download_token(file_id)
            await real_site.download(file_id, token=token, stop_after=1_500_000)
            await self._resume(real_site, file_id, token, 1_000_000, stop_after=900_000)
            stored = self._counted(real_site)
            end = await self._resume(real_site, file_id, token, len(self.BODY) - 10)
            return stored, end.status

        assert real_site.run(scenario) == (0, 206)
        assert real_site.sql("SELECT id FROM fh_files") == ()

    @pytest.mark.parametrize("stops, next_visitor", [([0.5], 200), ([0.85], 200), ([0.95], 410), ([0.5, 0.5], 410)])
    def test_broken_downloads_take_up_the_cap(self, real_site, stops, next_visitor):
        file_id = real_site.file(self.BODY, max_downloads=1)
        collection = real_site.collection(real_site.file(self.BODY * 10), max_downloads=1)

        async def scenario():
            for part in stops:
                size = int(len(self.BODY) * part)
                piece = {"range": f"bytes=0-{size - 1}"}
                assert (await real_site.download(file_id, headers=piece)).status == 206
                await real_site.zip(collection, stop_after=size * 10)
            return (await real_site.download(file_id)).status, (await real_site.zip(collection)).status

        assert real_site.run(scenario) == (next_visitor, next_visitor)

    def test_what_left_in_a_broken_zip_counts_for_its_files(self, real_site):
        first = real_site.file(b"a" * 100_000, name="first.bin", max_downloads=1)
        second = real_site.file(b"b" * 3_000_000, name="second.bin", max_downloads=1)
        collection = real_site.collection(first, second)

        async def scenario():
            token = real_site.download_token(collection)
            await real_site.call("GET", f"/collection?id={collection}&dt={token}", stop_after=1_200_000)
            counts = dict(real_site.sql("SELECT id, downloads FROM fh_files"))
            stranger = await real_site.zip(collection)
            again = await real_site.call("GET", f"/collection?id={collection}&dt={token}")
            return counts, TestZips._names(stranger), again

        counts, stranger, again = real_site.run(scenario)
        assert counts == {first: 1, second: 0}
        assert stranger == ["second.bin"]
        assert again.status == 200 and TestZips._names(again) == ["first.bin"], "one token is one download"

    def test_a_part_alone_is_not_a_download(self, real_site):
        owner = real_site.account()
        file_id = real_site.file(self.BODY, user_id=owner)

        async def scenario():
            await real_site.download(file_id, headers={"range": "bytes=0-99"})
            before = self._counted(real_site), real_site.value("SELECT COUNT(*) FROM fh_notifications")
            await real_site.download(file_id)
            return before, (self._counted(real_site), real_site.value("SELECT COUNT(*) FROM fh_notifications"))

        assert real_site.run(scenario) == ((0, 0), (1, 1))

    @pytest.mark.parametrize("value", ["bytes=" + "9" * 5000 + "-", "bytes=-" + "9" * 5000, "bytes=5-4", f"bytes={256 * 8192}-"])
    def test_an_impossible_range(self, real_site, value):
        file_id = real_site.file(self.BODY)
        answer = real_site.run(lambda: real_site.download(file_id, headers={"range": value}))
        assert (answer.status, answer.headers["content-range"]) == (416, f"bytes */{len(self.BODY)}")


class TestMaintenance:
    CLOSED = {"detail": "The site is closed for maintenance. Try again later.", "code": "maintenance"}

    def _key(self, site, user_id):
        key = secrets.token_hex(20)
        site.insert("api_keys", user_id=user_id, label="x", key_hash=hashlib.sha256(key.encode()).hexdigest(),
                    key_prefix="x", created_at=1)
        return {"authorization": f"Bearer {key}", "x-filename": "a.txt"}

    def test_new_transfers_wait_and_the_administrator_works(self, real_site):
        users = {role: real_site.account(role, role=role) for role in ("user", "admin")}
        file_id, collection = real_site.file(), real_site.collection(real_site.file())
        real_site.setting("maintenance_mode", 1)

        async def scenario():
            answers = {}
            for role, user_id in {"guest": None, **users}.items():
                answers[role] = [
                    await real_site.upload(token=real_site.upload_token(user_id)),
                    await real_site.download(file_id, user_id),
                    await real_site.zip(collection, user_id),
                ]
                if user_id:
                    answers[role].append(await real_site.call("POST", "/sharex", self._key(real_site, user_id), b"content"))
            page = await real_site.download(file_id, headers={"sec-fetch-mode": "navigate"})
            return answers, page

        answers, page = real_site.run(scenario)
        assert [answer.status for answer in answers["admin"]] == [200] * 4
        for answer in answers["guest"] + answers["user"]:
            assert (answer.status, answer.headers.get("retry-after"), answer.json()) == (503, "600", self.CLOSED)
        assert real_site.value("SELECT COUNT(*) FROM fh_files") == 4, "two were there and the administrator sent two"
        assert (page.status, page.headers["location"]) == (303, f"../f/{file_id}?refused=busy")

    def test_a_transfer_that_runs_goes_on_and_the_text_is_the_operators(self, real_site):
        body = b"x" * 3_000_000
        file_id = real_site.file(body)

        async def scenario():
            with real_site.monkeypatch.context() as patch:
                release = _hold(patch)
                running = asyncio.ensure_future(real_site.download(file_id))
                for _ in range(1000):
                    if real_site.value("SELECT COUNT(*) FROM fh_download_reservations WHERE state='started'"):
                        break
                    await asyncio.sleep(0.01)
            real_site.setting("maintenance_mode", 1)
            real_site.setting("maintenance_message", " Back at noon ")
            us.settings_cache["checked_at"] = 0
            refused = await real_site.upload()
            release.set()
            return refused.json()["detail"], len((await running).body)

        assert real_site.run(scenario) == ("Back at noon", len(body))


class TestKeysOfPrograms:
    def test_only_a_key_that_may_upload_does(self, real_site):
        user_id = real_site.account()
        keys = {}
        for name, scopes, until in (("old", None, None), ("sharex", "upload", None), ("reader", "read,delete", None), ("over", "upload", 1)):
            keys[name] = secrets.token_hex(20)
            real_site.insert("api_keys", user_id=user_id, label=name, key_hash=hashlib.sha256(keys[name].encode()).hexdigest(),
                             key_prefix="x", created_at=1, scopes=scopes, expires_at=until)

        async def scenario():
            return {name: (await real_site.call("POST", "/sharex", {"authorization": f"Bearer {key}", "x-filename": f"{name}.txt"}, b"content")).status
                    for name, key in keys.items()}

        assert real_site.run(scenario) == {"old": 200, "sharex": 200, "reader": 403, "over": 401}
        assert sorted(row[0] for row in real_site.sql("SELECT original_name FROM fh_files")) == ["old.txt", "sharex.txt"]


    def test_options_travel_with_the_file(self, real_site):
        user_id = real_site.account()
        key = secrets.token_hex(20)
        real_site.insert("api_keys", user_id=user_id, label="x", key_hash=hashlib.sha256(key.encode()).hexdigest(), key_prefix="x", created_at=1)

        async def scenario():
            for name, headers in {
                "plain": {}, "week": {"x-expiry-days": "7", "x-one-time": "true"},
                "five": {"x-max-downloads": "5", "x-on-limit-action": "delete", "x-one-time": "false", "x-expiry-days": "0"},
            }.items():
                answer = await real_site.call("POST", "/sharex", {"authorization": f"Bearer {key}", "x-filename": name, **headers}, b"content")
                assert answer.status == 200, answer.body
            return (await real_site.call("POST", "/sharex", {"authorization": f"Bearer {key}", "x-filename": "bad", "x-one-time": "?"}, b"content")).status

        assert real_site.run(scenario) == 400
        rows = {row[0]: row[1:] for row in real_site.sql(
            "SELECT original_name, expires_at - uploaded_at, max_downloads, one_time, on_limit_action FROM fh_files"
        )}
        assert rows == {"plain": (None, None, 0, "keep"), "week": (7 * 86400, None, 1, "keep"), "five": (None, 5, 0, "delete")}


class TestOptionsChosenBeforeTheUpload:
    HASH = "$2y$10$abcdefghijklmnopqrstuv"

    def key(self, site, age=0):
        key = secrets.token_hex(32)
        site.insert("upload_passwords", id=hashlib.sha256(key.encode()).hexdigest(), password_hash=self.HASH, created_at=int(time.time()) - age)
        return key

    def stored(self, site):
        return {row[0]: row[1:] for row in site.sql(
            "SELECT original_name, password_hash, expires_at - uploaded_at, max_downloads, one_time FROM fh_files"
        )}

    def test_a_file_has_them_from_the_first_second(self, real_site):
        key = self.key(real_site)
        token = real_site.upload_token()

        async def scenario():
            for name, headers in {
                "plain": {}, "locked": {"x-upload-password": key}, "both": {"x-upload-password": key, "x-expiry-days": "7", "x-max-downloads": "3"},
                "once": {"x-one-time": "1"},
            }.items():
                answer = await real_site.call("POST", "/upload", {"x-upload-token": token, "x-filename": name, **headers}, b"content")
                assert answer.status == 200, answer.body

        real_site.run(scenario)
        assert self.stored(real_site) == {
            "plain": (None, None, None, 0), "locked": (self.HASH, None, None, 0),
            "both": (self.HASH, 7 * 86400, 3, 0), "once": (None, None, None, 1),
        }

    def test_without_the_password_the_file_does_not_go_in_open(self, real_site):
        token = real_site.upload_token()
        old = self.key(real_site, us.UPLOAD_PASSWORD_SECONDS + 5)

        async def scenario():
            return [
                await real_site.call("POST", "/upload", {"x-upload-token": token, "x-filename": "a.txt", "x-upload-password": key}, b"content")
                for key in ("0" * 64, old)
            ] + [await real_site.call("POST", "/upload", {"x-upload-token": token, "x-filename": "a.txt", "x-expiry-days": "soon"}, b"content")]

        *forgotten, wrong = real_site.run(scenario)
        assert [(answer.status, answer.json()["code"]) for answer in forgotten] == [(403, "password")] * 2
        assert wrong.status == 400
        assert self.stored(real_site) == {}
        assert real_site.value("SELECT files_count FROM fh_upload_tokens WHERE token=%s", token) == 0


class TestBlockedContent:
    def test_a_blocked_file_does_not_come_back_under_another_name(self, real_site):
        user_id = real_site.account()
        key = secrets.token_hex(20)
        real_site.insert("api_keys", user_id=user_id, label="x", key_hash=hashlib.sha256(key.encode()).hexdigest(), key_prefix="x", created_at=1)
        bad = hashlib.sha256(b"bad").hexdigest()
        real_site.insert("blocked_hashes", sha256=bad, file_name="bad.txt", size=3, created_at=1)
        token = real_site.upload_token(user_id)

        async def scenario():
            return [
                await real_site.upload(b"bad", "innocent.jpg", token),
                await real_site.call("POST", "/sharex", {"authorization": f"Bearer {key}", "x-filename": "other.png"}, b"bad"),
                await real_site.upload(b"good", "good.txt", token),
            ]

        refused, by_key, good = real_site.run(scenario)

        for answer in (refused, by_key):
            assert (answer.status, answer.json()["code"]) == (403, "blocked_file")
        assert good.status == 200
        assert list(real_site.sql("SELECT original_name, sha256 FROM fh_files")) == [("good.txt", hashlib.sha256(b"good").hexdigest())]
        assert list(real_site.sql("SELECT attempts, last_user_id, last_ip FROM fh_blocked_hashes")) == [(2, user_id, real_site.ADDRESS)]
        assert real_site.value("SELECT files_count FROM fh_upload_tokens WHERE token=%s", token) == 1, "a refusal takes no place in the session"
        assert real_site.value("SELECT COUNT(*) FROM fh_upload_storage_reservations") == 0
        assert [path for path in real_site.staging.iterdir() if path.is_dir()] == []


class TestHealth:
    def test_the_public_probe_does_not_write_every_time(self, real_site):
        probes = []
        open_file = us.os.open

        def counted(path, *arguments, **options):
            if ".ready-" in str(path):
                probes.append(path)
            return open_file(path, *arguments, **options)

        real_site.monkeypatch.setattr(us.os, "open", counted)

        async def scenario():
            for _ in range(5):
                assert (await real_site.call("GET", "/health")).json()["status"] == "ok"
            public = len(probes)
            for _ in range(2):
                assert (await real_site.call("GET", "/ready")).status == 200
            return public, len(probes)

        assert real_site.run(scenario) == (1, 3)

    @pytest.mark.parametrize("broken, connected", [("storage", True), ("database", False)])
    def test_it_says_what_is_broken(self, real_site, broken, connected):
        if broken == "storage":
            real_site.staging.rmdir()
            real_site.staging.write_text("a file in the way")
        else:
            real_site.monkeypatch.setattr(us, "get_db_pool", nothing)
        answer = real_site.run(lambda: real_site.call("GET", "/health"))
        assert (answer.status, answer.json()["status"], answer.json()["database_connected"]) == (503, "unavailable", connected)


class TestPicturesOnPages:
    @pytest.mark.parametrize("instance, resource, status", [
        ("php-77", "other", 200), ("php-77", "same", 200), ("upload", "other", 429), ("upload", "same", 429),
    ])
    def test_they_do_not_take_the_place_of_a_download(self, real_site, instance, resource, status):
        real_site.sql("UPDATE fh_groups SET concurrent_downloads=1, concurrent_connections_per_file=1")
        file_id = real_site.file()
        now = int(time.time())
        real_site.insert("active_downloads", ip_address=real_site.ADDRESS, started_at=now, heartbeat_at=now,
                         file_id=file_id if resource == "same" else "other", instance_id=instance)
        assert real_site.run(lambda: real_site.download(file_id)).status == status


class TestTokensOfOneNetwork:
    HOME, PHONE, ELSEWHERE = "2001:db8:5:6::1", "2001:db8:5:6:aaaa::9", "2001:db8:5:7::1"

    @pytest.mark.parametrize("address, works", [(HOME, True), (PHONE, True), (ELSEWHERE, False), ("203.0.113.9", False)])
    def test_an_address_may_change_its_end(self, real_site, address, works):
        file_id = real_site.file()
        collection = real_site.collection(real_site.file())

        async def scenario():
            download, archive = (real_site.download_token(thing, address=self.HOME) for thing in (file_id, collection))
            return [
                (await real_site.upload(token=real_site.upload_token(address=self.HOME), address=address)).status,
                (await real_site.download(file_id, token=download, address=address)).status,
                (await real_site.call("GET", f"/collection?id={collection}&dt={archive}", address=address)).status,
            ]

        assert real_site.run(scenario) == ([200] * 3 if works else [403] * 3)

    def test_a_token_expires_and_belongs_to_one_thing(self, real_site):
        first, second = (real_site.collection(real_site.file()) for _ in range(2))
        file_id = real_site.file()

        async def scenario():
            token = real_site.download_token(first)
            other = (await real_site.call("GET", f"/collection?id={second}&dt={token}")).status
            old = real_site.download_token(file_id)
            real_site.sql("UPDATE fh_download_tokens SET created_at=created_at-901")
            return other, (await real_site.download(file_id, token=old)).status

        assert real_site.run(scenario) == (403, 403)


class TestTheOwnersDownload:
    CLOSED = ({"one_time": 1}, {"one_time": 1, "consumed_at": 5}, {"max_downloads": 1, "on_limit_action": "delete"},
              {"max_downloads": 2, "downloads": 2}, {"expires_at": 100})

    @pytest.mark.parametrize("columns", CLOSED)
    def test_a_file_is_not_used_up(self, real_site, columns):
        owner, stranger = real_site.account("owner"), real_site.account("stranger")
        file_id = real_site.file(user_id=owner, **columns)
        before = real_site.sql("SELECT downloads, consumed_at, consume_reservation_id FROM fh_files")
        usable = not {"consumed_at", "downloads", "expires_at"} & set(columns)

        async def scenario():
            mine = await real_site.download(file_id, owner)
            after = real_site.sql("SELECT downloads, consumed_at, consume_reservation_id FROM fh_files")
            return mine, after, (await real_site.download(file_id, stranger)).status

        mine, after, others = real_site.run(scenario)

        assert mine.status == 200 and mine.body == b"content" and after == before
        assert others == (200 if usable else 410)

    @pytest.mark.parametrize("columns", CLOSED)
    def test_a_collection_with_the_owners_files_is_not_used_up(self, real_site, columns):
        owner = real_site.account("owner")
        real_site.setting("collection_counts_file_downloads", 1)
        mine = real_site.file(user_id=owner, name="mine.txt", **columns)
        borrowed = real_site.file(name="borrowed.txt", one_time=1)
        collection = real_site.collection(mine, borrowed, user_id=owner, **columns)

        async def scenario():
            return await real_site.zip(collection, owner)

        try:
            answer = real_site.run(scenario)
        finally:
            real_site.setting("collection_counts_file_downloads", 0)

        assert answer.status == 200 and b"mine.txt" in answer.body and b"borrowed.txt" in answer.body
        state = {row[0]: row[1:] for row in real_site.sql("SELECT id, downloads, consumed_at IS NULL FROM fh_files")}
        unused = "consumed_at" not in columns
        assert state[mine] == (columns.get("downloads", 0), unused)
        assert state[borrowed] == (1, 0), "a one-time file of somebody else is used up"
        assert real_site.sql("SELECT downloads, consumed_at IS NULL FROM fh_collections") == (
            (columns.get("downloads", 0), unused),
        )

    def test_the_transfer_allowance_still_counts(self, real_site):
        owner = real_site.account("owner")
        real_site.sql("UPDATE fh_groups SET transfer_quota_bytes=10, transfer_quota_period='day' WHERE is_default=1")
        file_id = real_site.file(b"1234567", user_id=owner)

        async def scenario():
            return [(await real_site.download(file_id, owner)).status for _ in range(2)]

        assert real_site.run(scenario) == [200, 429]


class TestDeletionAfterTheLastDownload:
    def _finished(self, site, kind, resource_id, state="completed", ended=None):
        reservation = us.secrets.token_hex(16)
        now = int(time.time())
        ended = now if ended is None else ended
        site.insert("download_reservations", id=reservation, resource_type=kind, resource_id=resource_id,
                    token_fingerprint="a" * 64, ip_address="x", state=state, lease_until=ended, created_at=ended,
                    updated_at=ended)
        site.insert("download_reservation_effects", reservation_id=reservation, effect_type="counter",
                    resource_type=kind, resource_id=resource_id)

    def test_a_deletion_cut_off_by_a_restart_is_made_up_for(self, real_site):
        spent = {"max_downloads": 1, "downloads": 1, "on_limit_action": "delete"}
        due = real_site.file(**spent)
        self._finished(real_site, "file", due)
        kept = real_site.file(**{**spent, "on_limit_action": "keep"})
        self._finished(real_site, "file", kept)
        lowered = real_site.file(**{**spent, "downloads": 9})
        self._finished(real_site, "file", lowered, ended=int(time.time()) - 2 * DAY)
        running = real_site.file(**spent)
        self._finished(real_site, "file", running)
        self._finished(real_site, "file", running, state="started")
        owner = real_site.account()
        real_site.insert("collections", id="coll1", name="c", user_id=owner, delete_token="!", created_at=1, **spent)
        self._finished(real_site, "collection", "coll1")

        assert real_site.run(us.finish_deletions_after_limit) == 2

        assert {row[0] for row in real_site.sql("SELECT id FROM fh_files")} == {kept, lowered, running}
        assert real_site.value("SELECT file_id FROM fh_file_deletion_queue") == due
        assert real_site.value("SELECT COUNT(*) FROM fh_collections") == 0

    def test_a_broken_deletion_is_repeated_by_the_scheduler(self, real_site, monkeypatch):
        file_id = real_site.file(max_downloads=1, on_limit_action="delete")
        delete = us.delete_file_after_limit

        async def killed(_file_id):
            raise RuntimeError("the process ended here")

        async def scenario():
            monkeypatch.setattr(us, "delete_file_after_limit", killed)
            answer = await real_site.download(file_id)
            assert answer.status == 200
            assert real_site.value("SELECT downloads FROM fh_files WHERE id=%s", file_id) == 1
            monkeypatch.setattr(us, "delete_file_after_limit", delete)
            return await us.finish_deletions_after_limit()

        assert real_site.run(scenario) == 1
        assert real_site.value("SELECT COUNT(*) FROM fh_files") == 0


class TestRestart:
    def test_a_start_forgets_the_uploads_of_the_process_before(self, real_site):
        (real_site.staging / "abc-1").mkdir()
        (real_site.staging / "abc-1" / "part.bin").write_bytes(b"part")
        real_site.insert("upload_storage_reservations", id="a" * 32, size=5, expires_at=int(time.time()) + DAY,
                         created_at=1)

        async def scenario():
            await us.startup()
            try:
                return await real_site.upload(b"after the start")
            finally:
                await us.shutdown()
                await asyncio.sleep(0)

        assert real_site.run(scenario).status == 200
        assert list(real_site.staging.iterdir()) == []
        assert real_site.value("SELECT COUNT(*) FROM fh_upload_storage_reservations") == 0

    @staticmethod
    def _server(site):
        with socket.socket() as probe:
            probe.bind(("127.0.0.1", 0))
            port = probe.getsockname()[1]
        paths = {name: str(getattr(us, name)) for name in (
            "CONFIG_FILE", "UPLOADS_DIR", "DATA_DIR", "STAGING_DIR", "THUMBS_DIR", "INSTANCE_LOCK_FILE",
            "STORAGE_REPORT_FILE",
        )}
        script = (
            "import json, sys, pathlib\n"
            "sys.path[:0] = [sys.argv[1], sys.argv[1] + '/tests/python']\n"
            "from names import us\n"
            "for name, value in json.loads(sys.argv[2]).items(): setattr(us, name, pathlib.Path(value))\n"
            "us.PORT, us.SHUTDOWN_GRACE_SECONDS = int(sys.argv[3]), 1\n"
            "us.main()\n"
        )
        return subprocess.Popen(
            [sys.executable, "-c", script, str(us.APP_DIR), json.dumps(paths), str(port)],
            stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True, encoding="utf-8",
            creationflags=subprocess.CREATE_NEW_PROCESS_GROUP if os.name == "nt" else 0,
        ), port

    @staticmethod
    def _stop(server):
        server.send_signal(signal.CTRL_BREAK_EVENT if os.name == "nt" else signal.SIGTERM)
        return server.communicate(timeout=30)[0]

    def test_an_upload_in_parts_outlives_a_cut_a_stop_and_a_crash(self, real_site):
        body = os.urandom(3_000_000)
        headers = {"X-Forwarded-For": real_site.ADDRESS, "Host": "files"}

        def ask(method, path, payload=b"", **more):
            connection = http.client.HTTPConnection("127.0.0.1", port, timeout=20)
            try:
                connection.request(method, path, payload or None, {**headers, **more})
                answer = connection.getresponse()
                text = answer.read().decode()
                assert answer.status == 200, text
                return text
            finally:
                connection.close()

        def break_off(offset, how):
            sock = self._connect(server, port)
            lines = {**headers, "X-Upload-Offset": offset, "Content-Length": len(body) - offset}
            sock.sendall(("POST /upload/part HTTP/1.1\r\n" + "".join(f"{name}: {value}\r\n" for name, value in lines.items()) + "\r\n").encode()
                         + body[offset:offset + 900_000])  # Python 3.14 keeps up to 128 KiB in memory before it writes
            path = next(real_site.staging.glob("*/a.bin"))
            self._until(lambda: path.stat().st_size >= offset + 600_000)
            how()
            sock.close()

        server, port = self._server(real_site)
        try:
            self._connect(server, port).close()
            started = json.loads(ask("POST", "/upload/start", **{
                "X-Filename": "a.bin", "X-Upload-Size": str(len(body)), "X-Upload-Token": real_site.upload_token(),
            }))
            headers["X-Upload-Key"] = started["key"]
            break_off(0, lambda: None)
            cut = json.loads(ask("GET", "/upload/part"))["received"]
            assert 600_000 <= cut <= 900_000

            break_off(cut, lambda: self._stop(server))
            server, port = self._server(real_site)
            self._connect(server, port).close()
            stopped = json.loads(ask("GET", "/upload/part"))["received"]
            assert stopped >= cut + 600_000, "a stop keeps what has arrived"

            break_off(stopped, lambda: (server.kill(), server.communicate(timeout=30)))
            server, port = self._server(real_site)
            self._connect(server, port).close()
            crashed = json.loads(ask("GET", "/upload/part"))["received"]
            assert crashed == stopped, "after a crash only what was safely on the disk counts"
            ask("POST", "/upload/part", body[crashed:], **{"X-Upload-Offset": str(crashed)})
            file_id = ask("POST", "/upload/finish").split(":")[0]
            output = self._stop(server)
        finally:
            server.kill()

        assert (real_site.uploads / file_id / "a.bin").read_bytes() == body, output
        assert real_site.value("SELECT sha256 FROM fh_files") == hashlib.sha256(body).hexdigest()
        assert "Traceback" not in output

    def test_a_stop_during_an_upload_is_quick_and_leaves_nothing(self, real_site):
        server, port = self._server(real_site)
        try:
            token = real_site.upload_token()
            sock = self._connect(server, port)
            sock.sendall((
                "POST /upload HTTP/1.1\r\nHost: files\r\nX-Forwarded-For: " + real_site.ADDRESS
                + "\r\nX-Filename: a.bin\r\nX-Upload-Token: " + token + "\r\nContent-Length: 1000000\r\n\r\n"
            ).encode() + b"x" * 1000)
            self._until(lambda: any(real_site.staging.glob("*/a.bin")))
            assert real_site.value("SELECT COUNT(*) FROM fh_upload_storage_reservations") == 1

            started = time.monotonic()
            output = self._stop(server)
            sock.close()
        finally:
            server.kill()

        assert time.monotonic() - started < 15, output
        assert list(real_site.staging.iterdir()) == [], output
        assert real_site.value("SELECT COUNT(*) FROM fh_upload_storage_reservations") == 0, output
        assert real_site.value("SELECT files_count FROM fh_upload_tokens") == 0, output

    @staticmethod
    def _until(condition, seconds=20):
        deadline = time.monotonic() + seconds
        while not condition():
            assert time.monotonic() < deadline, "it did not happen in time"
            time.sleep(0.05)

    @staticmethod
    def _connect(server, port):
        deadline = time.monotonic() + 30
        while True:
            assert server.poll() is None and time.monotonic() < deadline, "the server did not start"
            try:
                return socket.create_connection(("127.0.0.1", port), timeout=20)
            except OSError:
                time.sleep(0.1)


class TestNotifications:
    def _rows(self, real_site):
        return real_site.sql(
            "SELECT subject, `count`, open_stack_key IS NOT NULL FROM fh_notifications ORDER BY id"
        )

    def test_downloads_at_the_same_time_are_one_line(self, real_site):
        owner = real_site.account()
        real_site.insert("collections", id="col1", name="Holiday", user_id=owner, delete_token="x", created_at=int(time.time()))

        async def scenario():
            await asyncio.gather(*(us.notify_collection_download("col1") for _ in range(4)))

        real_site.run(scenario)
        assert self._rows(real_site) == (("Holiday", 4, 1),)

        real_site.sql("UPDATE fh_notifications SET read_at = 1, open_stack_key = NULL")
        real_site.run(lambda: us.notify_collection_download("col1"))
        assert self._rows(real_site) == (("Holiday", 4, 0), ("Holiday", 1, 1))

        real_site.sql("UPDATE fh_notifications SET updated_at = updated_at - %s", 2 * DAY)
        real_site.run(lambda: us.notify_collection_download("col1"))
        assert [row[1:] for row in self._rows(real_site)] == [(4, 0), (1, 0), (1, 1)]

    def test_the_list_of_an_account_has_an_end(self, real_site, monkeypatch):
        monkeypatch.setattr(us, "MAX_NOTIFICATIONS_PER_USER", 2)
        owner = real_site.account()
        files = [real_site.file(name=f"{n}.txt", user_id=owner) for n in range(3)]
        real_site.insert("notifications", user_id=owner, type="plan.expiring", dedupe_key="kept", hidden_at=1, created_at=1, updated_at=1)

        async def scenario():
            for file_id in files:
                await us.notify_file_download(file_id)

        real_site.run(scenario)
        assert real_site.value("SELECT COUNT(*) FROM fh_notifications WHERE hidden_at IS NULL") == 2
        assert real_site.value("SELECT COUNT(*) FROM fh_notifications WHERE dedupe_key = 'kept'") == 1


class TestMetrics:
    def test_a_webhook_on_its_way_is_counted(self, real_site):
        real_site.insert("webhooks", user_id=real_site.account(), url="https://hook.example/", secret="s", created_at=0)
        hook = real_site.value("SELECT MAX(id) FROM fh_webhooks")
        for number, status in enumerate(("processing", "processing", "delivered")):
            real_site.insert(
                "webhook_deliveries", webhook_id=hook, event_id=str(number) * 32, event="upload", payload="{}",
                status=status, next_attempt_at=0, created_at=0,
            )

        async def scenario():
            answer = await us.metrics(http_request("/metrics", client=("127.0.0.1", 1)))
            return answer.body.decode()

        body = real_site.run(scenario)

        assert 'filehost_webhook_deliveries{status="processing"} 2' in body
        assert 'filehost_webhook_deliveries{status="delivered"} 1' in body
        assert 'filehost_webhook_deliveries{status="pending"} 0' in body
