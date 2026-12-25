import asyncio
import re
import socket
import time

import pytest
import upload_server as us
from fakes import (
    USER_GROUPS,
    RowcountCursor,
    ScriptedCursor,
    answering,
    http_request,
    nothing,
    use_pool,
)



class TestTrafficLogging:
    def test_existing_cursor_does_not_acquire_another_connection(self, monkeypatch):
        async def forbidden_pool_acquire():
            raise AssertionError("log_traffic attempted a nested pool acquire")

        cursor = ScriptedCursor()
        monkeypatch.setattr(us, "get_db_pool", forbidden_pool_acquire)
        monkeypatch.setattr(us, "db_config_cache", {"prefix": "fh_"})

        asyncio.run(
            us.log_traffic(
                "127.0.0.1",
                123,
                "upload",
                "file-id",
                7,
                cursor=cursor,
            )
        )

        assert len(cursor.queries) == 1
        query, params = cursor.queries[0]
        assert "`fh_traffic_logs`" in query
        assert params[:5] == ("127.0.0.1", 123, "upload", "file-id", 7)


class TestDownloadReservationLifecycle:
    def test_transfer_quota_reserves_requested_bytes_atomically(self):
        cursor = ScriptedCursor([("FOR UPDATE", (400, 100))])
        reservation = asyncio.run(
            us._reserve_transfer_quota_with_cursor(
                cursor,
                "fh_",
                7,
                "203.0.113.20",
                {
                    "transfer_quota_bytes": 1000,
                    "transfer_quota_period": "week",
                },
                500,
            )
        )

        assert reservation["subject_type"] == "user"
        assert reservation["subject_key"] == "7"
        assert reservation["reserved_bytes"] == 500
        assert any(
            "`reserved_bytes` = `reserved_bytes` + %s" in query
            for query, _params in cursor.queries
        )

    def test_transfer_quota_rejects_before_reservation_when_total_would_exceed(self):
        with pytest.raises(us.HTTPException) as refused:
            asyncio.run(
                us._reserve_transfer_quota_with_cursor(
                    ScriptedCursor([("FOR UPDATE", (700, 200))]),
                    "fh_",
                    None,
                    "203.0.113.20",
                    {
                        "transfer_quota_bytes": 1000,
                        "transfer_quota_period": "week",
                    },
                    101,
                )
            )

        assert refused.value.status_code == 429

    def test_reservation_claims_token_and_persists_explicit_effects(
        self, monkeypatch
    ):
        cursor = ScriptedCursor()
        monkeypatch.setattr(us.secrets, "token_hex", lambda _size: "e" * 32)

        reservation_id = asyncio.run(
            us._create_download_reservation_with_cursor(
                cursor,
                "fh_",
                "file",
                "file1",
                "a" * 64,
                9,
                7,
                "203.0.113.20",
                [
                    ("counter", "file", "file1"),
                    ("one_time", "file", "file1"),
                ],
            )
        )

        assert reservation_id == "e" * 32
        queries = [query for query, _params in cursor.queries]
        assert any(
            "UPDATE `fh_download_tokens`" in query
            and "`reservation_id`" in query
            for query in queries
        )
        assert any(
            "UPDATE `fh_files` SET `consume_reservation_id`" in query
            for query in queries
        )
        effect_inserts = [
            params
            for query, params in cursor.queries
            if "INSERT INTO `fh_download_reservation_effects`" in query
        ]
        assert len(effect_inserts) == 2
        assert {params[1] for params in effect_inserts} == {"counter", "one_time"}

    def test_unstarted_release_only_returns_owned_unapplied_claims(self):
        cursor = ScriptedCursor(all_answers=[("`effect_type` = 'one_time'", [("file", "file1")])])
        asyncio.run(
            us._release_unstarted_download_effects(
                cursor,
                "fh_",
                "f" * 32,
            )
        )

        queries = [query for query, _params in cursor.queries]
        assert any(
            "`consume_reservation_id` = %s" in query
            and "`consumed_at` IS NULL" in query
            for query in queries
        )
        assert any(
            "UPDATE `fh_download_tokens`" in query
            and "`used_at` IS NULL" in query
            for query in queries
        )

    def test_successful_stream_moves_started_to_completed_with_actual_bytes(
        self, monkeypatch
    ):
        events = []

        async def mark(reservation_id):
            events.append(("started", reservation_id))

        async def heartbeat(active_id, reservation_id, bytes_sent):
            events.append(("heartbeat", active_id, reservation_id, bytes_sent))
            return True

        async def finish(reservation_id, state, size, _delivered):
            events.append(("finished", reservation_id, state, size))

        async def traffic(*args, **kwargs):
            events.append(("traffic", args[1]))

        async def app(scope, receive, send):
            scope["filehost.traffic"] = {
                "ip": "203.0.113.10",
                "file_id": "file1",
                "user_id": 7,
                "active_id": 4,
                "reservation_id": "a" * 32,
            }
            await send({"type": "http.response.start", "status": 200, "headers": []})
            await send({"type": "http.response.body", "body": b"abc", "more_body": True})
            await send({"type": "http.response.body", "body": b"def", "more_body": False})

        async def receive():
            return {"type": "http.request"}

        async def send(_message):
            return None

        monkeypatch.setattr(us, "mark_download_reservation_started", mark)
        monkeypatch.setattr(us, "heartbeat_download", heartbeat)
        monkeypatch.setattr(us, "finish_download_reservation", finish)
        monkeypatch.setattr(us, "log_traffic", traffic)

        middleware = us.ActualTransferAccountingMiddleware(app)
        asyncio.run(middleware({"type": "http"}, receive, send))

        assert events.count(("started", "a" * 32)) == 1
        assert ("finished", "a" * 32, "completed", 6) in events
        assert ("traffic", 6) in events

    def test_completion_side_effects_run_only_after_durable_transition(
        self, monkeypatch
    ):
        events = []

        async def no_op(*args, **kwargs):
            return None

        async def finish(_reservation_id, state, _size, _delivered):
            events.append(("finish", state))
            return state == "completed"

        async def notify(file_id, viewer_id, owner_id, name):
            events.append(("notify", file_id, viewer_id, owner_id, name))

        async def webhook(owner_id, event, payload):
            events.append(("webhook", owner_id, event, payload["file"]["id"]))

        async def app(scope, receive, send):
            scope["filehost.traffic"] = {
                "ip": "203.0.113.15",
                "file_id": "file-complete",
                "active_id": 9,
                "reservation_id": "f" * 32,
                "completion": {
                    "kind": "file",
                    "resource_id": "file-complete",
                    "viewer_id": 3,
                    "owner_id": 7,
                    "name": "complete.bin",
                    "mime": "application/octet-stream",
                    "size": 4,
                },
            }
            await send({"type": "http.response.start", "status": 200, "headers": []})
            await send(
                {"type": "http.response.body", "body": b"done", "more_body": False}
            )

        monkeypatch.setattr(us, "mark_download_reservation_started", no_op)
        monkeypatch.setattr(us, "heartbeat_download", no_op)
        monkeypatch.setattr(us, "finish_download_reservation", finish)
        monkeypatch.setattr(us, "log_traffic", no_op)
        monkeypatch.setattr(us, "notify_file_download", notify)
        monkeypatch.setattr(us, "enqueue_webhook_event", webhook)
        previous_metric = us.METRICS["downloads"]

        middleware = us.ActualTransferAccountingMiddleware(app)
        asyncio.run(middleware({"type": "http"}, no_op, no_op))

        assert events == [
            ("finish", "completed"),
            ("notify", "file-complete", 3, 7, "complete.bin"),
            ("webhook", 7, "download", "file-complete"),
        ]
        assert us.METRICS["downloads"] == previous_metric + 1

    def test_interrupted_stream_is_released_not_completed(self, monkeypatch):
        events = []

        async def no_op(*args, **kwargs):
            return None

        async def finish(reservation_id, state, size, _delivered):
            events.append((reservation_id, state, size))

        async def app(scope, receive, send):
            scope["filehost.traffic"] = {
                "ip": "203.0.113.11",
                "file_id": "file2",
                "active_id": 5,
                "reservation_id": "b" * 32,
            }
            await send({"type": "http.response.start", "status": 200, "headers": []})
            await send({"type": "http.response.body", "body": b"partial", "more_body": True})
            raise RuntimeError("client disconnected")

        async def receive():
            return {"type": "http.request"}

        async def send(_message):
            return None

        monkeypatch.setattr(us, "mark_download_reservation_started", no_op)
        monkeypatch.setattr(us, "heartbeat_download", no_op)
        monkeypatch.setattr(us, "finish_download_reservation", finish)
        monkeypatch.setattr(us, "log_traffic", no_op)

        middleware = us.ActualTransferAccountingMiddleware(app)
        with pytest.raises(RuntimeError, match="^client disconnected$"):
            asyncio.run(middleware({"type": "http"}, receive, send))

        assert events == [("b" * 32, "released", 7)]

    def test_socket_failure_before_first_body_releases_zero_bytes(self, monkeypatch):
        events = []

        async def no_op(*args, **kwargs):
            return None

        async def mark(_reservation_id):
            raise AssertionError("a body rejected by send must not mark the reservation started")

        async def finish(reservation_id, state, size, _delivered):
            events.append((reservation_id, state, size))

        async def app(scope, receive, send):
            scope["filehost.traffic"] = {
                "ip": "203.0.113.14",
                "file_id": "file-prebody",
                "active_id": 8,
                "reservation_id": "e" * 32,
            }
            await send({"type": "http.response.start", "status": 200, "headers": []})
            await send(
                {"type": "http.response.body", "body": b"first", "more_body": True}
            )

        async def send(message):
            if message["type"] == "http.response.body":
                raise ConnectionResetError("socket closed before body")

        monkeypatch.setattr(us, "mark_download_reservation_started", mark)
        monkeypatch.setattr(us, "heartbeat_download", no_op)
        monkeypatch.setattr(us, "finish_download_reservation", finish)
        monkeypatch.setattr(us, "log_traffic", no_op)

        middleware = us.ActualTransferAccountingMiddleware(app)
        with pytest.raises(ConnectionResetError):
            asyncio.run(middleware({"type": "http"}, no_op, send))

        assert events == [("e" * 32, "released", 0)]

    def test_short_body_is_released_even_when_application_returns_normally(
        self, monkeypatch
    ):
        events = []

        async def no_op(*args, **kwargs):
            return None

        async def finish(reservation_id, state, size, _delivered):
            events.append((reservation_id, state, size))

        async def app(scope, receive, send):
            scope["filehost.traffic"] = {
                "ip": "203.0.113.12",
                "file_id": "file3",
                "active_id": 6,
                "reservation_id": "c" * 32,
            }
            await send(
                {
                    "type": "http.response.start",
                    "status": 200,
                    "headers": [(b"content-length", b"10")],
                }
            )
            await send(
                {"type": "http.response.body", "body": b"partial", "more_body": False}
            )

        monkeypatch.setattr(us, "mark_download_reservation_started", no_op)
        monkeypatch.setattr(us, "heartbeat_download", no_op)
        monkeypatch.setattr(us, "finish_download_reservation", finish)
        monkeypatch.setattr(us, "log_traffic", no_op)

        middleware = us.ActualTransferAccountingMiddleware(app)
        asyncio.run(
            middleware(
                {"type": "http"},
                lambda: None,
                lambda _message: no_op(),
            )
        )

        assert events == [("c" * 32, "released", 7)]

    def test_complete_range_counts_as_completed_representation(self, monkeypatch):
        events = []

        async def no_op(*args, **kwargs):
            return None

        async def finish(reservation_id, state, size, _delivered):
            events.append((reservation_id, state, size))

        async def app(scope, receive, send):
            scope["filehost.traffic"] = {
                "ip": "203.0.113.13",
                "file_id": "file4",
                "active_id": 7,
                "reservation_id": "d" * 32,
            }
            await send(
                {
                    "type": "http.response.start",
                    "status": 206,
                    "headers": [(b"content-length", b"3")],
                }
            )
            await send(
                {"type": "http.response.body", "body": b"xyz", "more_body": False}
            )

        monkeypatch.setattr(us, "mark_download_reservation_started", no_op)
        monkeypatch.setattr(us, "heartbeat_download", no_op)
        monkeypatch.setattr(us, "finish_download_reservation", finish)
        monkeypatch.setattr(us, "log_traffic", no_op)

        middleware = us.ActualTransferAccountingMiddleware(app)
        asyncio.run(
            middleware(
                {"type": "http"},
                lambda: None,
                lambda _message: no_op(),
            )
        )

        assert events == [("d" * 32, "completed", 3)]

    @staticmethod
    def _record_finalisation(monkeypatch, events):
        async def no_op(*args, **kwargs):
            return None

        async def finish(reservation_id, state, size, _delivered):
            events.append((reservation_id, state, size))

        monkeypatch.setattr(us, "mark_download_reservation_started", no_op)
        monkeypatch.setattr(us, "heartbeat_download", no_op)
        monkeypatch.setattr(us, "finish_download_reservation", finish)
        monkeypatch.setattr(us, "log_traffic", no_op)
        return no_op

    def test_every_promised_byte_sent_counts_even_without_the_closing_message(
        self, monkeypatch
    ):
        # Apache proxies these routes without persistent connections and hangs up as soon as
        # Content-Length is satisfied; the disconnect cancels the stream before its closing
        # empty message. The download is still complete.
        events = []
        no_op = self._record_finalisation(monkeypatch, events)

        async def app(scope, receive, send):
            scope["filehost.traffic"] = {
                "ip": "203.0.113.16", "file_id": "file5", "active_id": 8,
                "reservation_id": "a" * 32,
            }
            await send({"type": "http.response.start", "status": 200,
                        "headers": [(b"content-length", b"6")]})
            await send({"type": "http.response.body", "body": b"abc", "more_body": True})
            await send({"type": "http.response.body", "body": b"def", "more_body": True})
            # ... and the stream is cancelled here, as StreamingResponse is on disconnect.

        asyncio.run(us.ActualTransferAccountingMiddleware(app)(
            {"type": "http"}, no_op, lambda _message: no_op()
        ))

        assert events == [("a" * 32, "completed", 6)]

    def test_a_disconnect_raised_after_the_last_byte_still_counts(self, monkeypatch):
        events = []
        no_op = self._record_finalisation(monkeypatch, events)

        async def app(scope, receive, send):
            scope["filehost.traffic"] = {
                "ip": "203.0.113.17", "file_id": "file6", "active_id": 9,
                "reservation_id": "b" * 32,
            }
            await send({"type": "http.response.start", "status": 200,
                        "headers": [(b"content-length", b"3")]})
            await send({"type": "http.response.body", "body": b"xyz", "more_body": True})
            await send({"type": "http.response.body", "body": b"", "more_body": False})

        async def send(message):
            if message["type"] == "http.response.body" and not message.get("more_body"):
                raise OSError("peer closed after reading Content-Length bytes")

        try:
            asyncio.run(us.ActualTransferAccountingMiddleware(app)({"type": "http"}, no_op, send))
        except OSError:
            pass

        assert events == [("b" * 32, "completed", 3)]

    def test_chunked_body_without_its_terminating_message_is_not_complete(self, monkeypatch):
        # No Content-Length (the collection ZIP): only the closing message ends the body.
        events = []
        no_op = self._record_finalisation(monkeypatch, events)

        async def app(scope, receive, send):
            scope["filehost.traffic"] = {
                "ip": "203.0.113.18", "file_id": None, "active_id": 10,
                "reservation_id": "c" * 32,
            }
            await send({"type": "http.response.start", "status": 200, "headers": []})
            await send({"type": "http.response.body", "body": b"zip-part", "more_body": True})

        asyncio.run(us.ActualTransferAccountingMiddleware(app)(
            {"type": "http"}, no_op, lambda _message: no_op()
        ))

        assert events == [("c" * 32, "released", 8)]


