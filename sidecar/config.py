import os
import re
import secrets
from pathlib import Path

MINIMAL_LOGS = os.getenv("FILEHOST_MINIMAL_LOGS", "").strip().lower() in {
    "1", "true", "yes", "on",
}


def info_log(message: str) -> None:
    """Write routine operational output unless minimal logging is enabled."""
    if not MINIMAL_LOGS:
        print(message, flush=True)


APP_DIR = Path(__file__).parent.parent.absolute()
CONFIG_FILE = APP_DIR / "config" / "config.local.php"
SERVER_VERSION = "2.82.0"


def _decode_php_single_quoted(value: str) -> str:
    """Decode the two escapes of a single-quoted PHP literal: a backslash and a quote."""
    output = []
    index = 0
    while index < len(value):
        char = value[index]
        if char == "\\" and index + 1 < len(value) and value[index + 1] in ("\\", "'"):
            output.append(value[index + 1])
            index += 2
            continue
        output.append(char)
        index += 1
    return "".join(output)


_PHP_COMMENT = re.compile(
    r"""('(?:\\.|[^'\\])*'|"(?:\\.|[^"\\])*")|//[^\n]*|\#[^\n]*|/\*.*?\*/""", re.DOTALL
)


def _php_constant(name: str, default: str = "", strip: bool = True) -> str:
    """Read one string constant out of config.local.php without running it: a plain literal in single or double quotes."""
    try:
        if CONFIG_FILE.exists():
            source = _PHP_COMMENT.sub(
                lambda part: part.group(1) or " ", CONFIG_FILE.read_text(encoding="utf-8", errors="replace")
            )
            match = re.search(
                r"\bdefine\s*\(\s*['\"]" + re.escape(name)
                + r"['\"]\s*,\s*(?:'((?:\\.|[^'\\])*)'|\"([^\"\\$]*)\")\s*\)",
                source,
            )
            if match:
                single, double = match.groups()
                value = _decode_php_single_quoted(single) if single is not None else double
                return value.strip() if strip else value
    except Exception:
        pass
    return default


def _storage_root(constant: str, default: Path) -> Path:
    """UPLOADS_PATH / DATA_PATH exactly as src/config.php reads them, or PHP and this server look in different folders."""
    raw = _php_constant(constant).replace("\\", "/").rstrip("/")
    if not raw:
        return default
    path = Path(raw)
    return path if path.is_absolute() else (APP_DIR / raw)


UPLOADS_DIR = _storage_root("UPLOADS_PATH", APP_DIR / "uploads")
DATA_DIR = _storage_root("DATA_PATH", APP_DIR / "data")
STAGING_DIR = UPLOADS_DIR / ".staging"
SHUTDOWN_GRACE_SECONDS = 20
SUPPORTED_SCHEMA_VERSION = 68
INSTANCE_ID = secrets.token_hex(16)

# Outside uploads/: the folder of a file holds nothing but the file.
THUMBS_DIR = DATA_DIR / "thumbs"

PORT = 8001
# Loopback only: Apache brings every visitor here.
HOST = "127.0.0.1"


def _env_number(name: str, default: float, low: float, high: float) -> float:
    try:
        return max(low, min(high, float(os.getenv(name, str(default)))))
    except (TypeError, ValueError):
        return default


# Separate pools, so that one slow kind of work cannot hold up the others.
IO_THREADS = int(_env_number("FILEHOST_IO_THREADS", 64, 8, 256))


def load_php_config() -> dict:
    """Load database configuration from config.local.php."""
    return {
        "host": _php_constant("DB_HOST", "localhost"),
        "user": _php_constant("DB_USER", strip=False),
        "password": _php_constant("DB_PASS", strip=False),
        "database": _php_constant("DB_NAME"),
        "prefix": _php_constant("DB_PREFIX"),
    }
