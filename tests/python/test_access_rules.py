import hashlib
import hmac
import json
from pathlib import Path

import pytest
import upload_server as us

pytestmark = pytest.mark.usefixtures("server_database")
SHARED = json.loads((Path(__file__).parents[1] / "fixtures/collection-token.json").read_text(encoding="utf-8"))
COLLECTION, SECRET, FUTURE, PAST = SHARED["collection"], SHARED["delete_token"], SHARED["until"], 5


def signed(text, key=SECRET):
    return hmac.new(key.encode(), text.encode(), hashlib.sha256).hexdigest()


LINKS = {
    "an ordinary link": ({}, 200),
    "expired": ({"expires_at": PAST}, 410),
    "still valid": ({"expires_at": FUTURE}, 200),
    "at its cap": ({"max_downloads": 2, "downloads": 2}, 410),
    "one download left": ({"max_downloads": 2, "downloads": 1}, 200),
    "one-time and used": ({"one_time": 1, "consumed_at": PAST}, 410),
    "one-time and new": ({"one_time": 1}, 200),
}


@pytest.mark.parametrize("kind", ["file", "collection"])
@pytest.mark.parametrize("columns, status", LINKS.values(), ids=LINKS)
def test_a_link_opens_only_what_its_owner_allows(real_site, kind, columns, status):
    if kind == "file":
        resource = real_site.file(**columns)
        assert real_site.run(lambda: real_site.download(resource)).status == status
    else:
        resource = real_site.collection(real_site.file(), **columns)
        assert real_site.run(lambda: real_site.zip(resource)).status == status


@pytest.mark.parametrize("token, status", [
    ("", 403),
    (SHARED["unlock"], 200),
    (f"{FUTURE}.{signed(f'{COLLECTION}|{FUTURE}')}", 200),
    (f"{FUTURE + 1}.{SHARED['unlock'].split('.')[1]}", 403),
    (f"{PAST}.{signed(f'{COLLECTION}|{PAST}')}", 403),
    (f"{FUTURE}.{signed(f'another|{FUTURE}')}", 403),
    (f"{FUTURE}.{signed(f'{COLLECTION}|{FUTURE}', 'another secret')}", 403),
], ids=["none", "signed by PHP", "signed here", "longer life", "over", "of another collection", "another secret"])
def test_the_password_of_a_collection_cannot_be_left_out(real_site, token, status):
    real_site.collection(real_site.file(), id=COLLECTION, delete_token=SECRET, password_hash="x")

    async def scenario():
        issued = real_site.download_token(COLLECTION)
        return (await real_site.call("GET", f"/collection?id={COLLECTION}&dt={issued}&t={token}")).status

    assert real_site.run(scenario) == status


def test_the_other_tokens_signed_by_php():
    members, viewer = SHARED["members"], SHARED["viewer"]
    assert us._collection_member_token_ids(COLLECTION, members["token"], SECRET) == set(members["files"])
    assert us._collection_viewer_id(COLLECTION, viewer["tag"], SECRET) == viewer["user"]
    for collection, secret in (("another", SECRET), (COLLECTION, "another secret")):
        assert us._collection_member_token_ids(collection, members["token"], secret) is None
        assert us._collection_viewer_id(collection, viewer["tag"], secret) is None


@pytest.mark.parametrize("columns, status", [
    ({}, 200), ({"password_hash": "x"}, 403), ({"one_time": 1}, 403), ({"expires_at": PAST}, 410),
    ({"max_downloads": 2, "downloads": 2}, 410), ({"mime_type": "text/plain"}, 404),
], ids=["ordinary", "password", "one-time", "expired", "at its cap", "not a picture"])
def test_a_thumbnail_shows_nothing_that_is_closed(real_site, monkeypatch, columns, status):
    monkeypatch.setattr(us, "THUMBS_AVAILABLE", True)
    file_id = real_site.file(name="photo.jpg", **{"mime_type": "image/jpeg", **columns})
    us.THUMBS_DIR.mkdir(parents=True, exist_ok=True)
    (us.THUMBS_DIR / f"{file_id}.jpg").write_bytes(b"cached picture")

    answer = real_site.run(lambda: real_site.call("GET", f"/thumb?id={file_id}"))

    assert answer.status == status
    assert (answer.body == b"cached picture") == (status == 200)


def test_a_thumbnail_kept_by_the_browser_is_only_asked_about_until_the_file_is_closed(real_site, monkeypatch):
    monkeypatch.setattr(us, "THUMBS_AVAILABLE", True)
    file_id = real_site.file(name="photo.jpg", mime_type="image/jpeg")
    us.THUMBS_DIR.mkdir(parents=True, exist_ok=True)
    picture = us.THUMBS_DIR / f"{file_id}.jpg"
    picture.write_bytes(b"cached picture")

    def ask(tag=""):
        return real_site.run(lambda: real_site.call("GET", f"/thumb?id={file_id}", {"if-none-match": tag} if tag else None))

    first = ask()
    assert (first.status, first.headers["cache-control"]) == (200, "private, no-cache")
    tag = first.headers["etag"]
    for known in (tag, f'W/{tag}', f'"other", {tag}'):
        again = ask(known)
        assert (again.status, again.body, again.headers["etag"]) == (304, b"", tag)

    picture.write_bytes(b"another picture")
    assert ask(tag).body == b"another picture"
    real_site.sql("UPDATE fh_files SET password_hash='x' WHERE id=%s", file_id)
    assert ask(tag).status == 403


@pytest.mark.parametrize("supplied, status", [("Bearer secret-metrics-token", 200), ("Bearer wrong", 401), ("", 401)])
def test_metrics_ask_for_their_token(real_site, supplied, status):
    real_site.setting("metrics_token", "secret-metrics-token")
    answer = real_site.run(lambda: real_site.call("GET", "/metrics", {"authorization": supplied} if supplied else None))
    assert answer.status == status
