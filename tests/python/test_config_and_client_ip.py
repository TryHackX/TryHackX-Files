import hashlib
import os
import time

import pytest
import upload_server as us
from fakes import CLIENT_IP_VECTORS, http_request


class TestLoggingMode:
    def test_info_log_is_silent_only_in_minimal_mode(self, monkeypatch, capsys):
        monkeypatch.setattr(us, "MINIMAL_LOGS", False)
        us.info_log("routine message")
        assert capsys.readouterr().out == "routine message\n"

        monkeypatch.setattr(us, "MINIMAL_LOGS", True)
        us.info_log("suppressed message")
        assert capsys.readouterr().out == ""


class TestAdvisoryLockNames:
    """`GET_LOCK()` names are server-wide, so they must identify the installation."""

    def test_name_is_scoped_to_database_and_prefix(self, monkeypatch):
        monkeypatch.setattr(us, "db_config_cache", {"database": "files_a", "prefix": "fh_"})
        first = us.build_lock_name("upload-storage")
        monkeypatch.setattr(us, "db_config_cache", {"database": "files_b", "prefix": "fh_"})
        second = us.build_lock_name("upload-storage")
        monkeypatch.setattr(us, "db_config_cache", {"database": "files_a", "prefix": "other_"})
        third = us.build_lock_name("upload-storage")

        assert first != second, "two installs on one server would block each other"
        assert first != third, "two prefixes in one database would block each other"
        assert first.startswith("fh:") and first.endswith(":upload-storage")

    def test_name_is_stable_for_the_same_installation(self, monkeypatch):
        monkeypatch.setattr(us, "db_config_cache", {"database": "files", "prefix": "fh_"})
        assert us.build_lock_name("webhook-claim") == us.build_lock_name("webhook-claim")

    def test_every_name_fits_the_mysql_limit(self, monkeypatch):
        monkeypatch.setattr(
            us, "db_config_cache", {"database": "a" * 64, "prefix": "b" * 24}
        )
        suffixes = [
            "upload-storage",
            "webhook-claim",
            "download:" + hashlib.sha256(b"203.0.113.9").hexdigest()[:24],
        ]
        for suffix in suffixes:
            assert len(us.build_lock_name(suffix)) <= 64

    def test_missing_config_still_produces_a_usable_name(self, monkeypatch):
        monkeypatch.setattr(us, "db_config_cache", None)
        name = us.build_lock_name("upload-storage")
        assert name.startswith("fh:") and name.endswith(":upload-storage")


class TestPhpConfigParsing:
    def test_commented_storage_examples_are_not_configuration(self, monkeypatch, tmp_path):
        config = tmp_path / "config.local.php"
        config.write_text(
            "<?php\n"
            "// define('UPLOADS_PATH', 'D:/filehost-uploads');\n"
            "// define('UPLOADS_PATH', '/mnt/storage/uploads');\n",
            encoding="utf-8",
        )
        monkeypatch.setattr(us, "CONFIG_FILE", config)

        assert us._php_constant("UPLOADS_PATH") == ""

    def test_active_php_constant_is_read(self, monkeypatch, tmp_path):
        config = tmp_path / "config.local.php"
        config.write_text(
            "<?php\n  define('UPLOADS_PATH', '/srv/tryhackx-files/uploads');\n",
            encoding="utf-8",
        )
        monkeypatch.setattr(us, "CONFIG_FILE", config)

        assert us._php_constant("UPLOADS_PATH") == "/srv/tryhackx-files/uploads"

    def test_plain_double_quoted_constants_are_read_but_interpolation_is_not(self, monkeypatch, tmp_path):
        config = tmp_path / "config.local.php"
        config.write_text(
            '<?php\ndefine("TRUSTED_PROXIES", "172.18.0.5");\n'
            'define(\'TRUSTED_PROXY_HEADER\', "$header");\n',
            encoding="utf-8",
        )
        monkeypatch.setattr(us, "CONFIG_FILE", config)

        assert us._php_constant("TRUSTED_PROXIES") == "172.18.0.5"
        assert us._php_constant("TRUSTED_PROXY_HEADER") == ""


    @pytest.mark.parametrize("line, password", [
        ("// define('DB_PASS', 'old');\ndefine('DB_PASS', 'new');", "new"),
        ("# define('DB_PASS', 'old');\n/* define('DB_PASS', 'older');\n */ define('DB_PASS', 'new');", "new"),
        ('define("DB_PASS", "new");', "new"),
        ("define('DB_HOST', 'http://x'); define('DB_PASS', 'new'); // the second on its line", "new"),
        ("define('DB_PASS', ' ends with a space ');", " ends with a space "),
        ("define('DB_PASS', 'it\\'s a \\\\ // # /* */');", "it's a \\ // # /* */"),
        ("", ""),
    ])
    def test_the_database_password_is_the_one_php_uses(self, monkeypatch, tmp_path, line, password):
        config = tmp_path / "config.local.php"
        config.write_text(f"<?php\n{line}\ndefine('DB_NAME', 'files');\n", encoding="utf-8")
        monkeypatch.setattr(us, "CONFIG_FILE", config)

        settings = us.load_php_config()

        assert (settings["password"], settings["database"]) == (password, "files")
        assert settings["host"] == ("http://x" if "DB_HOST" in line else "localhost")


