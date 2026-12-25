import asyncio
import hashlib
import json
import time

import pytest
import upload_server as us

pytestmark = pytest.mark.usefixtures("server_database")
MIB = 1024 * 1024
BODY = b"0123456789" * 30_000
SIZE = len(BODY)
HALF = 100_000


class Parts:
    def __init__(self, site):
        self.site = site
        self.key = ""

    async def start(self, size=SIZE, name="film.bin", token=None, user_id=None, **options):
        answer = await self.site.call("POST", "/upload/start", {
            "x-filename": name, "x-upload-size": str(size), "x-upload-token": token or self.site.upload_token(user_id),
        }, **options)
        self.key = answer.json().get("key", "")
        return answer

    async def part(self, offset, body, declared=None, **options):
        return await self.site.call("POST", "/upload/part", {
            "x-upload-key": self.key, "x-upload-offset": str(offset), "content-length": str(declared or len(body)),
        }, body, **options)

    async def ask(self, method, path):
        return await self.site.call(method, path, {"x-upload-key": self.key})

    async def received(self):
        return (await self.ask("GET", "/upload/part")).json()["received"]

    async def finish(self, **options):
        return await self.site.call("POST", "/upload/finish", {"x-upload-key": self.key, **options})


@pytest.fixture
def parts(real_site):
    return Parts(real_site)


def stored(site):
    return site.sql("SELECT id, original_name, size, sha256, user_id FROM fh_files")


def assert_nothing_left(site):
    assert list(site.staging.iterdir()) == []
    for table in ("upload_parts", "upload_storage_reservations", "active_uploads"):
        assert site.value(f"SELECT COUNT(*) FROM fh_{table}") == 0, table
    assert us.active_staging == set() and us.guest_uploads == {} and us.part_digests == {} and us.part_locks == {}


def age(site, seconds):
    site.sql("UPDATE fh_upload_parts SET updated_at = updated_at - %s, done_at = done_at - %s", seconds, seconds)


def after_a_restart(site):
    for name in ("active_staging", "active_reservations"):
        site.monkeypatch.setattr(us, name, set())
    for name in ("guest_uploads", "part_digests", "part_locks", "running_parts"):
        site.monkeypatch.setattr(us, name, {})


def test_the_whole_way_of_one_file(real_site, parts):
    user_id = real_site.account()
    token = real_site.upload_token(user_id)
    real_site.insert("webhooks", user_id=user_id, url="https://example.test/", secret="s", events="upload", is_active=1, created_at=1)

    async def scenario():
        started = await parts.start(token=token, name="film .bin")
        assert (started.status, started.json()["received"], started.json()["part"]) == (200, 0, 16 * MIB)
        assert real_site.value("SELECT size FROM fh_upload_storage_reservations") == len(BODY), "the space for all of it"
        for offset in range(0, len(BODY), HALF):
            answer = await parts.part(offset, BODY[offset:offset + HALF])
            assert (answer.status, answer.json()["received"]) == (200, offset + HALF)
            assert real_site.value("SELECT received FROM fh_active_uploads WHERE status='active'") is not None
        return [await parts.finish() for _ in range(2)]

    first, second = real_site.run(scenario)

    file_id, delete_token = first.body.decode().split(":")
    assert (first.status, first.body, first.headers["x-file-id"]) == (200, second.body, file_id)
    assert stored(real_site) == ((file_id, "film .bin", len(BODY), hashlib.sha256(BODY).hexdigest(), user_id),)
    assert (real_site.uploads / file_id / "film .bin").read_bytes() == BODY
    assert real_site.value("SELECT delete_token FROM fh_files") == us.hash_delete_token(delete_token)
    assert real_site.value("SELECT files_count FROM fh_upload_tokens WHERE token=%s", token) == 1
    assert real_site.sql("SELECT transfer_size FROM fh_traffic_logs") == ((len(BODY),),)
    assert real_site.value("SELECT COUNT(*) FROM fh_webhook_deliveries") == 1
    assert real_site.value("SELECT done_at FROM fh_upload_parts") is not None
    age(real_site, 3601)
    real_site.run(us.settle_quiet_uploads)
    assert_nothing_left(real_site)


