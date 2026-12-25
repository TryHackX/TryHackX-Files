import ipaddress

from fastapi import Request

from . import config


def _php_trim(value: str) -> str:
    """PHP's trim(): exactly these six characters, not every Unicode space."""
    return value.strip(" \t\n\r\x00\x0b")


def _is_ip_literal(value: str) -> bool:
    """PHP's FILTER_VALIDATE_IP without flags: an IPv4 or IPv6 literal, no zone index."""
    if not value or "%" in value:
        return False
    try:
        ipaddress.ip_address(value)
    except ValueError:
        return False
    return True


def resolve_client_ip(server: dict, trusted_proxies, trusted_header: str = "") -> str:
    """Mirror of filehostResolveClientIp() in src/includes/ClientIp.php; tests/fixtures/client-ip.json holds the cases of both."""
    remote = _php_trim(str(server.get("REMOTE_ADDR") or ""))
    if remote == "":
        return "unknown"
    trusted = [entry for entry in (_php_trim(str(item)) for item in trusted_proxies) if entry]
    if not trusted or remote not in trusted:
        return remote

    header = _php_trim(trusted_header).lower()
    if header in ("", "x-forwarded-for"):
        chain = [_php_trim(part) for part in str(server.get("HTTP_X_FORWARDED_FOR") or "").split(",")]
        for candidate in reversed(chain):
            if candidate == "":
                continue
            if not _is_ip_literal(candidate):
                return remote
            if candidate not in trusted:
                return candidate
        return remote

    server_key = {
        "cf-connecting-ip": "HTTP_CF_CONNECTING_IP",
        "x-real-ip": "HTTP_X_REAL_IP",
    }.get(header)
    if server_key is None:
        return remote
    value = _php_trim(str(server.get(server_key) or ""))
    return value if _is_ip_literal(value) else remote


def throttle_key(ip: str) -> str:
    """Mirror of filehostThrottleKey() in src/includes/ClientIp.php: an IPv4 address, or the /64 of an IPv6 one."""
    if not isinstance(ip, str) or "%" in ip:
        return ip
    try:
        address = ipaddress.ip_address(ip)
    except ValueError:
        return ip
    if address.version == 4:
        return ip
    if address.ipv4_mapped is not None:
        return str(address.ipv4_mapped)
    return f"{ipaddress.IPv6Address((int(address) >> 64) << 64).compressed}/64"


def _same_client_condition(column: str, ip: str) -> tuple[str, tuple]:
    """SQL that matches every stored address counted under `ip`'s throttle key."""
    key = throttle_key(ip)
    try:
        address = ipaddress.ip_address(ip) if "%" not in ip else None
    except ValueError:
        address = None
    if address is None or address.version == 4 or address.ipv4_mapped is not None:
        values = tuple(dict.fromkeys((ip, key)))
        return f"`{column}` IN ({', '.join(['%s'] * len(values))})", values
    network = (int(address) >> 64).to_bytes(8, "big").hex().upper()
    return (
        f"(`{column}` IN (%s, %s) OR CASE WHEN IS_IPV6(`{column}`) "
        f"THEN HEX(LEFT(INET6_ATON(`{column}`), 8)) END = %s)",
        (ip, key, network),
    )


_trusted_proxy_cache: dict = {"source": None, "proxies": (), "header": ""}


def _trusted_proxy_settings() -> tuple[tuple[str, ...], str]:
    """TRUSTED_PROXIES and TRUSTED_PROXY_HEADER from config.local.php, as PHP reads them."""
    try:
        source = (str(config.CONFIG_FILE), config.CONFIG_FILE.stat().st_mtime_ns)
    except OSError:
        source = (str(config.CONFIG_FILE), None)
    if _trusted_proxy_cache["source"] != source:
        proxies = config._php_constant("TRUSTED_PROXIES")
        _trusted_proxy_cache.update(
            source=source,
            proxies=tuple(proxies.split(",")) if proxies else (),
            header=config._php_constant("TRUSTED_PROXY_HEADER"),
        )
    return _trusted_proxy_cache["proxies"], _trusted_proxy_cache["header"]


def request_client_ip(request: Request) -> str:
    """The visitor's address as PHP's getClientIP() names it. mod_proxy appends the address it saw to X-Forwarded-For, so
    the last entry is PHP's REMOTE_ADDR and everything before it is what the visitor sent."""
    peer = request.client.host if request.client else ""
    try:
        peer_is_loopback = ipaddress.ip_address(peer).is_loopback
    except ValueError:
        return peer or "unknown"
    forwarded = request.headers.getlist("x-forwarded-for")
    if not peer_is_loopback or not forwarded:
        # Not proxied: nothing the caller says about other addresses is believed.
        return peer

    chain = ", ".join(forwarded).split(",")
    remote = _php_trim(chain[-1])
    if not _is_ip_literal(remote):
        return peer
    server = {
        "REMOTE_ADDR": remote,
        "HTTP_X_FORWARDED_FOR": ",".join(chain[:-1]),
        "HTTP_CF_CONNECTING_IP": ", ".join(request.headers.getlist("cf-connecting-ip")),
        "HTTP_X_REAL_IP": ", ".join(request.headers.getlist("x-real-ip")),
    }
    proxies, header = _trusted_proxy_settings()
    return resolve_client_ip(server, proxies, header)


def request_is_direct_loopback(request: Request) -> bool:
    """True only for a program on this machine talking to this port. Everything Apache proxies carries X-Forwarded-For."""
    if "x-forwarded-for" in request.headers:
        return False
    peer = request.client.host if request.client else ""
    try:
        return ipaddress.ip_address(peer).is_loopback
    except ValueError:
        return False
