import json
from pathlib import Path

import upload_server as us

FIXTURES = Path(__file__).resolve().parents[1] / "fixtures"
CLIENT_IP_VECTORS = json.loads((FIXTURES / "client-ip.json").read_text(encoding="utf-8"))

USER_GROUPS = {
    1: {"slug": "user", "limit_download": 0, "concurrent_downloads": 0,
        "concurrent_connections_per_file": 0, "transfer_quota_bytes": 0},
    2: {"slug": "guest", "limit_download": 0, "concurrent_downloads": 0,
        "concurrent_connections_per_file": 0, "transfer_quota_bytes": 0},
}


class AsyncContext:
    def __init__(self, value):
        self.value = value

    async def __aenter__(self):
        return self.value

    async def __aexit__(self, exc_type, exc, tb):
        return False


class ScriptedCursor:
    """Answers fetchone()/fetchall() by the first needle found in the most recent query."""

    def __init__(self, answers=(), all_answers=()):
        self.answers = list(answers)
        self.all_answers = list(all_answers)
        self.queries = []
        self.rowcount = 1
        self.lastrowid = 5

    async def execute(self, query, params=None):
        self.queries.append((query, params))

    def _match(self, table):
        last = self.queries[-1][0] if self.queries else ""
        for needle, value in table:
            if needle in last:
                return value
        return None

    async def fetchone(self):
        return self._match(self.answers)

    async def fetchall(self):
        return self._match(self.all_answers) or []


class RowcountCursor(ScriptedCursor):
    """A scripted cursor whose rowcount also follows the most recent query (default 1)."""

    def __init__(self, answers=(), all_answers=(), rowcounts=()):
        super().__init__(answers, all_answers)
        self.rowcounts = list(rowcounts)

    async def execute(self, query, params=None):
        await super().execute(query, params)
        self.rowcount = next((value for needle, value in self.rowcounts if needle in query), 1)


class Connection:
    def __init__(self, cursor):
        self._cursor = cursor
        self.events = []

    def cursor(self):
        return AsyncContext(self._cursor)

    async def begin(self):
        self.events.append("begin")

    async def commit(self):
        self.events.append("commit")

    async def rollback(self):
        self.events.append("rollback")


class OneConnectionPool:
    """A pool of exactly one connection that fails loudly on a nested acquire."""

    def __init__(self, cursor):
        self.connection = Connection(cursor)
        self.in_use = 0
        self.max_in_use = 0

    async def _take(self):
        if self.in_use:
            raise AssertionError("a second connection was requested while one is held")
        self.in_use += 1
        self.max_in_use = max(self.max_in_use, self.in_use)
        return self.connection

    def acquire(self):
        pool = self

        class Acquire:
            def __await__(self):
                return pool._take().__await__()

            async def __aenter__(self):
                return await pool._take()

            async def __aexit__(self, exc_type, exc, tb):
                pool.release(pool.connection)
                return False

        return Acquire()

    def release(self, _conn):
        self.in_use -= 1


async def nothing(*_args, **_kwargs):
    return None


def answering(value):
    async def answer(*_args, **_kwargs):
        return value

    return answer


def use_pool(monkeypatch, cursor):
    pool = OneConnectionPool(cursor)
    monkeypatch.setattr(us, "get_db_pool", answering(pool))
    monkeypatch.setattr(us, "require_storage_ready", answering(pool))
    monkeypatch.setattr(us, "db_config_cache", {"prefix": "fh_", "database": "files"})
    return pool


def http_request(path="/", query=b"", headers=None, client=("203.0.113.9", 50000),
                 receive=None, method="GET"):
    from starlette.requests import Request

    scope = {
        "type": "http",
        "asgi": {"version": "3.0"},
        "http_version": "1.1",
        "method": method,
        "scheme": "http",
        "path": path,
        "raw_path": path.encode(),
        "query_string": query,
        "root_path": "",
        "headers": [
            (name.lower().encode("latin-1"), value.encode("latin-1"))
            for name, value in (headers or {}).items()
        ],
        "client": client,
        "server": ("127.0.0.1", 8001),
    }
    return Request(scope) if receive is None else Request(scope, receive)