@pytest.mark.parametrize("ending", ["lost", "silent"])
def test_a_broken_part_leaves_what_has_arrived(real_site, parts, ending):
    async def scenario():
        await parts.start()
        broken = asyncio.ensure_future(parts.part(0, BODY[:HALF], declared=len(BODY), ending=ending))
        if ending == "silent":
            for _ in range(1000):
                if next(real_site.staging.rglob("film.bin")).stat().st_size > HALF - 10_000:
                    break
                await asyncio.sleep(0.01)
        else:
            await broken
        received = await asyncio.wait_for(parts.received(), 5)
        await asyncio.wait_for(broken, 5)
        assert received == HALF
        assert (await parts.part(received, BODY[received:])).status == 200
        return await parts.finish()

    assert real_site.run(scenario).status == 200
    assert stored(real_site)[0][3] == hashlib.sha256(BODY).hexdigest()


def test_the_options_come_with_the_last_step(real_site, parts):
    key = "7" * 64
    real_site.insert("upload_passwords", id=hashlib.sha256(key.encode()).hexdigest(), password_hash="hash", created_at=int(time.time()))

    async def scenario():
        await parts.start()
        await parts.part(0, BODY)
        return [
            await parts.finish(**{"x-upload-password": "8" * 64}),
            await parts.finish(**{"x-upload-password": key, "x-expiry-days": "1", "x-max-downloads": "2"}),
            await parts.finish(),
        ]

    forgotten, first, second = real_site.run(scenario)
    assert (forgotten.status, forgotten.json()["code"]) == (403, "password")
    assert (first.status, second.status, first.body) == (200, 200, second.body)
    assert real_site.sql("SELECT password_hash, expires_at - uploaded_at, max_downloads FROM fh_files") == (("hash", 86400, 2),)


def test_it_goes_on_after_a_restart_of_the_server(real_site, parts):
    async def before():
        await parts.start()
        await parts.part(0, BODY[:HALF])

    async def after():
        assert us.claim_single_instance()
        (real_site.staging / "left-by-a-crash").mkdir()
        assert await us.discard_interrupted_uploads() == 1
        assert us.guest_uploads == {real_site.value("SELECT id FROM fh_upload_storage_reservations"): (real_site.ADDRESS, HALF)}
        assert await parts.received() == HALF
        await parts.part(HALF, BODY[HALF:])
        return await parts.finish()

    real_site.run(before)
    after_a_restart(real_site)
    assert real_site.run(after).status == 200
    assert stored(real_site)[0][3] == hashlib.sha256(BODY).hexdigest(), "the whole file is read again"


def test_only_what_is_really_on_the_disk_counts(real_site, parts):
    async def scenario():
        await parts.start()
        await parts.part(0, BODY[:HALF])
        path = next(real_site.staging.rglob("film.bin"))
        with path.open("r+b") as handle:
            handle.truncate(1000)
        assert await parts.received() == 1000
        refused = await parts.part(HALF, BODY[HALF:])
        assert (refused.status, refused.json()["code"], refused.json()["received"]) == (412, "offset", 1000)
        await parts.part(1000, BODY[1000:])
        return await parts.finish()

    assert real_site.run(scenario).status == 200
    assert stored(real_site)[0][3] == hashlib.sha256(BODY).hexdigest()


def test_refusals_change_nothing(real_site, parts):
    async def scenario():
        too_big = await parts.start(size=6 * 1024 * MIB)
        empty = await parts.start(size=0)
        no_token = await parts.start(token="nothing")
        await parts.start()
        early = await parts.finish()
        too_long = await parts.part(0, BODY + b"x")
        ahead = await parts.part(5, BODY[5:])
        parts.key, key = "a" * 64, parts.key
        strange = [await parts.ask("GET", "/upload/part"), await parts.finish(), await parts.part(0, b"x"), await parts.ask("POST", "/upload/cancel")]
        parts.key = key
        real_site.insert("blacklists", type="ip", value=real_site.ADDRESS, created_at=1)
        banned = await parts.part(0, BODY)
        return [answer.status for answer in (too_big, empty, no_token, early, too_long, ahead, *strange, banned)]

    assert real_site.run(scenario) == [413, 400, 403, 412, 400, 412, 404, 404, 404, 404, 403]
    assert real_site.value("SELECT received FROM fh_upload_parts") == 0
    assert stored(real_site) == ()


