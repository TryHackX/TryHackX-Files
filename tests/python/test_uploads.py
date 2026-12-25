import asyncio
import hashlib
import json

import pytest
import upload_server as us
from fakes import OneConnectionPool, ScriptedCursor, use_pool


class TestApiKeyResolution:
    def test_key_requires_an_active_existing_user(self, monkeypatch):
        cursor = ScriptedCursor([("FROM `fh_api_keys`", (11, 7, None, None))])
        use_pool(monkeypatch, cursor)

        user_id = asyncio.run(us.resolve_api_key("secret-key"))

        assert user_id == 7
        lookup_query, _ = cursor.queries[0]
        assert "INNER JOIN `fh_users`" in lookup_query
        assert "u.`is_active` = 1" in lookup_query


    @pytest.mark.parametrize("scopes, until, status", [
        (None, None, None), ("upload", None, None), ("read,upload", 4_000_000_000, None),
        ("read,delete", None, 403), ("", None, 403), ("upload", 1, 401), (None, 1, 401),
    ])
    def test_a_key_uploads_only_when_it_may_and_until_its_date(self, monkeypatch, scopes, until, status):
        cursor = ScriptedCursor([("FROM `fh_api_keys`", (11, 7, scopes, until))])
        use_pool(monkeypatch, cursor)
        if status is None:
            assert asyncio.run(us.resolve_api_key("secret-key")) == 7
            return
        with pytest.raises(us.HTTPException) as refused:
            asyncio.run(us.resolve_api_key("secret-key"))
        assert refused.value.status_code == status
        assert not any(query.startswith("UPDATE") for query, _ in cursor.queries)

    def test_a_busy_database_is_not_a_wrong_key(self, monkeypatch):
        class BusyPool(OneConnectionPool):
            def acquire(self):
                raise us.HTTPException(status_code=503, detail="Database is busy")

        async def nothing_there():
            return None

        broken = ScriptedCursor()
        broken.execute = nothing_there
        for pool in (BusyPool(ScriptedCursor()), OneConnectionPool(broken), None):
            async def get(pool=pool):
                return pool

            monkeypatch.setattr(us, "get_db_pool", get)
            with pytest.raises(us.HTTPException) as refused:
                asyncio.run(us.resolve_api_key("secret-key"))
            assert refused.value.status_code == 503


class TestReadBodyBeforeRefusal:
    @pytest.mark.parametrize("status, path, headers, read, left", [
        (507, "/upload", [], 0, 0), (403, "/sharex", [], 1, 0), (507, "/upload", [], 3, 0),
        (507, "/upload", [(b"expect", b"100-continue")], 0, 3), (507, "/upload", [(b"expect", b"100-Continue")], 1, 0),
        (409, "/upload", [], 1, 2), (200, "/upload", [], 0, 3), (507, "/download", [], 0, 3),
    ])
    def test_who_waits_for_the_rest(self, status, path, headers, read, left):
        parts = [{"type": "http.request", "body": b"x", "more_body": more} for more in (True, True, False)]
        seen = []

        async def app(_scope, receive, send):
            for _ in range(read):
                await receive()
            await send({"type": "http.response.start", "status": status, "headers": []})

        async def receive():
            return parts.pop(0)

        async def send(_message):
            seen.append(len(parts))

        scope = {"type": "http", "method": "POST", "path": path, "headers": headers}
        asyncio.run(us.ReadBodyBeforeRefusal(app)(scope, receive, send))
        assert seen == [left]

    def test_a_client_that_leaves_ends_the_wait(self):
        parts = [{"type": "http.request", "body": b"x", "more_body": True}, {"type": "http.disconnect"}]
        sent = []

        async def app(_scope, _receive, send):
            await send({"type": "http.response.start", "status": 413, "headers": []})

        async def receive():
            return parts.pop(0)

        async def send(message):
            sent.append(message["status"])

        asyncio.run(us.ReadBodyBeforeRefusal(app)({"type": "http", "method": "POST", "path": "/upload"}, receive, send))
        assert (sent, parts) == ([413], [])


class TestUploadStaging:
    def test_publish_commits_row_and_atomic_directory_before_success(self, monkeypatch, tmp_path):
        uploads = tmp_path / "uploads"
        staging_root = uploads / ".staging"
        uploads.mkdir()
        staging_root.mkdir()
        staging = staging_root / "file1-nonce"
        staging.mkdir()
        (staging / "payload.bin").write_bytes(b"payload")
        final = uploads / "file1"

        cursor = ScriptedCursor()
        connection = use_pool(monkeypatch, cursor).connection
        monkeypatch.setattr(us, "UPLOADS_DIR", uploads)
        monkeypatch.setattr(us, "STAGING_DIR", staging_root)

        asyncio.run(
            us.commit_staged_upload(
                staging,
                final,
                "file1",
                "payload.bin",
                "application/octet-stream",
                7,
                "hash",
                "203.0.113.1",
                5,
                hashlib.sha256(b"payload").hexdigest(),
            )
        )

        assert connection.events == ["begin", "commit"]
        assert [query.split("`")[1] for query, _ in cursor.queries] == ["fh_blocked_hashes", "fh_files", "fh_traffic_logs"]
        assert not staging.exists()
        assert (final / "payload.bin").read_bytes() == b"payload"
        manifest = json.loads(
            (final / us.STORAGE_MANIFEST_NAME).read_text(encoding="utf-8")
        )
        assert manifest == {
            "version": 1,
            "name": "payload.bin",
            "size": 7,
            "sha256": hashlib.sha256(b"payload").hexdigest(),
        }

    def test_database_failure_removes_staging_and_never_publishes(self, monkeypatch, tmp_path):
        uploads = tmp_path / "uploads"
        staging_root = uploads / ".staging"
        uploads.mkdir()
        staging_root.mkdir()
        staging = staging_root / "file2-nonce"
        staging.mkdir()
        (staging / "payload.bin").write_bytes(b"payload")
        final = uploads / "file2"

        async def failing_write(query, _params=None):
            if query.startswith("INSERT"):
                raise RuntimeError("database write failed")

        cursor = ScriptedCursor()
        cursor.execute = failing_write
        connection = use_pool(monkeypatch, cursor).connection
        monkeypatch.setattr(us, "UPLOADS_DIR", uploads)
        monkeypatch.setattr(us, "STAGING_DIR", staging_root)

        with pytest.raises(us.HTTPException) as refused:
            asyncio.run(
                us.commit_staged_upload(
                    staging,
                    final,
                    "file2",
                    "payload.bin",
                    "application/octet-stream",
                    7,
                    "hash",
                    "203.0.113.1",
                    5,
                    hashlib.sha256(b"payload").hexdigest(),
                )
            )

        assert refused.value.status_code == 503
        assert connection.events == ["begin", "rollback"]
        assert not staging.exists()
        assert not final.exists()


