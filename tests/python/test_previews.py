import asyncio
import json
import time
from pathlib import Path
from urllib.parse import urlencode

import pytest
import upload_server as us

pytestmark = pytest.mark.usefixtures("server_database")
SHARED = json.loads((Path(__file__).parents[1] / "fixtures/preview-address.json").read_text(encoding="utf-8"))
KEY = "k" * 64
MIB = 1024 * 1024
BODY = bytes(range(256)) * 4096 * 2


@pytest.fixture
def previews(real_site):
    real_site.setting("preview_key", KEY)
    us.preview_streams.clear()

    def ask(file_id, headers=None, mode="preview", user=0, until=None, signed_for=real_site.ADDRESS, sign=None, kind="video/mp4",
            password="", **options):
        fields = {"id": file_id, "until": until or int(time.time()) + 60, "mode": mode, "user": user, "type": kind}
        fields["sign"] = us._preview_sign(KEY, tuple(fields.values()), signed_for, password) if sign is None else sign
        return real_site.call("GET", "/preview?" + urlencode(fields), headers, **options)

    return ask


def test_php_and_this_server_sign_alike():
    signed = us._preview_sign(SHARED["key"], tuple(SHARED["fields"].values()), SHARED["address"], SHARED["password_hash"])
    assert signed == SHARED["sign"]


def test_a_film_is_sent_whole_and_by_pieces(real_site, previews):
    film = real_site.file(BODY, "zażółć.mp4")

    async def scenario():
        whole = await previews(film)
        return whole, await previews(film, {"range": "bytes=1000-"}), await previews(film, {"range": "bytes=5-9"}), \
            await previews(film, {"range": f"bytes={len(BODY)}-"}), await previews(film, {"if-none-match": whole.headers["etag"]})

    whole, rest, piece, beyond, known = real_site.run(scenario)
    assert (whole.status, whole.body, whole.headers["content-length"]) == (200, BODY, str(len(BODY)))
    assert (whole.headers["content-type"], whole.headers["accept-ranges"]) == ("video/mp4", "bytes")
    assert whole.headers["content-disposition"].startswith("inline;") and "%C5%BC" in whole.headers["content-disposition"]
    assert whole.headers["content-security-policy"].startswith("sandbox;") and whole.headers["x-content-type-options"] == "nosniff"
    assert whole.headers["cache-control"] == "private, max-age=600"
    assert (rest.status, rest.body, rest.headers["content-range"]) == (206, BODY[1000:], f"bytes 1000-{len(BODY) - 1}/{len(BODY)}")
    assert (piece.status, piece.body) == (206, BODY[5:10])
    assert (beyond.status, known.status, known.body) == (416, 304, b"")
    assert us.preview_streams == {}
    assert real_site.value("SELECT downloads FROM fh_files") == 0
    assert real_site.value("SELECT COUNT(*) FROM fh_traffic_logs") == 0, "PHP does not count previews there either"


@pytest.mark.parametrize("change, status", [
    ({}, 200),
    ({"until": 5}, 403),
    ({"signed_for": "198.51.100.7"}, 403),
    ({"sign": "0" * 64}, 403),
    ({"sign": ""}, 403),
    ({"sign": "ż"}, 403),
], ids=["as PHP made it", "over", "another network", "made up", "none", "letters"])
def test_only_the_address_from_php_works(real_site, previews, change, status):
    film = real_site.file()
    assert real_site.run(lambda: previews(film, **change)).status == status


@pytest.mark.parametrize("field, value", [("id", "other"), ("mode", "embed"), ("user", "5"), ("type", "text/html"), ("until", "4102444800")])
def test_no_field_can_be_changed(real_site, previews, field, value):
    fields = {"id": real_site.file(), "until": int(time.time()) + 60, "mode": "preview", "user": 0, "type": "video/mp4"}
    fields |= {"sign": us._preview_sign(KEY, tuple(fields.values()), real_site.ADDRESS, ""), field: value}
    assert real_site.run(lambda: real_site.call("GET", "/preview?" + urlencode(fields))).status == 403


@pytest.mark.parametrize("columns, password, status, cache", [
    ({"password_hash": "x"}, "x", 200, "no-store"),
    ({"password_hash": "x"}, "", 403, None),
    ({"password_hash": "y"}, "x", 403, None),
    ({"expires_at": 5}, "", 410, None),
    ({"max_downloads": 9}, "", 403, None),
    ({"one_time": 1}, "", 403, None),
], ids=["password given", "password added", "password changed", "expired", "limited", "one-time"])
def test_a_link_closed_meanwhile_stops_the_address(real_site, previews, columns, password, status, cache):
    film = real_site.file(**columns)
    answer = real_site.run(lambda: previews(film, password=password))
    assert (answer.status, answer.headers.get("cache-control") if cache else None) == (status, cache)


def test_a_deleted_file_a_ban_and_a_break(real_site, previews):
    film, admin = real_site.file(), real_site.account(role="admin")

    async def scenario():
        gone = await previews("nosuchfile")
        real_site.setting("maintenance_mode", 1)
        us.settings_cache["checked_at"] = 0
        closed, open_to_admin = await previews(film), await previews(film, user=admin)
        real_site.insert("blacklists", type="ip", value=real_site.ADDRESS, created_at=1)
        return [answer.status for answer in (gone, closed, open_to_admin, await previews(film, user=admin))]

    assert real_site.run(scenario) == [404, 503, 200, 403]


