import asyncio
import json
import os

import pytest
import upload_server as us
from fakes import OneConnectionPool, ScriptedCursor, answering, http_request, nothing


class TestMetricFormat:
    def test_prometheus_exposition_shape(self):
        out = us._metric("fh_uploads_total", "Total uploads", "counter", 5)
        assert "# HELP fh_uploads_total Total uploads" in out
        assert "# TYPE fh_uploads_total counter" in out
        assert out.strip().endswith("fh_uploads_total 5")

    def test_labels_are_appended_to_series(self):
        out = us._metric("fh_x", "h", "gauge", 3, labels='{k="v"}')
        assert 'fh_x{k="v"} 3' in out


class TestBoundedPoolAcquire:
    """A saturated pool answers 503 instead of parking every request behind it."""

    def test_saturated_pool_answers_503_instead_of_waiting_forever(self):
        class NeverFreePool:
            def acquire(self):
                return asyncio.Event().wait()

            def release(self, _conn):
                raise AssertionError("nothing was acquired")

        with pytest.raises(us.HTTPException) as refused:
            asyncio.run(us.acquire_bounded(NeverFreePool(), wait_seconds=0.05))

        assert refused.value.status_code == 503

    def test_connection_granted_after_the_deadline_goes_back_to_the_pool(self):
        released = []

        class LatePool:
            def acquire(self):
                async def late():
                    try:
                        await asyncio.sleep(0.2)
                    except asyncio.CancelledError:
                        pass  # the pool handed the connection over just as the waiter gave up
                    return "connection"

                return late()

            def release(self, conn):
                released.append(conn)

        async def scenario():
            with pytest.raises(us.HTTPException):
                await us.acquire_bounded(LatePool(), wait_seconds=0.02)
            await asyncio.sleep(0.05)

        asyncio.run(scenario())
        assert released == ["connection"]


class TestReadinessProbeCache:
    def test_probe_is_reused_briefly_but_ready_always_probes(self, monkeypatch, tmp_path):
        cursor = ScriptedCursor(
            all_answers=[("'schema_ready'", [("schema_version", str(us.SUPPORTED_SCHEMA_VERSION)), ("schema_ready", "1")])]
        )
        monkeypatch.setattr(us, "get_db_pool", answering(OneConnectionPool(cursor)))
        monkeypatch.setattr(us, "db_config_cache", {"prefix": "fh_"})
        monkeypatch.setattr(us, "UPLOADS_DIR", tmp_path / "uploads")
        monkeypatch.setattr(us, "STAGING_DIR", tmp_path / "staging")
        monkeypatch.setattr(us, "THUMBS_DIR", tmp_path / "thumbs")
        monkeypatch.setitem(us.readiness_cache, "pool", None)
        monkeypatch.setitem(us.readiness_cache, "checked_at", 0.0)

        async def scenario():
            await us.require_storage_ready()
            await us.require_storage_ready()
            cached = len(cursor.queries)
            await us.require_storage_ready(force=True)
            return cached, len(cursor.queries)

        cached, total = asyncio.run(scenario())

        assert cached == 4
        assert total == 7
        assert not list((tmp_path / "staging").iterdir())