def test_giving_up_frees_everything(real_site, parts):
    token = real_site.upload_token()

    async def scenario():
        await parts.start(token=token)
        await parts.part(0, BODY[:HALF])
        assert real_site.value("SELECT files_count FROM fh_upload_tokens WHERE token=%s", token) == 1
        assert (await parts.ask("POST", "/upload/cancel")).status == 200
        return (await parts.ask("GET", "/upload/part")).status

    assert real_site.run(scenario) == 404
    assert real_site.value("SELECT files_count FROM fh_upload_tokens WHERE token=%s", token) == 0
    assert_nothing_left(real_site)


@pytest.mark.parametrize("hours, seconds, kept", [(24, 23 * 3600, True), (24, 25 * 3600, False), (0, 300, True), (0, 700, False)])
def test_an_unfinished_upload_waits_its_time(real_site, parts, hours, seconds, kept):
    async def scenario():
        await parts.start()
        await parts.part(0, BODY[:HALF])
        age(real_site, seconds)
        us.settings_cache["upload_resume_hours"] = hours
        await us.settle_quiet_uploads()
        return (await parts.ask("GET", "/upload/part")).status

    assert real_site.run(scenario) == (200 if kept else 404)
    if not kept:
        assert_nothing_left(real_site)


def test_switched_off_the_page_is_told_to_send_it_the_old_way(real_site, parts):
    real_site.setting("upload_resume_hours", 0)
    assert real_site.run(parts.start).status == 404
    assert_nothing_left(real_site)


def test_a_quiet_upload_holds_only_what_it_has_filled(real_site, parts):
    user_id = real_site.account(storage_limit=len(BODY) + 1000)
    other = Parts(real_site)

    async def scenario():
        await parts.start(user_id=user_id)
        await parts.part(0, BODY[:HALF])
        assert (await other.start(size=2000, user_id=user_id)).status == 507
        age(real_site, 700)
        await us.settle_quiet_uploads()
        assert real_site.value("SELECT size FROM fh_upload_storage_reservations") == HALF
        assert (await other.start(size=2000, user_id=user_id)).status == 200
        refused = await parts.part(HALF, BODY[HALF:])
        assert refused.status == 507 and await parts.received() == HALF, "what is there stays"
        await other.ask("POST", "/upload/cancel")
        assert (await parts.part(HALF, BODY[HALF:])).status == 200
        assert real_site.value("SELECT size FROM fh_upload_storage_reservations") == len(BODY)
        return (await parts.finish()).status

    assert real_site.run(scenario) == 200


def test_the_day_of_a_guest_counts_quiet_uploads_once(real_site, parts):
    real_site.setting("guest_daily_upload_mb", 1)
    first, second = Parts(real_site), Parts(real_site)

    async def scenario():
        assert (await first.start(size=700_000)).status == 200
        await first.part(0, b"x" * 400_000)
        assert (await second.start(size=600_000)).status == 507
        age(real_site, 700)
        await us.settle_quiet_uploads()
        assert (await second.start(size=600_000)).status == 200
        assert (await first.part(400_000, b"x")).status == 507
        await second.ask("POST", "/upload/cancel")
        return (await first.part(400_000, b"x")).status

    assert real_site.run(scenario) == 200


def test_an_administrator_stops_it(real_site, parts):
    async def scenario():
        await parts.start()
        await parts.part(0, BODY[:HALF])
        real_site.sql("UPDATE fh_active_uploads SET status='cancelled'")
        stopped = await parts.part(HALF, BODY[HALF:])
        return stopped.status, stopped.json()["code"], (await parts.ask("GET", "/upload/part")).status

    assert real_site.run(scenario) == (409, "cancelled", 404)
    assert real_site.value("SELECT COUNT(*) FROM fh_upload_parts") == 0
    assert list(real_site.staging.iterdir()) == []


