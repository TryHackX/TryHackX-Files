import asyncio
import hashlib
import json
import secrets
import time

import pymysql
import upload_server as us
from fakes import nothing

TABLES = (
    "active_downloads", "active_uploads", "collection_files", "collections", "download_reservation_effects",
    "download_reservations", "download_tokens", "file_deletion_queue", "file_quarantine", "files",
    "notifications", "traffic_logs", "transfer_quota_usage", "upload_storage_reservations", "upload_tokens",
    "api_keys", "blacklists", "blocked_hashes", "drop_boxes", "upload_parts", "upload_passwords", "webhook_deliveries", "webhooks", "users",
)


class Answer:
    def __init__(self):
        self.status = 0
        self.headers = {}
        self.body = b""
        self.unread = 0

    def json(self):
        return json.loads(self.body)


class RealSite:
    ADDRESS = "203.0.113.9"

    def __init__(self, database, monkeypatch, root):
        host, port = us._database_address(database["host"])
        self.connection = pymysql.connect(
            host=host, port=port, user=database["user"], password=database["password"],
            database=database["database"], charset="utf8mb4", autocommit=True,
        )
        self.config = root / "config.local.php"
        self.config.write_text("<?php\n" + "".join(
            f"define('DB_{name}', '{database[key]}');\n"
            for name, key in (("HOST", "host"), ("USER", "user"), ("PASS", "password"), ("NAME", "database"),
                              ("PREFIX", "prefix"))
        ), encoding="utf-8")
        self.uploads, self.data = root / "uploads", root / "data"
        self.staging = self.uploads / ".staging"
        self.staging.mkdir(parents=True)
        self.data.mkdir()
        for name, value in (
            ("CONFIG_FILE", self.config), ("UPLOADS_DIR", self.uploads), ("DATA_DIR", self.data),
            ("STAGING_DIR", self.staging), ("THUMBS_DIR", self.data / "thumbs"),
            ("INSTANCE_LOCK_FILE", self.data / "upload-server.lock"),
            ("STORAGE_REPORT_FILE", self.data / "storage-report.json"),
            ("_instance_lock", None), ("db_pool", None), ("db_config_cache", None), ("db_config_mtime", 0),
            ("active_staging", set()), ("active_reservations", set()), ("guest_uploads", {}),
            ("part_digests", {}), ("part_locks", {}), ("running_parts", {}),
            ("webhook_worker", nothing),
        ):
            monkeypatch.setattr(us, name, value)
        monkeypatch.setattr(us, "settings_cache", dict(us.settings_cache, checked_at=0))
        monkeypatch.setattr(us, "readiness_cache", {"pool": None, "checked_at": 0.0})
        self.monkeypatch = monkeypatch
        self.sql("SET FOREIGN_KEY_CHECKS=0")
        for table in TABLES:
            self.sql(f"TRUNCATE TABLE `fh_{table}`")
        self.sql("SET FOREIGN_KEY_CHECKS=1")
        self.sql("UPDATE fh_groups SET limit_download=0, limit_upload=0, concurrent_downloads=0, "
                 "concurrent_connections_per_file=0, transfer_quota_bytes=0, storage_quota_mb=0, max_file_size_mb=0, "
                 "max_files_per_session=0")
        self.settings = self.sql("SELECT setting_key, setting_value FROM fh_settings ORDER BY setting_key")

    def close(self):
        us.release_single_instance()
        if self.sql("SELECT setting_key, setting_value FROM fh_settings ORDER BY setting_key") != self.settings:
            self.sql("DELETE FROM fh_settings")
            for key, value in self.settings:
                self.setting(key, value)
        self.connection.close()

    def sql(self, query, *params):
        with self.connection.cursor() as cursor:
            cursor.execute(query, params or None)
            return cursor.fetchall()

    def value(self, query, *params):
        rows = self.sql(query, *params)
        return rows[0][0] if rows else None

    def insert(self, table, **columns):
        self.sql(
            f"INSERT INTO `fh_{table}` ({', '.join(f'`{name}`' for name in columns)}) "
            f"VALUES ({', '.join(['%s'] * len(columns))})", *columns.values(),
        )

    def setting(self, key, value):
        self.sql("REPLACE INTO fh_settings (setting_key, setting_value) VALUES (%s, %s)", key, str(value))

    def account(self, name="owner", **columns):
        self.insert("users", **{"username": name, "email": f"{name}@example.test", "password_hash": "!", "is_active": 1,
                                "created_at": int(time.time()), **columns})
        return self.value("SELECT id FROM fh_users WHERE username=%s", name)

    def file(self, body=b"content", name="file.bin", **columns):
        file_id = secrets.token_hex(8)
        folder = self.uploads / file_id
        folder.mkdir()
        (folder / name).write_bytes(body)
        us._write_storage_manifest(folder, name, len(body), hashlib.sha256(body).hexdigest())
        self.insert("files", id=file_id, original_name=name, size=len(body), delete_token="!",
                    uploaded_at=columns.pop("uploaded_at", int(time.time())),
                    uploaded_ip=columns.pop("uploaded_ip", self.ADDRESS), **columns)
        return file_id

    def collection(self, *file_ids, **columns):
        collection_id = columns.get("id") or secrets.token_hex(8)
        self.insert("collections", **{
            "id": collection_id, "name": "Holiday", "delete_token": "!", "created_at": int(time.time()), **columns,
        })
        for position, file_id in enumerate(file_ids):
            self.insert("collection_files", collection_id=collection_id, file_id=file_id, position=position)
        return collection_id

    def upload_token(self, user_id=None, address=ADDRESS, **columns):
        token = secrets.token_hex(32)
        self.insert("upload_tokens", token=token, ip_address=address, user_id=user_id, created_at=int(time.time()), **columns)
        return token

    def drop_box(self, user_id, **columns):
        box = {"id": secrets.token_hex(10), "user_id": user_id, "title": "Holiday", "expires_at": int(time.time()) + 3600,
               "max_bytes": 1000, "max_files": 50, "created_at": int(time.time()), **columns}
        box.setdefault("collection_id", self.collection(user_id=user_id))
        self.insert("drop_boxes", **box)
        return self.upload_token(user_id, drop_box_id=box["id"]), box

    def download_token(self, resource_id, user_id=None, address=ADDRESS):
        token = secrets.token_hex(32)
        self.insert("download_tokens", token=token, file_id=resource_id, ip_address=address, user_id=user_id,
                    created_at=int(time.time()), used=0)
        return token

    def run(self, scenario):
        async def main():
            us.db_pool_lock = asyncio.Lock()
            us.thumb_semaphore = asyncio.Semaphore(us.THUMB_WORKERS)
            try:
                return await asyncio.wait_for(scenario() if callable(scenario) else scenario, 120)
            finally:
                if us.db_pool is not None:
                    us.db_pool.terminate()
                    await us.db_pool.wait_closed()
                    us.db_pool = None
                    us.db_config_mtime = 0
                us.readiness_cache["pool"] = None

        return asyncio.run(main())

    async def call(self, method, target, headers=None, body=b"", address=ADDRESS, stop_after=None, chunk=65536, ending=""):
        path, _, query = target.partition("?")
        chunks = [body[start:start + chunk] for start in range(0, len(body), chunk)] or [b""]
        gone = asyncio.Event()
        answer = Answer()

        async def receive():
            if chunks:
                part = chunks.pop(0)
                return {"type": "http.request", "body": part, "more_body": bool(chunks or ending)}
            if ending != "lost":
                await gone.wait()
            return {"type": "http.disconnect"}

        async def send(message):
            if gone.is_set():
                raise OSError("the client is gone")
            if message["type"] == "http.response.start":
                answer.status = message["status"]
                answer.unread = len(chunks)
                answer.headers = {name.decode().lower(): value.decode("latin-1") for name, value in message["headers"]}
            elif message["type"] == "http.response.body":
                answer.body += message.get("body", b"")
                if stop_after is not None and len(answer.body) >= stop_after:
                    gone.set()

        sent = {"content-length": str(len(body))} if method == "POST" else {}
        scope = {
            "type": "http", "asgi": {"version": "3.0"}, "http_version": "1.1", "method": method, "scheme": "http",
            "path": path, "raw_path": path.encode(), "query_string": query.encode(), "root_path": "",
            "headers": [(name.lower().encode(), value.encode()) for name, value in {**sent, **(headers or {})}.items()],
            "client": (address, 50000), "server": ("127.0.0.1", us.PORT),
        }
        try:
            await us.app(scope, receive, send)
        except OSError:
            if not gone.is_set():
                raise
        return answer

    async def upload(self, body=b"content", name="file.bin", token=None, **options):
        return await self.call("POST", "/upload", {
            "x-filename": name, "x-upload-token": token or self.upload_token(),
        }, body, **options)

    async def download(self, resource_id, user_id=None, headers=None, token=None, **options):
        token = token or self.download_token(resource_id, user_id)
        return await self.call("GET", f"/download?token={token}", headers, **options)

    async def zip(self, collection_id, user_id=None, **options):
        token = self.download_token(collection_id, user_id)
        return await self.call("GET", f"/collection?id={collection_id}&dt={token}", **options)
