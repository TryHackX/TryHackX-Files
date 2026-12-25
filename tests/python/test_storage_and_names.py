import hashlib
import json
import random
import re
import time
from pathlib import Path

import pytest
import upload_server as us


class TestStorageManifest:
    def test_legacy_repair_resolves_database_name_not_first_entry(self, monkeypatch, tmp_path):
        uploads = tmp_path / "uploads"
        directory = uploads / "file1"
        directory.mkdir(parents=True)
        (directory / "000-decoy.bin").write_bytes(b"decoy!!")
        payload = directory / "payload.bin"
        payload.write_bytes(b"payload")
        monkeypatch.setattr(us, "UPLOADS_DIR", uploads)

        resolved = us._resolve_storage_file_sync("file1", "payload.bin", 7)

        assert resolved == payload.resolve()
        manifest = json.loads(
            (directory / us.STORAGE_MANIFEST_NAME).read_text(encoding="utf-8")
        )
        assert manifest["name"] == "payload.bin"
        assert manifest["sha256"] == hashlib.sha256(b"payload").hexdigest()

    def test_manifest_cannot_redirect_to_another_directory_entry(self, monkeypatch, tmp_path):
        uploads = tmp_path / "uploads"
        directory = uploads / "file2"
        directory.mkdir(parents=True)
        (directory / "payload.bin").write_bytes(b"payload")
        (directory / "decoy.bin").write_bytes(b"payload")
        (directory / us.STORAGE_MANIFEST_NAME).write_text(
            json.dumps({
                "version": 1,
                "name": "decoy.bin",
                "size": 7,
                "sha256": hashlib.sha256(b"payload").hexdigest(),
            }),
            encoding="utf-8",
        )
        monkeypatch.setattr(us, "UPLOADS_DIR", uploads)

        assert us._resolve_storage_file_sync("file2", "payload.bin", 7) is None

    def test_full_integrity_mode_detects_same_size_corruption(self, monkeypatch, tmp_path):
        uploads = tmp_path / "uploads"
        directory = uploads / "file3"
        directory.mkdir(parents=True)
        payload = directory / "payload.bin"
        payload.write_bytes(b"payload")
        checksum = hashlib.sha256(b"payload").hexdigest()
        assert us._write_storage_manifest(directory, "payload.bin", 7, checksum)
        payload.write_bytes(b"PAYLOAD")
        monkeypatch.setattr(us, "UPLOADS_DIR", uploads)

        assert us._resolve_storage_file_sync("file3", "payload.bin", 7) == payload.resolve()
        assert us._resolve_storage_file_sync(
            "file3", "payload.bin", 7, verify_checksum=True
        ) is None


class TestIdAndToken:
    def test_file_id_shape(self):
        fid = us.generate_file_id()
        # hex timestamp + 8 hex chars of randomness, all lowercase hex.
        assert re.fullmatch(r"[0-9a-f]+", fid)
        assert len(fid) >= 12

    def test_file_ids_are_unique(self):
        assert us.generate_file_id() != us.generate_file_id()

    def test_delete_token_is_32_hex(self):
        tok = us.generate_delete_token()
        assert re.fullmatch(r"[0-9a-f]{32}", tok)


class TestBlockedExtensions:
    def test_dangerous_extensions_blocked(self):
        for ext in (
            "php", "exe", "sh", "phtml",
            "html", "htm", "xhtml", "svg", "shtml", "xml",
        ):
            assert ext in us.BLOCKED_EXTENSIONS, f"{ext} should be blocked"

    def test_normal_extensions_not_blocked(self):
        for ext in ("jpg", "png", "pdf", "zip", "mp4"):
            assert ext not in us.BLOCKED_EXTENSIONS