class TestDownloadRanges:
    def test_the_kill_check_is_a_single_read(self, monkeypatch):
        cursor = ScriptedCursor([("FROM `fh_active_downloads`", (1,))])

        use_pool(monkeypatch, cursor)

        assert asyncio.run(us.download_was_killed(7)) is False
        assert len(cursor.queries) == 1
        assert cursor.queries[0][0].startswith("SELECT 1")

        cursor.answers = [("FROM `fh_active_downloads`", None)]  # the row was deleted
        assert asyncio.run(us.download_was_killed(7)) is True

    def test_a_running_stream_writes_nothing_to_check_for_a_kill(self, monkeypatch, tmp_path):
        # 200 concurrent downloads used to commit ~200 heartbeat UPDATEs a second this way.
        source = tmp_path / "slow.bin"
        source.write_bytes(b"s" * 64 * 1024)
        cursor = ScriptedCursor([("FROM `fh_active_downloads`", (1,))])

        use_pool(monkeypatch, cursor)
        monkeypatch.setattr(us, "KILL_CHECK_SECONDS", 0.05)

        async def collect():
            # 64 KiB at 160 KiB/s: about 0.4 s of streaming, with the kill check every 50 ms.
            return b"".join([
                chunk async for chunk in us.throttled_file_reader(source, 160 * 1024, active_id=7)
            ])

        assert asyncio.run(collect()) == source.read_bytes()
        assert not [query for query, _ in cursor.queries if query.lstrip().upper().startswith("UPDATE")]
        assert len(cursor.queries) >= 3

    def test_heartbeat_accepts_an_existing_row_when_timestamp_is_unchanged(self, monkeypatch):
        cursor = ScriptedCursor([("FROM `fh_active_downloads`", (1,))])
        cursor.rowcount = 0
        use_pool(monkeypatch, cursor)

        assert asyncio.run(us.heartbeat_download(7)) is True
        assert len(cursor.queries) == 2
        assert cursor.queries[1][0].startswith("SELECT 1")

    def test_open_and_suffix_ranges(self):
        assert us.parse_single_range_header("bytes=10-", 100) == (10, 99)
        assert us.parse_single_range_header("bytes=-12", 100) == (88, 99)
        assert us.parse_single_range_header("bytes=10-19", 100) == (10, 19)

    def test_multi_range_is_ignored_instead_of_misreported_as_partial(self):
        assert us.parse_single_range_header("bytes=0-1,4-5", 100) is None

    def test_invalid_range_returns_416_with_total_size(self):
        with pytest.raises(us.HTTPException) as refused:
            us.parse_single_range_header("bytes=100-", 100)

        assert refused.value.status_code == 416
        assert refused.value.headers == {"Content-Range": "bytes */100"}

    def test_throttled_reader_seeks_and_stops_at_inclusive_end(self, tmp_path):
        source = tmp_path / "range.bin"
        source.write_bytes(bytes(range(100)))

        async def collect():
            chunks = []
            async for chunk in us.throttled_file_reader(
                source,
                100 * 1024 * 1024,
                start=10,
                end=19,
            ):
                chunks.append(chunk)
            return b"".join(chunks)

        assert asyncio.run(collect()) == bytes(range(10, 20))

    def test_unlimited_reader_is_still_streamed(self, tmp_path):
        source = tmp_path / "unlimited.bin"
        source.write_bytes(b"x" * (1024 * 1024 + 17))

        async def collect():
            return b"".join([
                chunk async for chunk in us.throttled_file_reader(source, 0)
            ])

        assert asyncio.run(collect()) == source.read_bytes()

    def test_admin_kill_stops_unlimited_reader_before_bytes(self, monkeypatch, tmp_path):
        source = tmp_path / "killed.bin"
        source.write_bytes(b"payload")
        state = {"interrupted": False}

        async def killed(_active_id):
            return True

        monkeypatch.setattr(us, "download_was_killed", killed)

        async def collect():
            return b"".join([
                chunk async for chunk in us.throttled_file_reader(
                    source, 0, active_id=7, transfer_state=state
                )
            ])

        assert asyncio.run(collect()) == b""
        assert state["interrupted"] is True