class TestClientIp:
    @staticmethod
    def _request(peer, forwarded="", **headers):
        sent = {name.replace("_", "-"): value for name, value in headers.items()}
        if forwarded:
            sent["X-Forwarded-For"] = forwarded
        return http_request("/download", headers=sent, client=(peer, 50000))

    @pytest.fixture(autouse=True)
    def _no_trusted_proxies(self, monkeypatch, tmp_path):
        monkeypatch.setattr(us, "CONFIG_FILE", tmp_path / "absent.php")

    def test_loopback_proxy_uses_the_hop_apache_appended(self):
        # mod_proxy APPENDS the peer it accepted; everything left of it came from the client.
        request = self._request("127.0.0.1", "198.51.100.27, 203.0.113.44")
        assert us.request_client_ip(request) == "203.0.113.44"

    def test_spoofed_forwarded_prefix_is_ignored(self):
        request = self._request("127.0.0.1", "6.6.6.6,10.0.0.1, 192.0.2.10")
        assert us.request_client_ip(request) == "192.0.2.10"

    def test_direct_loopback_means_no_proxy_hop(self):
        assert us.request_is_direct_loopback(self._request("127.0.0.1"))
        assert us.request_is_direct_loopback(self._request("::1"))
        assert not us.request_is_direct_loopback(self._request("127.0.0.1", "192.0.2.10"))
        assert not us.request_is_direct_loopback(self._request("203.0.113.8"))

    def test_direct_client_cannot_spoof_forwarded_address(self):
        request = self._request("203.0.113.8", "198.51.100.27")
        assert us.request_client_ip(request) == "203.0.113.8"

    def test_invalid_forwarded_address_falls_back_to_proxy_peer(self):
        request = self._request("::1", "not-an-ip")
        assert us.request_client_ip(request) == "::1"

    @pytest.mark.parametrize(
        "case", CLIENT_IP_VECTORS["resolve"], ids=lambda case: case["case"]
    )
    def test_resolution_matches_php_on_the_shared_vectors(self, case):
        assert us.resolve_client_ip(case["server"], case["trusted"], case["header"]) == case["expected"]

    @pytest.mark.parametrize(
        "case",
        [case for case in CLIENT_IP_VECTORS["resolve"] if not case.get("php_only")],
        ids=lambda case: case["case"],
    )
    def test_the_apache_hop_yields_what_php_sees(self, monkeypatch, case):
        # What reaches the sidecar for the request PHP saw: Apache appended its peer (PHP's
        # REMOTE_ADDR) to the X-Forwarded-For it received and passed every other header on.
        server = case["server"]
        forwarded = server["REMOTE_ADDR"]
        if "HTTP_X_FORWARDED_FOR" in server:
            forwarded = server["HTTP_X_FORWARDED_FOR"] + ", " + forwarded
        headers = {
            name: server[key]
            for name, key in (("CF-Connecting-IP", "HTTP_CF_CONNECTING_IP"),
                              ("X-Real-IP", "HTTP_X_REAL_IP"))
            if key in server
        }
        monkeypatch.setattr(
            us, "_trusted_proxy_settings", lambda: (tuple(case["trusted"]), case["header"])
        )
        request = http_request(
            "/download", headers={"X-Forwarded-For": forwarded, **headers}, client=("127.0.0.1", 1)
        )
        assert us.request_client_ip(request) == case["expected"]

    def test_a_front_proxy_listed_in_the_config_is_skipped_like_php_does(self, monkeypatch, tmp_path):
        # The audit's Docker case: client 198.51.100.7 -> Traefik 172.18.0.5 -> Apache -> sidecar.
        config = tmp_path / "config.local.php"
        config.write_text('<?php\ndefine("TRUSTED_PROXIES", "172.18.0.5, 10.0.0.9");\n', encoding="utf-8")
        monkeypatch.setattr(us, "CONFIG_FILE", config)

        request = self._request("127.0.0.1", "198.51.100.7, 172.18.0.5")
        assert us.request_client_ip(request) == "198.51.100.7"

        # A visitor talking to Apache directly still cannot pick an address.
        direct = self._request("127.0.0.1", "6.6.6.6, 198.51.100.9")
        assert us.request_client_ip(direct) == "198.51.100.9"

    def test_a_named_header_is_believed_only_from_a_configured_proxy(self, monkeypatch, tmp_path):
        config = tmp_path / "config.local.php"
        config.write_text(
            "<?php\ndefine('TRUSTED_PROXIES', '172.18.0.5');\n"
            "define('TRUSTED_PROXY_HEADER', 'CF-Connecting-IP');\n",
            encoding="utf-8",
        )
        monkeypatch.setattr(us, "CONFIG_FILE", config)

        via_proxy = self._request("127.0.0.1", "172.18.0.5", CF_Connecting_IP="198.51.100.8")
        assert us.request_client_ip(via_proxy) == "198.51.100.8"
        direct = self._request("127.0.0.1", "203.0.113.9", CF_Connecting_IP="198.51.100.8")
        assert us.request_client_ip(direct) == "203.0.113.9"

    def test_trusted_proxies_follow_the_config_file(self, monkeypatch, tmp_path):
        config = tmp_path / "config.local.php"
        monkeypatch.setattr(us, "CONFIG_FILE", config)
        assert us._trusted_proxy_settings() == ((), "")

        config.write_text("<?php\ndefine('TRUSTED_PROXIES', '10.0.0.1,10.0.0.2');\n", encoding="utf-8")
        assert us._trusted_proxy_settings() == (("10.0.0.1", "10.0.0.2"), "")

        config.write_text("<?php\n// define('TRUSTED_PROXIES', '10.0.0.1');\n", encoding="utf-8")
        later = time.time() + 5
        os.utime(config, (later, later))
        assert us._trusted_proxy_settings() == ((), "")


class TestThrottleKey:
    @pytest.mark.parametrize(
        "ip, key", CLIENT_IP_VECTORS["throttle_keys"], ids=lambda value: repr(value)
    )
    def test_matches_php_on_the_shared_vectors(self, ip, key):
        assert us.throttle_key(ip) == key

    def test_one_network_is_one_client_and_its_neighbours_are_not(self):
        assert us.throttle_key("2001:db8:1:2::1") == us.throttle_key("2001:db8:1:2:ffff::ffff")
        assert us.throttle_key("2001:db8:1:2::1") != us.throttle_key("2001:db8:1:3::1")
        assert us.throttle_key("203.0.113.9") != us.throttle_key("203.0.113.10")
        assert len(us.throttle_key("ffff:ffff:ffff:ffff:ffff:ffff:ffff:ffff")) <= 45


class TestSafeInt:
    def test_valid(self):
        assert us.safe_int("42") == 42
        assert us.safe_int(42) == 42

    def test_invalid_returns_default(self):
        assert us.safe_int("abc") == 0
        assert us.safe_int(None) == 0
        assert us.safe_int("", default=7) == 7
        assert us.safe_int("nope", default=-1) == -1