class TestStoredFilenames:
    def test_long_cjk_name_fits_one_path_component(self):
        name = us.sanitize_filename("漢" * 120 + ".mp4", us.BLOCKED_EXTENSIONS)

        assert name.endswith(".mp4")
        assert len(name.encode("utf-8")) <= us.FILENAME_MAX_BYTES
        assert us._valid_storage_name(name)
        name.encode("utf-8").decode("utf-8")  # whole characters only

    def test_dot_names_and_empty_names_become_file(self):
        for raw in ("", ".", "..", "a/..", "../.."):
            assert us.sanitize_filename(raw, us.BLOCKED_EXTENSIONS) == "file"

    def test_blocked_extension_survives_truncation(self):
        name = us.sanitize_filename("x" * 300 + ".php", us.BLOCKED_EXTENSIONS)

        assert name.endswith(".blocked")
        assert len(name.encode("utf-8")) <= us.FILENAME_MAX_BYTES

    @pytest.mark.parametrize("ext", sorted(us.BLOCKED_EXTENSIONS))
    def test_truncation_cannot_expose_a_blocked_extension(self, ext):
        # The over-long last extension is cut away and leaves ".<ext>" at the end of the name.
        raw = "A" * (us.FILENAME_MAX_BYTES - len(ext) - 1) + "." + ext + "B" * 150

        name = us.sanitize_filename(raw, us.BLOCKED_EXTENSIONS)

        assert not name.lower().endswith("." + ext)
        assert name.endswith(us.BLOCKED_SUFFIX)
        assert len(name.encode("utf-8")) <= us.FILENAME_MAX_BYTES
        assert us._valid_storage_name(name)
        assert us.mimetypes.guess_type(name)[0] is None

    @pytest.mark.parametrize("raw", [
        "invoice.exe.", "invoice.exe ", "invoice.exe. . ", "invoice.EXE　",
        "invoice.exe ", "invoice.php﻿",
    ])
    def test_trailing_dots_and_spaces_cannot_hide_a_blocked_extension(self, raw):
        name = us.sanitize_filename(raw, us.BLOCKED_EXTENSIONS)

        assert name.endswith(us.BLOCKED_SUFFIX)
        assert name.rsplit(".", 2)[-2].lower() in {"exe", "php"}

    def test_the_check_uses_the_configured_list_on_the_final_name(self):
        blocked = {"zip"}
        raw = "A" * 196 + ".zip" + "B" * 150

        assert us.sanitize_filename(raw, blocked).endswith(".zip" + us.BLOCKED_SUFFIX)
        assert us.sanitize_filename("report.pdf. ", blocked) == "report.pdf"

    def test_control_characters_never_reach_the_manifest(self):
        name = us.sanitize_filename("a\x7fb\x01c.txt", us.BLOCKED_EXTENSIONS)

        assert name == "a_b_c.txt"
        assert us._valid_storage_name(name)

    def test_upload_failure_never_echoes_the_server_path(self, capsys):
        error = OSError(36, "File name too long", "/srv/files/uploads/.staging/abc/x")
        response = us._upload_failure(error)

        assert response.status_code == 500
        assert response.detail == "Upload failed"
        assert "/srv/files" in capsys.readouterr().out  # the operator still sees it


class TestNamesThatDisguiseThemselves:
    OLD_RULE = re.compile("[\\s.\u180e\ufeff]+$")

    def test_thousands_of_dots_take_no_time(self):
        started = time.perf_counter()

        name = us.sanitize_filename("a" + "." * 7900 + "x", us.BLOCKED_EXTENSIONS)

        assert time.perf_counter() - started < 0.02
        assert len(name) <= us.FILENAME_MAX_BYTES

    def test_the_end_of_a_name_is_trimmed_as_before(self):
        rng = random.Random(7)
        letters = "ab. \t\n\u00a0\u3000\u180e\ufeff\u200b\u2028\x1cż漢"
        for _ in range(5000):
            name = "".join(rng.choices(letters, k=rng.randrange(12)))
            assert us._without_trailing_dots_and_spaces(name) == self.OLD_RULE.sub("", name)

    @pytest.mark.parametrize("raw, stored", [
        ("a\u202egnp.scr", "agnp.scr.blocked"),
        ("a\u202egnp.txt", "agnp.txt"),
        ("zdjecie.\u2066e\u2069xe", "zdjecie.exe.blocked"),
        ("photo.exe\u200f", "photo.exe.blocked"),
        ("\u061c\u200e", "file"),
    ])
    def test_marks_that_turn_the_text_around_are_dropped(self, raw, stored):
        assert us.sanitize_filename(raw, us.BLOCKED_EXTENSIONS) == stored

    @pytest.mark.parametrize("name", ["تقرير.pdf", "דוח שנתי.docx", "👩\u200d💻 kod.txt", "क्\u200dष.txt", "żółć 漢字.zip"])
    def test_names_in_any_writing_stay(self, name):
        assert us.sanitize_filename(name, us.BLOCKED_EXTENSIONS) == name

    def test_the_list_of_a_new_installation_is_the_same_on_both_sides(self):
        source = (Path(us.__file__).parent / "src/includes/InstallerSecurity.php").read_text(encoding="utf-8")
        body = re.search(r"function filehostInstallerDefaultBlockedExtensions\(\).*?\];", source, re.S).group()

        assert set(re.findall(r"'(\w+)'", body)) == us.BLOCKED_EXTENSIONS


class TestStoredType:
    @pytest.mark.parametrize("name, kind", [
        ("a.jpg", "image/jpeg"), ("a.mp4", "video/mp4"), ("notes", "application/octet-stream"),
        ("a.tar.gz", "application/gzip"), ("a.tgz", "application/gzip"), ("film.mp4.gz", "application/gzip"),
        ("x.jpg.gz", "application/gzip"), ("a.svgz", "application/gzip"), ("report.pdf.bz2", "application/x-bzip2"),
        ("a.csv.xz", "application/x-xz"), ("a.exe.blocked", "application/octet-stream"),
    ])
    def test_a_compressed_file_is_an_archive(self, name, kind):
        assert us.guess_mime(name) == kind


class TestStagedUploadSealing:
    def test_missing_payload_is_never_vouched_for(self, tmp_path):
        assert not us._seal_staged_upload(tmp_path, "absent.bin", 3, "a" * 64)
        assert not (tmp_path / us.STORAGE_MANIFEST_NAME).exists()

    def test_payload_is_flushed_then_described(self, tmp_path):
        (tmp_path / "payload.bin").write_bytes(b"abc")
        digest = hashlib.sha256(b"abc").hexdigest()

        assert us._seal_staged_upload(tmp_path, "payload.bin", 3, digest)
        manifest = json.loads((tmp_path / us.STORAGE_MANIFEST_NAME).read_text(encoding="utf-8"))
        assert manifest["sha256"] == digest