def allowance(site, user_id):
    return site.sql("SELECT used_bytes, reserved_bytes FROM fh_transfer_quota_usage WHERE subject_key=%s", str(user_id))


def test_what_was_sent_is_charged_and_no_more(real_site, previews):
    user_id = real_site.account()
    real_site.sql("UPDATE fh_groups SET transfer_quota_bytes=%s", 3 * MIB)
    film = real_site.file(BODY)

    async def scenario():
        await previews(film, {"range": "bytes=0-999"}, user=user_id)
        assert allowance(real_site, user_id) == ((1000, 0),)
        await previews(film, user=user_id, stop_after=1)
        used, reserved = allowance(real_site, user_id)[0]
        assert reserved == 0 and 1000 < used < len(BODY), "somebody who leaves pays for what has gone out"
        return [(await previews(film, user=user_id)).status for _ in range(3)]

    statuses = real_site.run(scenario)
    assert statuses[-1] == 429 and us.preview_streams == {}
    assert allowance(real_site, user_id)[0][1] == 0


def test_a_long_film_takes_its_allowance_in_steps(real_site, previews, monkeypatch):
    user_id = real_site.account()
    monkeypatch.setattr(us, "PREVIEW_STEP_BYTES", 600_000)
    real_site.sql("UPDATE fh_groups SET transfer_quota_bytes=%s", 1_500_000)
    film = real_site.file(BODY)

    answer = real_site.run(lambda: previews(film, user=user_id))
    assert answer.status == 200 and 600_000 <= len(answer.body) <= 1_500_000, "it starts, and ends where the allowance does"
    assert allowance(real_site, user_id) == ((len(answer.body), 0),)


def test_one_network_does_not_take_every_place(real_site, previews):
    real_site.setting("preview_max_per_ip", 2)
    film = real_site.file(BODY)

    async def scenario():
        gate = asyncio.Event()
        read = us.throttled_file_reader

        async def held(*arguments):
            async for chunk in read(*arguments):
                yield chunk
                await gate.wait()

        real_site.monkeypatch.setattr(us, "throttled_file_reader", held)
        running = [asyncio.ensure_future(previews(film)) for _ in range(2)]
        for _ in range(1000):
            if us.preview_streams.get(real_site.ADDRESS, 0) == 2:
                break
            await asyncio.sleep(0.01)
        third = await previews(film)
        running.append(asyncio.ensure_future(previews(film, signed_for="198.51.100.7", address="198.51.100.7")))
        await asyncio.sleep(0.05)
        gate.set()
        return third.status, third.headers["retry-after"], [(await task).status for task in running], (await previews(film)).status

    assert real_site.run(scenario) == (429, "5", [200, 200, 200], 200)


def test_a_failure_on_the_way_gives_the_place_back(real_site, previews, monkeypatch):
    film = real_site.file()

    async def broken(_user):
        raise us.HTTPException(status_code=503, detail="Database unavailable")

    monkeypatch.setattr(us, "get_user_group_limits", broken)
    assert real_site.run(lambda: previews(film)).status == 503
    assert us.preview_streams == {}


def test_a_long_text_keeps_its_letters(real_site, previews):
    text = real_site.file("zażółć gęślą jaźń".encode(), "notes.txt")
    answer = real_site.run(lambda: previews(text, kind="text/plain"))
    assert (answer.headers["content-type"], answer.body.decode()) == ("text/plain; charset=utf-8", "zażółć gęślą jaźń")


@pytest.mark.parametrize("mode, listed, stopped", [("embed", 1, True), ("embed", 1, False), ("preview", 0, False)])
def test_an_embedded_picture_is_listed_and_can_be_stopped(real_site, previews, monkeypatch, mode, listed, stopped):
    monkeypatch.setattr(us, "EMBED_BEAT_SECONDS", 0)
    film = real_site.file(BODY)
    read = us.throttled_file_reader

    async def scenario():
        started, gate = asyncio.Event(), asyncio.Event()

        async def held(*arguments):
            async for chunk in read(*arguments):
                yield chunk
                started.set()
                await gate.wait()

        monkeypatch.setattr(us, "throttled_file_reader", held)
        running = asyncio.ensure_future(previews(film, mode=mode))
        await started.wait()
        rows = real_site.sql("SELECT ip_address, file_id, LEFT(instance_id, 4) FROM fh_active_downloads")
        if stopped:
            real_site.sql("DELETE FROM fh_active_downloads")
        gate.set()
        return rows, await running

    rows, answer = real_site.run(scenario)
    assert rows == ((real_site.ADDRESS, film, "php-"),) * listed, "listed, and not counted as a download of this visitor"
    assert (len(answer.body) < len(BODY)) is stopped
    assert real_site.value("SELECT COUNT(*) FROM fh_active_downloads") == 0 and us.preview_streams == {}


def test_a_blink_of_the_database_stops_no_film(real_site):
    async def scenario():
        await us.require_storage_ready()
        return await us._embed_goes_on(None, 1)

    assert real_site.run(scenario) is True


def test_the_speed_of_the_group_applies(real_site, previews):
    film = real_site.file(b"x" * 3000)
    real_site.sql("UPDATE fh_groups SET limit_download=10000")
    started = time.monotonic()
    assert real_site.run(lambda: previews(film)).status == 200
    assert time.monotonic() - started > 0.15
