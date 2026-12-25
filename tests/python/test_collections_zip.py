import asyncio
import hashlib
import io
import json
import re
import socket
import time
import zipfile
from pathlib import Path

import pytest
import upload_server as us
from fakes import USER_GROUPS, ScriptedCursor, answering, http_request, nothing, use_pool


class TestSafeArcname:
    def test_strips_path_and_control_chars(self):
        seen = {}
        assert us._safe_arcname("../../etc/passwd", seen) == "passwd"
        assert us._safe_arcname("C:\\Windows\\evil.exe", seen) == "evil.exe"

    def test_empty_becomes_file(self):
        assert us._safe_arcname("", {}) == "file"
        assert us._safe_arcname("...", {}) == "file"

    def test_deduplicates_collisions(self):
        seen = {}
        a = us._safe_arcname("doc.pdf", seen)
        b = us._safe_arcname("doc.pdf", seen)
        c = us._safe_arcname("doc.pdf", seen)
        assert a == "doc.pdf"
        assert b == "doc (1).pdf"
        assert c == "doc (2).pdf"


class TestThrottledZip:
    def test_sync_zip_generator_is_consumed_asynchronously(self, tmp_path):
        source = tmp_path / "payload.txt"
        source.write_bytes(b"zip payload")

        async def collect():
            chunks = []
            stream = us._zip_stream([(source, "payload.txt")])
            async for chunk in us._throttled_sync_iterator(stream, 100 * 1024 * 1024):
                chunks.append(chunk)
            return b"".join(chunks)

        archive = asyncio.run(collect())
        with zipfile.ZipFile(io.BytesIO(archive)) as zf:
            assert zf.namelist() == ["payload.txt"]
            assert zf.read("payload.txt") == b"zip payload"


class TestCollectionMemberAuthorization:
    def test_signed_member_allow_list_round_trips_and_rejects_tampering(self):
        collection_id = "collection1"
        secret = "stored-delete-token-hash"
        payload = json.dumps(
            {"e": int(time.time()) + 60, "i": ["file1"]},
            separators=(",", ":"),
        ).encode()
        encoded = us.base64.urlsafe_b64encode(payload).decode().rstrip("=")
        mac = us.hmac.new(
            secret.encode(),
            f"{collection_id}|{encoded}".encode(),
            hashlib.sha256,
        ).hexdigest()

        assert us._collection_member_token_ids(
            collection_id, f"{encoded}.{mac}", secret
        ) == {"file1"}
        tampered_last = "0" if mac[-1] != "0" else "1"
        assert us._collection_member_token_ids(
            collection_id, f"{encoded}.{mac[:-1]}{tampered_last}", secret
        ) is None

    @pytest.mark.parametrize("policy, collection_password, known, expected", [
        ("remember_access", False, "hash", ["file1", "file2"]),
        ("remember_access", False, "older hash", ["file2"]),
        ("remember_access", False, None, ["file2"]),
        ("prompt_skip", True, "hash", ["file1", "file2"]),
        ("prompt_skip", True, "older hash", ["file2"]),
        ("prompt_skip", False, "hash", ["file2"]),
        ("require_collection_password", True, "hash", ["file1", "file2"]),
        ("require_collection_password", True, None, ["file2"]),
    ])
    def test_trust_covers_only_the_password_proved_while_adding(self, policy, collection_password, known, expected):
        mark = hashlib.sha256(known.encode()).hexdigest() if known else None
        rows = [
            ("file1", "secret.jpg", 123, "hash", None, None, 0, 0, None, None, mark, None),
            ("file2", "public.txt", 45, None, None, None, 0, 0, None, None, None, None),
        ]

        def members(allowed):
            cursor = ScriptedCursor(all_answers=[("FROM `fh_collection_files`", rows)])
            found = asyncio.run(us._authorize_collection_members(
                cursor, "fh_", "collection1", collection_password, policy, allowed,
            ))
            return [member.id for member in found]

        assert members(set()) == expected
        assert members({"file1"}) == ["file1", "file2"], "the file's own password always opens it"
        if expected == ["file2"]:
            with pytest.raises(us.HTTPException) as refused:
                members(None)
            assert refused.value.status_code == 403