class TestTransferQuotaWindows:
    def test_plan_and_moderator_limits_merge_in_the_users_favour(self):
        plan = {
            "max_file_size_mb": 100,
            "max_files_per_session": 5,
            "storage_quota_mb": 1000,
            "limit_upload": 1024,
            "limit_download": 2048,
            "concurrent_downloads": 2,
            "concurrent_connections_per_file": 1,
            "transfer_quota_bytes": 500,
            "transfer_quota_period": "week",
        }
        moderator = {
            "max_file_size_mb": 250,
            "max_files_per_session": 20,
            "storage_quota_mb": 500,
            "limit_upload": 4096,
            "limit_download": 1024,
            "concurrent_downloads": 4,
            "concurrent_connections_per_file": 3,
            "transfer_quota_bytes": 100,
            "transfer_quota_period": "day",
        }

        merged = us._merge_group_limits(plan, moderator)

        assert merged["max_file_size_mb"] == 250
        assert merged["max_files_per_session"] == 20
        assert merged["storage_quota_mb"] == 1000
        assert merged["limit_upload"] == 4096
        assert merged["limit_download"] == 2048
        assert merged["transfer_quota_bytes"] == 100
        assert merged["transfer_quota_period"] == "day"

    @pytest.mark.parametrize("general, own, staff, expected", [
        (20, 0, 100, 100), (20, 0, 0, 20), (20, 50, 0, 50), (20, 10, 0, 20), (0, 0, 100, 0), (0, 5, 7, 7),
    ])
    def test_zero_files_per_session_means_the_general_number(self, monkeypatch, general, own, staff, expected):
        monkeypatch.setitem(us.settings_cache, "files_per_session", general)

        merged = us._merge_group_limits({"max_files_per_session": own}, {"max_files_per_session": staff})

        assert merged["max_files_per_session"] == expected

    def test_zero_limit_remains_unlimited_when_profiles_are_merged(self):
        merged = us._merge_group_limits(
            {"limit_download": 0, "transfer_quota_bytes": 0},
            {"limit_download": 1024, "transfer_quota_bytes": 500},
        )

        assert merged["limit_download"] == 0
        assert merged["transfer_quota_bytes"] == 0

    def test_week_starts_on_monday_utc(self):
        now = int(time.mktime((2026, 7, 29, 12, 0, 0, 0, 0, 0)))
        start, end = us._quota_period_window("week", now)
        assert end - start == 7 * 86400
        assert time.gmtime(start)[:6] == (2026, 7, 27, 0, 0, 0)