def receive_chunks(chunks):
    state = {"calls": 0}

    async def receive():
        index = state["calls"]
        state["calls"] += 1
        if index < len(chunks):
            return {
                "type": "http.request",
                "body": chunks[index],
                "more_body": index < len(chunks) - 1,
            }
        return {"type": "http.disconnect"}

    return receive, state


class UploadDatabase(ScriptedCursor):
    TOKEN = "c" * 64
    ADDRESS = "203.0.113.9"
    API_KEY = "fh_test-key"

    def __init__(self, user_id=None, session_limit=5, storage_limit=0, stored=0):
        super().__init__()
        self.user_id = user_id
        self.session_limit = session_limit
        self.storage_limit = storage_limit
        self.files = {"old": stored} if stored else {}
        self.session_files = 0
        self.reservations = {}
        self.guests_today = []
        self.live = {}
        self.banned = False
        self.killed = False
        self.fail_on = None

    async def execute(self, query, params=None):
        await super().execute(query, params)
        self.rowcount = 1
        if self.fail_on and self.fail_on in query:
            raise RuntimeError("the database refused the write")
        if "SET `files_count` = `files_count` + 1" in query:
            if self.session_limit and self.session_files >= self.session_limit:
                self.rowcount = 0
            else:
                self.session_files += 1
        elif "GREATEST(`files_count` - 1, 0)" in query:
            self.session_files = max(0, self.session_files - 1)
        elif query.startswith("INSERT INTO `fh_upload_storage_reservations`"):
            self.reservations[params[0]] = params[2]
        elif query.startswith("DELETE FROM `fh_upload_storage_reservations` WHERE `id`"):
            self.reservations.pop(params[0], None)
        elif query.startswith("INSERT INTO `fh_files`"):
            self.files[params[0]] = params[3]
        elif query.startswith("INSERT INTO `fh_active_uploads`"):
            self.live[self.lastrowid] = "active"
        elif query.startswith("DELETE FROM `fh_active_uploads` WHERE `id`"):
            self.live.pop(params[-1], None)
        elif "`fh_active_uploads` SET `status` = 'cancelled'" in query:
            self.live[params[-1]] = "cancelled"

    async def fetchone(self):
        query, params = self.queries[-1]
        if "GET_LOCK" in query or "RELEASE_LOCK" in query:
            return (1,)
        if "FROM `fh_blacklists`" in query:
            return (1,) if self.banned else None
        if "FROM `fh_upload_tokens`" in query:
            return (self.user_id, self.ADDRESS, None) if self.TOKEN in params else None
        if "FROM `fh_api_keys`" in query:
            known = us.hashlib.sha256(self.API_KEY.encode()).hexdigest()
            return (11, self.user_id, None, None) if params[0] == known else None
        if "FROM `fh_upload_storage_reservations`" in query:
            return (sum(self.reservations.values()),)
        if "FROM `fh_files`" in query:
            return (sum(self.files.values()),)
        if "`storage_limit` FROM `fh_users`" in query:
            return (self.storage_limit,)
        if "`role` FROM `fh_users`" in query:
            return (None, None, "user")
        if "`status` FROM `fh_active_uploads`" in query:
            return ("cancelled" if self.killed else self.live.get(params[0]),)
        return None

    async def fetchall(self):
        query = self.queries[-1][0]
        if "FROM `fh_settings`" in query:
            return [
                ("recaptcha_token_lifetime", "120"),
                ("recaptcha_max_files_per_session_guest", str(self.session_limit)),
                ("recaptcha_max_files_per_session_auth", str(self.session_limit)),
            ]
        if "GROUP BY `ip_address`" in query:
            return self.guests_today
        if "SELECT `id` FROM `fh_upload_storage_reservations`" in query:
            return [(reservation,) for reservation in self.reservations]
        return []