class TestCollectionTagsFromTheQueryString:
    """`v`, `t` and `m` come straight from the URL; none of them may turn into a 500."""

    FUTURE = int(time.time()) + 3600

    @pytest.mark.parametrize("mac", ["é", "é" * 64, "A" * 64, "g" * 64, "a" * 63, ""])
    def test_a_malformed_mac_is_simply_not_valid(self, mac):
        assert us._collection_viewer_id("abc", f"1.{self.FUTURE}.{mac}", "h") is None
        assert us._collection_token_ok("abc", f"{self.FUTURE}.{mac}", "h") is False
        assert us._collection_member_token_ids("abc", f"e30.{mac}", "h") is None

    def test_a_correct_tag_still_identifies_the_viewer(self):
        mac = us.hmac.new(b"h", f"7|abc|{self.FUTURE}".encode(), hashlib.sha256).hexdigest()
        assert us._collection_viewer_id("abc", f"7.{self.FUTURE}.{mac}", "h") == 7

    @staticmethod
    def _guest_one_time_collection(monkeypatch, tmp_path):
        payload = tmp_path / "member.txt"
        payload.write_bytes(b"hello")
        cursor = ScriptedCursor(
            answers=[
                ("GET_LOCK", (1,)),
                ("COUNT(", (0,)),
                ("FROM `fh_download_tokens` WHERE `token`", ("c1", None, "203.0.113.9", time.time(), 0)),  # a guest's `dt`
                ("FROM `fh_collections` WHERE `id`",
                 ("Holiday", None, None, None, 0, 1, None, None, "hash", 9)),
            ],
            all_answers=[
                ("FROM `fh_collection_files`",
                 [("file1", "member.txt", 5, None, None, None, 0, 0, None, None, None, None)]),
            ],
        )
        use_pool(monkeypatch, cursor)
        monkeypatch.setattr(us, "update_settings", nothing)
        monkeypatch.setattr(us, "resolve_storage_file", answering(payload))
        monkeypatch.setitem(us.settings_cache, "groups", USER_GROUPS)
        monkeypatch.setitem(us.settings_cache, "default_group_id", 1)
        monkeypatch.setitem(us.settings_cache, "collection_counts_files", False)
        return cursor

    def test_a_crafted_viewer_tag_cannot_strand_a_committed_reservation(self, monkeypatch, tmp_path):
        # The audit's probe: guest token, one-time collection, non-ASCII MAC in `v`.
        cursor = self._guest_one_time_collection(monkeypatch, tmp_path)
        request = http_request("/collection", b"id=c1&dt=x")

        response = asyncio.run(us.download_collection(
            "c1", request, us.BackgroundTasks(), dt="x", v=f"1.{self.FUTURE}.é"
        ))

        assert response.status_code == 200
        assert any(query.strip() == "COMMIT" for query, _ in cursor.queries)
        context = request.scope["filehost.traffic"]
        assert re.fullmatch(r"[a-f0-9]{32}", context["reservation_id"])
        assert context["completion"]["viewer_id"] is None

    def test_an_unnamed_collection_downloads_as_collection_zip(self, monkeypatch, tmp_path):
        cursor = self._guest_one_time_collection(monkeypatch, tmp_path)
        cursor.answers.insert(0, (
            "FROM `fh_collections` WHERE `id`",
            (None, None, None, None, 0, 0, None, None, "hash", 9),
        ))

        response = asyncio.run(us.download_collection(
            "c1", http_request("/collection", b"id=c1&dt=x"), us.BackgroundTasks(), dt="x"
        ))

        disposition = response.headers["content-disposition"]
        assert 'filename="collection.zip"' in disposition
        assert "filename*=UTF-8''collection.zip" in disposition

    def test_a_failure_after_the_commit_still_hands_the_reservation_over(self, monkeypatch, tmp_path):
        self._guest_one_time_collection(monkeypatch, tmp_path)

        def broken_log(_message):
            raise RuntimeError("stdout is gone")

        monkeypatch.setattr(us, "info_log", broken_log)
        request = http_request("/collection", b"id=c1&dt=x")

        with pytest.raises(RuntimeError):
            asyncio.run(us.download_collection("c1", request, us.BackgroundTasks(), dt="x"))

        # The accounting middleware finds it and releases it instead of the reaper, minutes later.
        assert re.fullmatch(r"[a-f0-9]{32}", request.scope["filehost.traffic"]["reservation_id"])


