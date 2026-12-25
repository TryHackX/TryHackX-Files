import asyncio
import hashlib
import os
import re

import aiomysql
from fastapi import HTTPException

from . import config

# A full pool answers 503 instead of queueing without end.
DB_ACQUIRE_TIMEOUT = config._env_number("FILEHOST_DB_ACQUIRE_TIMEOUT", 10.0, 1.0, 120.0)

db_pool = None
db_config_cache = None
db_config_mtime = 0
db_pool_lock = asyncio.Lock()


def _release_if_acquired(pool):
    """Done-callback that hands back a connection an abandoned acquire still obtained."""

    def callback(task):
        if not task.cancelled() and task.exception() is None:
            pool.release(task.result())

    return callback


async def acquire_bounded(pool, wait_seconds: float | None = None):
    """Take a connection from an aiomysql pool, or answer 503 instead of waiting forever."""
    limit = DB_ACQUIRE_TIMEOUT if wait_seconds is None else wait_seconds
    task = asyncio.ensure_future(pool.acquire())
    try:
        done, _ = await asyncio.wait({task}, timeout=limit)
    except BaseException:
        task.add_done_callback(_release_if_acquired(pool))
        task.cancel()
        raise
    if task in done:
        return task.result()
    task.add_done_callback(_release_if_acquired(pool))
    task.cancel()
    raise HTTPException(status_code=503, detail="Database is busy")


class _BoundedAcquire:
    """`await pool.acquire()` and `async with pool.acquire()` with a deadline."""

    __slots__ = ("_pool", "_conn")

    def __init__(self, pool):
        self._pool = pool
        self._conn = None

    def __await__(self):
        return acquire_bounded(self._pool).__await__()

    async def __aenter__(self):
        self._conn = await acquire_bounded(self._pool)
        return self._conn

    async def __aexit__(self, exc_type, exc, tb):
        conn, self._conn = self._conn, None
        if conn is not None:
            self._pool.release(conn)
        return False


class BoundedPool:
    """The aiomysql pool of every request, with a limit on the wait for a free connection."""

    def __init__(self, pool):
        self._pool = pool

    def acquire(self):
        return _BoundedAcquire(self._pool)

    def release(self, conn):
        return self._pool.release(conn)

    def close(self):
        self._pool.close()

    async def wait_closed(self):
        await self._pool.wait_closed()

    def __getattr__(self, name):
        return getattr(self._pool, name)


def _database_address(host: str) -> tuple[str, int]:
    match = re.fullmatch(r"([^:]+|\[[^\]]+\]):(\d{1,5})", host)
    return (match.group(1).strip("[]"), int(match.group(2))) if match else (host, 3306)


async def _get_db_pool_unlocked():
    """Return the MySQL pool, reloading configuration when it changes."""
    global db_pool, db_config_cache, db_config_mtime

    try:
        current_mtime = config.CONFIG_FILE.stat().st_mtime if config.CONFIG_FILE.exists() else 0
    except OSError:
        current_mtime = 0

    if current_mtime != db_config_mtime:
        db_config_mtime = current_mtime
        new_config = config.load_php_config()

        if db_config_cache != new_config and db_pool is not None:
            config.info_log("Configuration changed; reconnecting to the database...")
            db_pool.close()
            await db_pool.wait_closed()
            db_pool = None

        db_config_cache = new_config

    if not db_config_cache or not db_config_cache.get('database'):
        return None

    if db_pool is None:
        try:
            host, port = _database_address(db_config_cache['host'])
            db_pool = BoundedPool(await aiomysql.create_pool(
                host=host,
                port=port,
                user=db_config_cache['user'],
                password=db_config_cache['password'],
                db=db_config_cache['database'],
                charset='utf8mb4',
                autocommit=True,
                init_command="SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED",
                minsize=1,
                maxsize=max(
                    5,
                    min(100, safe_int(os.getenv("FILEHOST_DB_POOL_MAX"), 20)),
                )
            ))
            config.info_log(f"Connected to database: {db_config_cache['host']}/{db_config_cache['database']}")
        except HTTPException:
            raise
        except Exception as e:
            print(f"Database connection failed: {e}")
            return None

    return db_pool


async def get_db_pool():
    """Serialize configuration reloads and pool creation across concurrent requests."""
    async with db_pool_lock:
        return await _get_db_pool_unlocked()


def safe_int(v, default: int = 0) -> int:
    """Safely convert value to int, return default on failure"""
    try:
        return int(v) if v else default
    except (ValueError, TypeError):
        return default


def build_lock_name(suffix: str) -> str:
    """GET_LOCK() names are shared by the whole database server, so every name carries the database and the table prefix."""
    config = db_config_cache or {}
    identity = f"{config.get('database', '')}:{config.get('prefix', '')}"
    return f"fh:{hashlib.sha1(identity.encode()).hexdigest()[:16]}:{suffix}"


def _tables() -> str:
    return db_config_cache.get("prefix", "") if db_config_cache else ""