class TestStreamingResponseFinalisation:
    """The contract the download path depends on, asserted against the installed Starlette.

    A streaming download hands its reader to a background task so the generator is finalised
    and its file descriptor released. Starlette classifies a background task with an
    ``iscoroutinefunction()`` check, which is False for an async generator's built-in
    ``aclose`` - handing that in directly would run it in a worker thread and drop the
    coroutine unawaited, leaking a descriptor per download. These tests fail if a dependency
    update ever changes either half of that.
    """

    def test_a_bare_aclose_is_not_recognised_as_an_async_task(self):
        from starlette.background import BackgroundTask

        async def generator():
            yield b"chunk"

        reader = generator()
        assert not BackgroundTask(reader.aclose).is_async
        assert BackgroundTask(us.close_stream_reader, reader).is_async
        asyncio.run(us.close_stream_reader(reader))

    def test_the_background_task_finalises_the_reader_after_the_body(self):
        from starlette.background import BackgroundTask
        from starlette.responses import StreamingResponse

        finalised = []

        async def generator():
            try:
                yield b"first"
                yield b"second"
            finally:
                finalised.append(True)

        reader = generator()
        response = StreamingResponse(
            reader,
            media_type="application/octet-stream",
            background=BackgroundTask(us.close_stream_reader, reader),
        )

        body = bytearray()
        status = []

        async def receive():
            # Starlette watches for a client disconnect while it streams. Returning a message
            # every time would spin that watcher and starve the sender, so this reports the
            # (empty) request once and then waits to be cancelled with the response.
            if not receive.sent:
                receive.sent = True
                return {"type": "http.request", "body": b"", "more_body": False}
            await asyncio.Event().wait()
            raise AssertionError("unreachable")

        receive.sent = False

        async def send(message):
            if message["type"] == "http.response.start":
                status.append(message["status"])
            elif message["type"] == "http.response.body":
                body.extend(message.get("body", b""))

        scope = {
            "type": "http",
            "asgi": {"version": "3.0"},
            "http_version": "1.1",
            "method": "GET",
            "scheme": "http",
            "path": "/",
            "raw_path": b"/",
            "query_string": b"",
            "root_path": "",
            "headers": [],
            "client": ("127.0.0.1", 1234),
            "server": ("127.0.0.1", 8001),
        }
        async def drive():
            await asyncio.wait_for(response(scope, receive, send), timeout=10)

        asyncio.run(drive())

        assert status == [200]
        assert bytes(body) == b"firstsecond"
        assert finalised == [True]


