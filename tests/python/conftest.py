import os
import secrets
import shutil
import subprocess
import sys
from importlib import import_module
from pathlib import Path

import pytest

PROJECT = Path(__file__).resolve().parents[2]
sys.path[:0] = [str(PROJECT), str(PROJECT / "scripts")]
sys.modules["upload_server"] = import_module("names").us


@pytest.fixture(autouse=True)
def folders_outside_the_project(monkeypatch, tmp_path_factory):
    import upload_server as us

    root = tmp_path_factory.mktemp("storage", numbered=True)
    monkeypatch.setattr(us, "UPLOADS_DIR", root / "uploads")
    monkeypatch.setattr(us, "STAGING_DIR", root / "uploads" / ".staging")
    monkeypatch.setattr(us, "THUMBS_DIR", root / "thumbs")


@pytest.fixture(scope="session")
def server_database(tmp_path_factory):
    if not os.environ.get("TEST_DB_HOST"):
        if os.environ.get("REQUIRE_TEST_DB") == "1":
            pytest.fail("TEST_DB_HOST is not set")
        pytest.skip("TEST_DB_HOST names the server for tests on a real database (tests/README.md)")
    php = os.environ.get("PHP_BINARY") or shutil.which("php")
    assert php, "the schema is made by PHP: put it on PATH or name it in PHP_BINARY"
    root = tmp_path_factory.mktemp("database")
    nonce = secrets.token_hex(12)
    environment = {**os.environ, "TEST_DB_NONCE": nonce, "TEST_DB_NAME": f"filehost_py_test_{nonce}"}

    def run(*arguments):
        made = subprocess.run(
            [php, str(PROJECT / "tests/python/database.php"), *arguments],
            env=environment, capture_output=True, text=True, stdin=subprocess.DEVNULL,
        )
        assert made.returncode == 0, made.stdout + made.stderr

    for name in ("data", "uploads"):
        (root / name).mkdir()
    run("create", str(root / "data"), str(root / "uploads"))
    yield {
        "host": environment["TEST_DB_HOST"], "user": environment["TEST_DB_USER"],
        "password": environment.get("TEST_DB_PASS", ""), "database": environment["TEST_DB_NAME"], "prefix": "fh_",
    }
    run("drop")


@pytest.fixture
def real_site(server_database, monkeypatch, tmp_path):
    from real_site import RealSite

    site = RealSite(server_database, monkeypatch, tmp_path)
    yield site
    site.close()
