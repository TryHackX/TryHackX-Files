import time

import pytest

pytestmark = pytest.mark.usefixtures("server_database")


def put(site, token, size=100, name="photo.jpg", **headers):
    return site.call("POST", "/upload", {"x-upload-token": token, "x-filename": name, **headers}, b"x" * size)


def in_box(site, box):
    return [row[0] for row in site.sql(
        "SELECT f.original_name FROM fh_collection_files m JOIN fh_files f ON f.id = m.file_id "
        "WHERE m.collection_id = %s ORDER BY m.position", box["collection_id"],
    )]


def test_a_stranger_puts_files_on_the_account_of_the_owner(real_site):
    owner = real_site.account()
    token, box = real_site.drop_box(owner)

    async def scenario():
        return [
            await put(real_site, token, name="a.jpg", **{"x-one-time": "1", "x-expiry-days": "1", "x-upload-password": "0" * 64}),
            await put(real_site, token, name="b.jpg"),
        ]

    assert [answer.status for answer in real_site.run(scenario)] == [200, 200]
    assert in_box(real_site, box) == ["a.jpg", "b.jpg"]
    assert real_site.sql("SELECT DISTINCT user_id, one_time, expires_at, password_hash, uploaded_ip FROM fh_files") == (
        (owner, 0, None, None, real_site.ADDRESS),
    ), "how the files are shared is the owner's choice"
    assert real_site.sql("SELECT user_id, type, subject, link, count FROM fh_notifications") == (
        (owner, "drop.received", "Holiday", "/panel.php?tab=boxes", 2),
    )


def test_a_full_box_takes_nothing_more_and_running_uploads_count(real_site):
    token, box = real_site.drop_box(real_site.account())

    async def start(size):
        return await real_site.call("POST", "/upload/start", {"x-upload-token": token, "x-filename": "film", "x-upload-size": str(size)})

    async def scenario():
        first = await start(700)
        refused = [await put(real_site, token, 301), await start(301)]
        fits = await put(real_site, token, 300)
        await real_site.call("POST", "/upload/cancel", {"x-upload-key": first.json()["key"]})
        return refused, fits, await put(real_site, token, 700), await put(real_site, token, 1)

    refused, fits, after, full = real_site.run(scenario)
    for answer in (*refused, full):
        assert (answer.status, answer.json()["code"]) == (507, "drop_box")
        assert "no room" in answer.json()["detail"]
    assert (fits.status, after.status) == (200, 200)
    assert real_site.value("SELECT SUM(size) FROM fh_files") == 1000
    assert real_site.value("SELECT files_count FROM fh_upload_tokens WHERE token=%s", token) == 2, "refusals take no place in the session"


def test_the_number_of_files_is_limited_too(real_site):
    token, box = real_site.drop_box(real_site.account(), max_files=2)

    async def scenario():
        return [await put(real_site, token, name=str(n)) for n in range(3)]

    *taken, refused = real_site.run(scenario)
    assert [answer.status for answer in taken] == [200, 200]
    assert (refused.status, refused.json()["code"]) == (507, "drop_box")
    assert "no more files" in refused.json()["detail"]


@pytest.mark.parametrize("change", ["over", "gone"])
def test_a_closed_box_takes_nothing(real_site, change):
    token, box = real_site.drop_box(real_site.account(), expires_at=int(time.time()) - 1 if change == "over" else int(time.time()) + 99)
    if change == "gone":
        real_site.sql("DELETE FROM fh_drop_boxes")

    async def scenario():
        return await put(real_site, token)

    refused = real_site.run(scenario)
    assert (refused.status, refused.json()["code"], refused.json()["detail"]) == (403, "drop_box", "This drop box is closed")
    assert real_site.value("SELECT COUNT(*) FROM fh_files") == 0


def test_a_file_in_parts_reaches_the_box_with_its_last_step(real_site):
    token, box = real_site.drop_box(real_site.account())

    async def scenario():
        started = await real_site.call("POST", "/upload/start", {"x-upload-token": token, "x-filename": "film", "x-upload-size": "900"})
        key = {"x-upload-key": started.json()["key"]}
        await real_site.call("POST", "/upload/part", {**key, "x-upload-offset": "0", "content-length": "900"}, b"y" * 900)
        assert in_box(real_site, box) == []
        return await real_site.call("POST", "/upload/finish", {**key, "x-one-time": "1"})

    assert real_site.run(scenario).status == 200
    assert in_box(real_site, box) == ["film"]
    assert real_site.value("SELECT one_time FROM fh_files") == 0
    assert real_site.value("SELECT count FROM fh_notifications") == 1


def test_without_its_collection_the_file_still_reaches_the_owner(real_site):
    owner = real_site.account()
    token, _box = real_site.drop_box(owner, collection_id=None)

    async def scenario():
        return await put(real_site, token)

    assert real_site.run(scenario).status == 200
    assert real_site.value("SELECT user_id FROM fh_files") == owner


def test_an_owner_who_wants_no_notifications_gets_none(real_site):
    owner = real_site.account()
    token, box = real_site.drop_box(owner)
    real_site.setting("notification_defaults", '{"drop.received": {"enabled": false}}')

    async def scenario():
        return await put(real_site, token)

    assert real_site.run(scenario).status == 200
    assert in_box(real_site, box) == ["photo.jpg"]
    assert real_site.value("SELECT COUNT(*) FROM fh_notifications") == 0