class TestGuestTransferLimits:
    """Where a guest's throttle actually comes from.

    `limit_download_guest` in the settings table looks like the knob and is not: the migration
    that introduced groups copied it into the guest group's `limit_download` once, and the
    download path has read the group row ever since. Writing the setting alone changes nothing,
    which is what silently disabled throttling in the Docker transfer smoke.
    """

    GROUPS = {
        7: {'slug': 'guest', 'limit_download': 131072, 'limit_upload': 0,
            'concurrent_downloads': 2, 'transfer_quota_bytes': 0},
        8: {'slug': 'user', 'limit_download': 999, 'limit_upload': 0,
            'concurrent_downloads': 2, 'transfer_quota_bytes': 0},
    }

    def test_a_guest_resolves_to_the_guest_group_row(self, monkeypatch):
        monkeypatch.setitem(us.settings_cache, 'groups', self.GROUPS)
        # A stale flat setting must not win, in either direction.
        monkeypatch.setitem(us.settings_cache, 'limit_download_guest', 4242)

        limits = asyncio.run(us.get_user_group_limits(None))

        assert limits['slug'] == 'guest'
        assert limits['limit_download'] == 131072

    def test_no_guest_group_is_an_error_not_an_unthrottled_download(self, monkeypatch):
        monkeypatch.setitem(us.settings_cache, 'groups', {8: self.GROUPS[8]})
        monkeypatch.setitem(us.settings_cache, 'limit_download_guest', 131072)

        with pytest.raises(us.HTTPException) as refused:
            asyncio.run(us.get_user_group_limits(None))

        assert refused.value.status_code == 503