class TestUploadIdentity:
    """Uploads need a token PHP minted; bans and caps follow the client's throttle key."""

    POLICY = [
        ("recaptcha_token_lifetime", "120"),
        ("recaptcha_max_files_per_session_guest", "5"),
        ("recaptcha_max_files_per_session_auth", "0"),
    ]

    def _run(self, monkeypatch, token, ip, token_row=(None, "2001:db8:1:2::1", None)):
        cursor = ScriptedCursor(
            [("FROM `fh_upload_tokens`", token_row)], [("FROM `fh_settings`", self.POLICY)],
        )
        use_pool(monkeypatch, cursor)
        return asyncio.run(us.authorize_upload_identity(token, ip)), cursor

    def test_an_upload_without_a_token_is_refused_even_with_the_captcha_off(self, monkeypatch):
        # Each fresh address of a /64 used to get its own implicit guest session here.
        async def unreachable(*_args, **_kwargs):
            raise AssertionError("a token-less upload must not reach the database")

        monkeypatch.setattr(us, "require_storage_ready", unreachable)

        assert asyncio.run(us.authorize_upload_identity(None, "2001:db8:1:2::77")) == (
            False, None, None,
        )
        assert asyncio.run(us.authorize_upload_identity("", "198.51.100.4")) == (False, None, None)

    @pytest.mark.parametrize("issued, used, valid", [
        ("2001:db8:1:2::1", "2001:db8:1:2:aaaa::9", True), ("2001:db8:1:2::1", "2001:db8:1:3::1", False),
        ("198.51.100.4", "198.51.100.4", True), ("198.51.100.4", "198.51.100.5", False),
        ("198.51.100.4", "::ffff:198.51.100.4", True),
    ])
    def test_a_token_opens_the_session_in_the_network_it_was_issued_to(self, monkeypatch, issued, used, valid):
        (allowed, user_id, reservation), cursor = self._run(monkeypatch, "c" * 64, used, token_row=(None, issued, None))

        assert (allowed, user_id) == (valid, None)
        assert reservation == ({"token": "c" * 64, "default_limit": 5, "drop_box": None} if valid else None)
        assert not any("INSERT INTO" in query for query, _ in cursor.queries)

    def test_an_unknown_token_is_never_downgraded_to_a_guest_session(self, monkeypatch):
        (allowed, _user, reservation), _cursor = self._run(
            monkeypatch, "d" * 64, "198.51.100.4", token_row=None
        )

        assert allowed is False and reservation is None

    def test_a_ban_covers_the_whole_network(self, monkeypatch):
        cursor = ScriptedCursor([("FROM `fh_blacklists`", (1,))])
        monkeypatch.setattr(us, "db_config_cache", {"prefix": "fh_"})

        with pytest.raises(us.HTTPException) as refused:
            asyncio.run(us.enforce_ip_allowed(OneConnectionPool(cursor), "2001:db8:1:2::9"))

        assert refused.value.status_code == 403
        assert cursor.queries[0][1][:2] == ("2001:db8:1:2::9", "2001:db8:1:2::/64")


class TestUploadSessionCap:
    """The cap is the group's when it sets one, else the flat setting; 0 means no cap."""

    def _reserve(self, monkeypatch, default_limit, group_limit, rowcount=1):
        cursor = ScriptedCursor()
        cursor.rowcount = rowcount
        use_pool(monkeypatch, cursor)
        reservation = {"token": "c" * 64, "default_limit": default_limit}
        result = asyncio.run(
            us.reserve_upload_slot(reservation, {"max_files_per_session": group_limit})
        )
        return result, cursor.queries[-1]

    def test_group_zero_and_flat_zero_means_no_cap(self, monkeypatch):
        result, (query, params) = self._reserve(monkeypatch, 0, 0)

        assert result is True
        assert "`files_count` < %s" not in query
        assert params == ("c" * 64,)

    def test_the_flat_setting_applies_when_the_group_sets_none(self, monkeypatch):
        _result, (query, params) = self._reserve(monkeypatch, 3, 0)

        assert "`files_count` < %s" in query and params[-1] == 3

    def test_the_group_cap_wins_over_the_flat_setting(self, monkeypatch):
        _result, (_query, params) = self._reserve(monkeypatch, 3, 5)

        assert params[-1] == 5

    def test_a_full_session_answers_429(self, monkeypatch):
        with pytest.raises(us.HTTPException) as full:
            self._reserve(monkeypatch, 5, 0, rowcount=0)

        assert full.value.status_code == 429