def test_the_dashboard_shows_one_that_came_back(real_site, parts):
    async def scenario():
        await parts.start()
        real_site.sql("DELETE FROM fh_active_uploads")
        await parts.part(0, BODY[:HALF])
        return real_site.sql("SELECT filename, size FROM fh_active_uploads")

    assert real_site.run(scenario) == (("film.bin", len(BODY)),)


def test_a_break_lets_the_running_one_finish(real_site, parts):
    admin = real_site.account(role="admin")
    theirs = Parts(real_site)

    async def scenario():
        await parts.start()
        await theirs.start(user_id=admin)
        real_site.setting("maintenance_mode", 1)
        us.settings_cache["checked_at"] = 0
        assert (await Parts(real_site).start()).json()["code"] == "maintenance"
        assert (await parts.part(0, BODY[:HALF])).status == 200
        age(real_site, 400)
        late = await parts.part(HALF, BODY[HALF:])
        return late.status, late.json()["code"], (await theirs.part(0, BODY)).status

    assert real_site.run(scenario) == (503, "maintenance", 200)


def test_blocked_content_is_refused_at_the_end(real_site, parts):
    real_site.insert("blocked_hashes", sha256=hashlib.sha256(BODY).hexdigest(), file_name="bad", size=1, created_at=1)

    async def scenario():
        await parts.start()
        await parts.part(0, BODY)
        return await parts.finish()

    answer = real_site.run(scenario)
    assert (answer.status, answer.json()["code"]) == (403, "blocked_file")
    assert_nothing_left(real_site)


@pytest.mark.parametrize("after_the_move", [False, True])
def test_a_failure_of_the_database_at_the_end_costs_nothing(real_site, parts, after_the_move):
    table = "fh_upload_parts" if after_the_move else "fh_files"

    async def scenario():
        await parts.start()
        await parts.part(0, BODY)
        with real_site.monkeypatch.context() as patch:
            if after_the_move:
                async def broken(self):
                    raise RuntimeError("lost")

                patch.setattr("aiomysql.connection.Connection.commit", broken)
            else:
                patch.setattr(us, "log_traffic", None)
            failed = await parts.finish()
        assert failed.status == 503 and await parts.received() == len(BODY)
        return await parts.finish()

    assert real_site.run(scenario).status == 200, table
    file_id = stored(real_site)[0][0]
    assert (real_site.uploads / file_id / "film.bin").read_bytes() == BODY


def test_an_account_that_is_gone_or_closed_gets_no_file(real_site, parts):
    user_id = real_site.account()

    async def scenario():
        await parts.start(user_id=user_id)
        await parts.part(0, BODY)
        real_site.sql("UPDATE fh_users SET is_active=0")
        closed = await parts.finish()
        real_site.sql("DELETE FROM fh_upload_tokens")
        real_site.sql("DELETE FROM fh_users")
        gone = await parts.finish()
        assert us.claim_single_instance()
        await us.discard_interrupted_uploads()
        return closed.status, gone.status

    assert real_site.run(scenario) == (403, 404)
    assert stored(real_site) == ()
    assert list(real_site.staging.iterdir()) == []


def test_the_refusal_of_a_part_reads_its_body_first(real_site, parts):
    async def scenario():
        await parts.start()
        return await parts.part(5, BODY)

    answer = real_site.run(scenario)
    assert (answer.status, answer.unread) == (412, 0)


def test_the_answers_never_say_where_files_are(real_site, parts):
    async def scenario():
        await parts.start()
        with real_site.monkeypatch.context() as patch:
            patch.setattr(us.aiofiles, "open", lambda *_arguments: (_ for _ in ()).throw(OSError(28, "No space", str(real_site.staging))))
            return await parts.part(0, BODY)

    answer = real_site.run(scenario)
    assert answer.status == 507
    assert "staging" not in json.dumps(answer.json())
    assert time.time() - real_site.value("SELECT updated_at FROM fh_upload_parts") < 60