class TestFinalizationSurvivesChangedRows:
    """The bytes have left by the time a download is finalized; nothing may undo that."""

    RID = "a" * 32

    def test_a_cap_spent_meanwhile_is_not_an_error_and_still_deletes_after_the_limit(self):
        cursor = RowcountCursor(
            answers=[("SELECT `downloads`, `max_downloads`", (3, 3, "delete"))],
            all_answers=[("`effect_type` = 'counter'", [("file", "f1")])],
            rowcounts=[("`downloads` = `downloads` + 1", 0)],
        )

        deletions = asyncio.run(us._apply_download_counter_effects(cursor, "fh_", self.RID, 1))

        assert deletions == [("file", "f1")]
        assert any("SET `applied_at`" in query for query, _ in cursor.queries)

    def test_a_lost_claim_stops_the_first_byte_but_not_the_finalization(self):
        def cursor():
            return RowcountCursor(
                all_answers=[("`effect_type` = 'one_time'", [("file", "f1")])],
                rowcounts=[("SET `consumed_at`", 0)],
            )

        with pytest.raises(RuntimeError, match="Lost one-time claim"):
            asyncio.run(us._apply_download_start_effects(cursor(), "fh_", self.RID, 1))
        asyncio.run(us._apply_download_start_effects(cursor(), "fh_", self.RID, 1, strict=False))

    def test_a_completion_that_cannot_be_counted_is_settled_as_released(self, monkeypatch):
        calls = []

        async def finish(reservation_id, state, sent, _delivered):
            calls.append((reservation_id, state, sent))
            if state == "completed":
                raise RuntimeError("Download counter cap changed")
            return True

        async def must_not_run(_context):
            raise AssertionError("an uncounted download has no completion side effects")

        monkeypatch.setattr(us, "finish_download_reservation", finish)
        monkeypatch.setattr(us, "_emit_completed_download_side_effects", must_not_run)

        asyncio.run(us._finalize_download_context({"reservation_id": self.RID}, "completed", 1234))

        assert calls == [(self.RID, "completed", 1234), (self.RID, "released", 1234)]

    def test_one_poisoned_reservation_does_not_stop_the_reaper(self, monkeypatch):
        poisoned, healthy = "p" * 32, "q" * 32
        cursor = ScriptedCursor(all_answers=[("ORDER BY `lease_until`", [(poisoned, 10), (healthy, 0)])])
        use_pool(monkeypatch, cursor)
        finished, forced = [], []

        async def finish(reservation_id, state, sent, require_expired=False):
            if reservation_id == poisoned:
                raise RuntimeError("Lost reserved download token")
            finished.append(reservation_id)
            return True

        async def force(reservation_id, sent):
            forced.append((reservation_id, sent))
            return True

        monkeypatch.setattr(us, "finish_download_reservation", finish)
        monkeypatch.setattr(us, "_force_release_download_reservation", force)
        monkeypatch.setattr(us, "_reaper_failures", {})

        for tick in range(1, us.REAPER_FORCE_RELEASE_AFTER):
            assert asyncio.run(us.reap_expired_download_reservations()) == 1
            assert us._reaper_failures == {poisoned: tick} and forced == []
        assert asyncio.run(us.reap_expired_download_reservations()) == 2

        assert finished == [healthy] * us.REAPER_FORCE_RELEASE_AFTER
        assert forced == [(poisoned, 10)]
        assert us._reaper_failures == {}

    def test_a_force_release_settles_claims_allowance_and_the_live_row(self, monkeypatch):
        cursor = RowcountCursor(
            answers=[("FROM `fh_download_reservations`",
                      ("reserved", 9, "ip", "203.0.113.9", "week", 1760000000, 5000, 4096))],
            all_answers=[("`effect_type` = 'one_time'", [("file", "f1")])],
        )
        use_pool(monkeypatch, cursor)

        assert asyncio.run(us._force_release_download_reservation(self.RID, 0)) is True

        claim = next((q, p) for q, p in cursor.queries if q.startswith("UPDATE `fh_files`"))
        assert "`consumed_at` = %s" in claim[0], "bytes had left, so the one-time claim is consumed"
        assert claim[1][1:] == ("f1", self.RID)
        assert any(q.startswith("UPDATE `fh_download_tokens` SET `used` = 1") for q, _ in cursor.queries)
        quota = next(p for q, p in cursor.queries if "UPDATE `fh_transfer_quota_usage`" in q)
        assert quota[:2] == (5000, 4096)
        final = next(p for q, p in cursor.queries if "UPDATE `fh_download_reservations` SET `state`" in q)
        assert final[0] == 4096
        assert ("DELETE FROM `fh_active_downloads` WHERE `id` = %s", (9,)) in cursor.queries


class TestDownloadUsesOneConnection:
    """A signed-in download used to hold one pooled connection while asking for a second;
    twenty of them at once deadlocked the whole pool."""

    def test_group_lookup_runs_on_the_callers_cursor(self, monkeypatch):
        async def forbidden():
            raise AssertionError("nested pool acquire")

        monkeypatch.setattr(us, "get_db_pool", forbidden)
        monkeypatch.setattr(us, "db_config_cache", {"prefix": "fh_"})
        monkeypatch.setitem(us.settings_cache, "groups", {
            1: {"slug": "user", "limit_download": 7},
            2: {"slug": "guest", "limit_download": 0},
        })
        monkeypatch.setitem(us.settings_cache, "default_group_id", 1)
        cursor = ScriptedCursor([("FROM `fh_users`", (None, None, "user"))])

        limits = asyncio.run(us.get_user_group_limits(42, cursor))

        assert limits["limit_download"] == 7
        assert "FROM `fh_users`" in cursor.queries[0][0]

    def test_signed_in_download_never_asks_for_a_second_connection(self, monkeypatch, tmp_path):
        payload = tmp_path / "a.bin"
        payload.write_bytes(b"abc")
        cursor = ScriptedCursor([
            ("GET_LOCK", (1,)),
            ("COUNT(", (0,)),
            ("FROM `fh_download_tokens` WHERE `token`", ("file1", 42, "203.0.113.9", time.time(), 0)),
            ("FROM `fh_files` WHERE `id`",
             ("a.bin", "application/octet-stream", 3, None, None, 0, 0, None, None, 9)),
            ("FROM `fh_users`", (None, None, "user")),
        ])
        pool = use_pool(monkeypatch, cursor)
        monkeypatch.setattr(us, "update_settings", nothing)
        monkeypatch.setattr(us, "resolve_storage_file", answering(payload))
        monkeypatch.setitem(us.settings_cache, "groups", USER_GROUPS)
        monkeypatch.setitem(us.settings_cache, "default_group_id", 1)
        request = http_request("/download", b"token=t")

        response = asyncio.run(us.download_file("t", request, us.BackgroundTasks()))

        assert response.status_code == 200
        assert pool.max_in_use == 1 and pool.in_use == 0
        assert any("FROM `fh_users`" in query for query, _ in cursor.queries)
        assert re.fullmatch(r"[a-f0-9]{32}", request.scope["filehost.traffic"]["reservation_id"])