class TestAbandonedZipClosesItsMember:
    """Real uvicorn and the real /collection handler; the visitor leaves mid-archive."""

    def test_the_member_file_is_closed_as_soon_as_the_visitor_leaves(self, monkeypatch, tmp_path):
        import uvicorn

        member = tmp_path / "member.bin"
        member.write_bytes(b"Z" * (16 * 1024 * 1024))
        cursor = ScriptedCursor(
            answers=[
                ("GET_LOCK", (1,)),
                ("COUNT(", (0,)),
                ("FROM `fh_download_tokens` WHERE `token`", ("c1", None, "127.0.0.1", time.time(), 0)),
                ("FROM `fh_collections` WHERE `id`",
                 ("Holiday", None, None, None, 0, 0, None, None, "hash", 9)),
            ],
            all_answers=[
                ("FROM `fh_collection_files`",
                 [("file1", "member.bin", member.stat().st_size, None, None, None, 0, 0, None, None, None, None)]),
            ],
        )
        use_pool(monkeypatch, cursor)
        opened, finalised = [], []
        real_open = open

        def tracking_open(path, *args, **kwargs):
            handle = real_open(path, *args, **kwargs)
            if Path(path) == member:
                opened.append(handle)
            return handle

        async def not_killed(_active_id):
            await asyncio.sleep(0.002)
            return False

        async def finalize(_context, state, sent):
            finalised.append((state, sent))

        for name, value in (
            ("update_settings", nothing), ("resolve_storage_file", answering(member)),
            ("mark_download_reservation_started", nothing), ("heartbeat_download", nothing),
            ("download_was_killed", not_killed), ("log_traffic", nothing),
            ("register_download_end", nothing), ("_finalize_download_context", finalize),
        ):
            monkeypatch.setattr(us, name, value)
        monkeypatch.setattr(us, "open", tracking_open, raising=False)
        # Throttled, so the archive is still being written when the visitor leaves.
        monkeypatch.setitem(us.settings_cache, "groups", {
            1: USER_GROUPS[1], 2: {**USER_GROUPS[2], "limit_download": 2 * 1024 * 1024},
        })
        monkeypatch.setitem(us.settings_cache, "default_group_id", 1)
        monkeypatch.setitem(us.settings_cache, "collection_counts_files", False)

        def visitor(port):
            sock = socket.create_connection(("127.0.0.1", port), timeout=20)
            sock.sendall(b"GET /collection?id=c1&dt=x HTTP/1.1\r\nHost: files\r\n\r\n")
            got = 0
            while got < 1_500_000:
                chunk = sock.recv(65536)
                if not chunk:
                    break
                got += len(chunk)
            sock.close()  # gives up mid-archive
            return got

        async def scenario():
            listener = socket.socket()
            listener.bind(("127.0.0.1", 0))
            port = listener.getsockname()[1]
            server = uvicorn.Server(uvicorn.Config(
                us.app, log_level="warning", access_log=False, lifespan="off",
            ))
            task = asyncio.create_task(server.serve(sockets=[listener]))
            for _ in range(500):
                if server.started:
                    break
                await asyncio.sleep(0.02)
            assert server.started, "uvicorn did not start"
            try:
                got = await asyncio.to_thread(visitor, port)
                left_at = time.monotonic()
                for _ in range(100):  # bounded: two seconds at most
                    if opened and opened[0].closed:
                        break
                    await asyncio.sleep(0.02)
                closed_after = time.monotonic() - left_at
            finally:
                server.should_exit = True
                await task
            return got, closed_after

        got, closed_after = asyncio.run(scenario())

        assert got >= 1_500_000
        assert opened, "the member was never opened"
        assert opened[0].closed, "the member file stayed open after the visitor left"
        assert closed_after < 1.0
        assert finalised and finalised[0][0] == "released"


class TestZip64Members:
    def test_member_over_the_zip64_limit_streams_into_a_valid_archive(self, monkeypatch, tmp_path):
        # The real limit is 2 GiB; lowering it reproduces the same code path with 3 MiB.
        monkeypatch.setattr(us.zipfile, "ZIP64_LIMIT", 1024 * 1024)
        big = tmp_path / "big.bin"
        big.write_bytes(b"B" * (3 * 1024 * 1024))
        small = tmp_path / "small.txt"
        small.write_bytes(b"small")

        archive = b"".join(us._zip_stream([(big, "big.bin"), (small, "small.txt")]))

        with zipfile.ZipFile(io.BytesIO(archive)) as zf:
            assert zf.namelist() == ["big.bin", "small.txt"]
            assert zf.read("big.bin") == big.read_bytes()
            assert zf.read("small.txt") == b"small"
            assert zf.testzip() is None