class TestReadyNamesWhyStorageIsNotWritable:
    """Under the systemd sandbox a path PHP can write may still be read-only for the sidecar."""

    @staticmethod
    def _probe(monkeypatch, tmp_path, call):
        cursor = ScriptedCursor(
            all_answers=[("'schema_ready'", [("schema_version", str(us.SUPPORTED_SCHEMA_VERSION)), ("schema_ready", "1")])]
        )
        monkeypatch.setattr(us, "get_db_pool", answering(OneConnectionPool(cursor)))
        monkeypatch.setattr(us, "db_config_cache", {"prefix": "fh_"})
        monkeypatch.setattr(us, "STAGING_DIR", tmp_path / "uploads" / ".staging")
        monkeypatch.setattr(us, "THUMBS_DIR", tmp_path / "data" / "thumbs")
        monkeypatch.setitem(us.readiness_cache, "pool", None)
        return asyncio.run(call())

    @staticmethod
    def _read_only_probe(monkeypatch):
        import errno

        real_open = os.open

        def read_only(path, *args, **kwargs):
            if ".ready-" in str(path):
                raise OSError(errno.EROFS, "Read-only file system", str(path))
            return real_open(path, *args, **kwargs)

        monkeypatch.setattr(us.os, "open", read_only)

    def test_a_read_only_sandbox_is_named_with_its_path_and_the_fix(self, monkeypatch, tmp_path):
        self._read_only_probe(monkeypatch)

        response = self._probe(monkeypatch, tmp_path, us.ready_check)

        assert response.status_code == 503
        body = json.loads(response.body)
        assert body["status"] == "unavailable" and body["detail"] == "Upload storage is not writable"
        assert body["storage"]["error"] == "EROFS"
        assert body["storage"]["reason"] == "Read-only file system"
        assert ".staging" in body["storage"]["path"]
        assert "ReadWritePaths" in body["storage"]["hint"]

    def test_a_staging_directory_that_cannot_be_created_is_named(self, monkeypatch, tmp_path):
        (tmp_path / "uploads").write_text("a file where the uploads directory should be")

        response = self._probe(monkeypatch, tmp_path, us.ready_check)

        body = json.loads(response.body)
        assert response.status_code == 503
        assert body["storage"]["error"] and "uploads" in body["storage"]["path"]

    def test_public_routes_and_health_keep_the_generic_answer(self, monkeypatch, tmp_path):
        self._read_only_probe(monkeypatch)

        async def public():
            with pytest.raises(us.HTTPException) as unwritable:
                await us.require_storage_ready(force=True)
            return unwritable.value

        refused = self._probe(monkeypatch, tmp_path, public)
        assert refused.status_code == 503 and refused.detail == "Upload storage is not writable"

        monkeypatch.setattr(us, "update_settings", nothing)
        health = self._probe(monkeypatch, tmp_path, us.health_check)
        assert str(tmp_path) not in health.body.decode()
        assert json.loads(health.body)["detail"] == "Upload storage is not writable"


class TestLocalOnlyEndpoints:
    def test_reload_refuses_anything_that_came_through_the_proxy(self):
        request = http_request(
            "/reload", client=("127.0.0.1", 1), headers={"X-Forwarded-For": "203.0.113.5"}
        )
        with pytest.raises(us.HTTPException) as refused:
            asyncio.run(us.reload_config(request))

        assert refused.value.status_code == 403

    def test_reload_keeps_the_pool_while_the_configuration_is_unchanged(self, monkeypatch, tmp_path):
        config_file = tmp_path / "config.local.php"
        config_file.write_text("<?php\n", encoding="utf-8")
        settings = {"host": "db", "user": "u", "password": "p", "database": "files", "prefix": "fh_"}

        class Pool:
            closed = False

            def close(self):
                self.closed = True

            async def wait_closed(self):
                return None

        pool = Pool()
        created = []

        async def create_pool(**kwargs):
            created.append(kwargs)
            return object()

        monkeypatch.setattr(us, "CONFIG_FILE", config_file)
        monkeypatch.setattr(us, "load_php_config", lambda: dict(settings))
        monkeypatch.setattr(us, "db_config_cache", dict(settings))
        monkeypatch.setattr(us, "db_pool", pool)
        monkeypatch.setattr(us, "db_config_mtime", 0)
        monkeypatch.setattr(us.aiomysql, "create_pool", create_pool)
        local = http_request("/reload", client=("127.0.0.1", 1))

        result = asyncio.run(us.reload_config(local))
        assert result["database_connected"] is True
        assert pool.closed is False and us.db_pool is pool and created == []

        settings["database"] = "files_moved"
        asyncio.run(us.reload_config(local))
        assert pool.closed is True
        assert created and created[0]["db"] == "files_moved"
        assert isinstance(us.db_pool, us.BoundedPool)

    def test_metrics_refuse_proxied_requests_without_a_token(self, monkeypatch):
        monkeypatch.setattr(us, "update_settings", nothing)
        monkeypatch.setattr(us, "get_db_pool", nothing)
        monkeypatch.setitem(us.settings_cache, "metrics_token", "")
        proxied = http_request(
            "/metrics", client=("127.0.0.1", 1), headers={"X-Forwarded-For": "203.0.113.5"}
        )
        with pytest.raises(us.HTTPException) as refused:
            asyncio.run(us.metrics(proxied))
        assert refused.value.status_code == 403

        response = asyncio.run(us.metrics(http_request("/metrics", client=("127.0.0.1", 1))))
        assert b"filehost_downloads_total " in response.body

    def test_no_cross_origin_policy_is_installed(self):
        assert not any(
            "CORSMiddleware" in getattr(middleware.cls, "__name__", "")
            for middleware in us.app.user_middleware
        )