class TestPerNetworkDownloadLimits:
    """Two addresses of one IPv6 /64 share one concurrency count and one guest quota."""

    LIMITS = {"concurrent_downloads": 1, "concurrent_connections_per_file": 8}

    def _reserve(self, monkeypatch, ip, counts=(0,)):
        cursor = ScriptedCursor([("COUNT(", counts)])
        slot = asyncio.run(us._reserve_download_slot_with_cursor(
            cursor, "fh_", ip, None, "file1", self.LIMITS
        ))
        return slot, cursor

    def test_ipv6_counts_match_the_whole_network(self, monkeypatch):
        slot, cursor = self._reserve(monkeypatch, "2001:db8:1:2::5")

        counts = [(q, p) for q, p in cursor.queries if "COUNT(" in q]
        assert slot == 5 and len(counts) == 2
        for query, params in counts:
            assert "WHEN IS_IPV6(`ip_address`) THEN HEX(LEFT(INET6_ATON(`ip_address`), 8)) END = %s" in query
            assert params[:3] == ("2001:db8:1:2::5", "2001:db8:1:2::/64", "20010DB800010002")
        insert = next(p for q, p in cursor.queries if q.startswith("INSERT INTO `fh_active_downloads`"))
        assert insert[0] == "2001:db8:1:2::5", "the live list keeps the exact address"

    def test_ipv4_counts_stay_per_address(self, monkeypatch):
        _slot, cursor = self._reserve(monkeypatch, "203.0.113.9")

        for query, params in [(q, p) for q, p in cursor.queries if "COUNT(" in q]:
            assert "`ip_address` IN (%s)" in query and "INET6_ATON" not in query
            assert params[0] == "203.0.113.9"

    def test_a_network_at_its_limit_gets_429(self, monkeypatch):
        with pytest.raises(us.HTTPException) as refused:
            self._reserve(monkeypatch, "2001:db8:1:2:ffff::1", counts=(8,))

        assert refused.value.status_code == 429

    def test_one_lock_serializes_the_whole_network(self, monkeypatch):
        monkeypatch.setattr(us, "db_config_cache", {"database": "files", "prefix": "fh_"})

        assert us._download_lock_name("2001:db8:1:2::5") == us._download_lock_name("2001:db8:1:2:ffff::1")
        assert us._download_lock_name("2001:db8:1:2::5") != us._download_lock_name("2001:db8:1:3::5")
        assert us._download_lock_name("203.0.113.9") != us._download_lock_name("203.0.113.10")

    def test_guests_of_one_network_share_one_transfer_quota_row(self):
        subjects = []
        for ip in ("2001:db8:1:2::5", "2001:db8:1:2:ffff::1"):
            cursor = ScriptedCursor([("FOR UPDATE", (0, 0))])
            reservation = asyncio.run(us._reserve_transfer_quota_with_cursor(
                cursor, "fh_", None, ip,
                {"transfer_quota_bytes": 1000, "transfer_quota_period": "week"}, 10,
            ))
            subjects.append((reservation["subject_type"], reservation["subject_key"]))

        assert subjects == [("ip", "2001:db8:1:2::/64")] * 2


class TestLeaseRenewal:
    def test_lease_is_renewed_while_a_slow_client_blocks_a_send(self, monkeypatch):
        beats = []

        async def heartbeat(active_id, reservation_id, sent):
            beats.append((active_id, reservation_id))
            return True

        async def no_op(*_args, **_kwargs):
            return None

        async def finish(*_args):
            return False

        async def app(scope, receive, send):
            scope["filehost.traffic"] = {
                "ip": "203.0.113.30",
                "file_id": "slow",
                "active_id": 3,
                "reservation_id": "a" * 32,
            }
            await send({"type": "http.response.start", "status": 200, "headers": []})
            await send({"type": "http.response.body", "body": b"slow", "more_body": False})

        async def slow_send(message):
            if message["type"] == "http.response.body":
                await asyncio.sleep(0.4)  # one send held far longer than a renewal period

        monkeypatch.setattr(us, "heartbeat_download", heartbeat)
        monkeypatch.setattr(us, "mark_download_reservation_started", no_op)
        monkeypatch.setattr(us, "finish_download_reservation", finish)
        monkeypatch.setattr(us, "log_traffic", no_op)
        monkeypatch.setattr(us, "DOWNLOAD_HEARTBEAT_SECONDS", 0.05)

        asyncio.run(us.ActualTransferAccountingMiddleware(app)({"type": "http"}, no_op, slow_send))

        assert len(beats) >= 4
        assert set(beats) == {(3, "a" * 32)}

    def test_renewal_period_is_well_inside_the_lease(self):
        assert us.DOWNLOAD_HEARTBEAT_SECONDS * 3 <= max(3.0, us.DOWNLOAD_LEASE_SECONDS)


class TestDownloadsBehindAProxyThatHangsUp:
    """Real uvicorn, real sockets, a client that behaves like Apache's [P] proxy.

    mod_rewrite's [P] runs mod_proxy without persistent connections: once Content-Length bytes
    have arrived, Apache ends the request and closes the backend socket. The upload server
    sees that close while its reader is still looking for end-of-file and cancels the stream
    before the closing message. Every download that reached the client in full was recorded
    as "released", so counters never moved and max_downloads was never enforced.
    """

    @staticmethod
    def _serve_and_fetch(monkeypatch, tmp_path, rate, byte_range=None, stop_after=None):
        from fastapi import BackgroundTasks, FastAPI, Request
        from fastapi.responses import StreamingResponse
        import uvicorn

        payload = tmp_path / "payload.bin"
        payload.write_bytes(b"FH-CI-" * 87382)
        size = payload.stat().st_size
        finalised = []

        async def no_op(*_args, **_kwargs):
            return None

        async def not_killed(_active_id):
            await asyncio.sleep(0.002)  # stands in for the database round trip
            return False

        async def finalize(_context, state, sent):
            finalised.append((state, sent))

        monkeypatch.setattr(us, "mark_download_reservation_started", no_op)
        monkeypatch.setattr(us, "heartbeat_download", no_op)
        monkeypatch.setattr(us, "download_was_killed", not_killed)
        monkeypatch.setattr(us, "log_traffic", no_op)
        monkeypatch.setattr(us, "_finalize_download_context", finalize)

        app = FastAPI()
        app.add_middleware(us.ActualTransferAccountingMiddleware)

        @app.get("/download")
        async def download(request: Request, background_tasks: BackgroundTasks):
            request.scope["filehost.traffic"] = {
                "ip": "203.0.113.40", "file_id": "f", "user_id": None, "active_id": 7,
                "reservation_id": "a" * 32, "transfer_state": {"interrupted": False},
                "completion": {},
            }
            start, end, status = 0, None, 200
            headers = {"Content-Length": str(size)}
            if byte_range:
                start, end, status = byte_range[0], byte_range[1], 206
                headers = {
                    "Content-Length": str(end - start + 1),
                    "Content-Range": f"bytes {start}-{end}/{size}",
                }
            reader = us.throttled_file_reader(payload, rate, 7, start, end)
            background_tasks.add_task(us.close_stream_reader, reader)
            return StreamingResponse(reader, status_code=status, headers=headers,
                                     media_type="application/octet-stream")

        def proxy_like_client(port):
            sock = socket.create_connection(("127.0.0.1", port), timeout=20)
            sock.sendall(b"GET /download HTTP/1.1\r\nHost: files\r\n\r\n")
            buffer = b""
            while b"\r\n\r\n" not in buffer:
                buffer += sock.recv(65536)
            head, body = buffer.split(b"\r\n\r\n", 1)
            length = int(next(
                line.split(b":", 1)[1] for line in head.split(b"\r\n")
                if line.lower().startswith(b"content-length:")
            ))
            target = min(length, stop_after) if stop_after else length
            while len(body) < target:
                chunk = sock.recv(65536)
                if not chunk:
                    break
                body += chunk
            sock.close()  # exactly what mod_proxy does once the body is complete
            return len(body), length

        async def scenario():
            listener = socket.socket()
            listener.bind(("127.0.0.1", 0))
            port = listener.getsockname()[1]
            server = uvicorn.Server(uvicorn.Config(
                app, log_level="warning", access_log=False, lifespan="off",
            ))
            task = asyncio.create_task(server.serve(sockets=[listener]))
            for _ in range(500):  # bounded: a server that never starts fails the test
                if server.started:
                    break
                await asyncio.sleep(0.02)
            assert server.started, "uvicorn did not start"
            try:
                received = await asyncio.to_thread(proxy_like_client, port)
                for _ in range(100):
                    if finalised:
                        break
                    await asyncio.sleep(0.02)
            finally:
                server.should_exit = True
                await task
            return received

        received = asyncio.run(scenario())
        return received, finalised

    def test_full_download_is_completed(self, monkeypatch, tmp_path):
        (got, length), finalised = self._serve_and_fetch(monkeypatch, tmp_path, rate=0)

        assert got == length == 524292
        assert finalised == [("completed", 524292)]

    def test_throttled_download_is_completed(self, monkeypatch, tmp_path):
        # The Docker smoke's case: the throttled reader sleeps after its last chunk.
        (got, length), finalised = self._serve_and_fetch(
            monkeypatch, tmp_path, rate=4 * 1024 * 1024
        )

        assert got == length
        assert finalised == [("completed", length)]

    def test_complete_range_is_completed(self, monkeypatch, tmp_path):
        (got, length), finalised = self._serve_and_fetch(
            monkeypatch, tmp_path, rate=4 * 1024 * 1024, byte_range=(0, 262143)
        )

        assert got == length == 262144
        assert finalised == [("completed", 262144)]

    def test_client_gone_mid_body_is_released(self, monkeypatch, tmp_path):
        (got, _length), finalised = self._serve_and_fetch(
            monkeypatch, tmp_path, rate=1024 * 1024, stop_after=100_000
        )

        assert got >= 100_000
        assert len(finalised) == 1
        state, sent = finalised[0]
        assert state == "released"
        assert sent < 524292
