import subprocess
import sys

import imageio_ffmpeg
import pytest
import thumbnail_worker as worker
from PIL import Image

PIXELS = 40_000_000
MANIFEST = """<?xml version="1.0"?>
<MPD xmlns="urn:mpeg:dash:schema:mpd:2011" type="static" mediaPresentationDuration="PT2S"
 minBufferTime="PT1S" profiles="urn:mpeg:dash:profile:isoff-on-demand:2011">
 <Period><AdaptationSet mimeType="video/mp4">
  <Representation id="1" bandwidth="100000" codecs="avc1.42c01e" width="640" height="360">
   <BaseURL>../victim/private.mp4</BaseURL>
  </Representation>
 </AdaptationSet></Period>
</MPD>
"""


def film(path, *options, size="640x360", seconds="2"):
    subprocess.run(
        [imageio_ffmpeg.get_ffmpeg_exe(), "-y", "-loglevel", "error", "-f", "lavfi",
         "-i", f"testsrc=size={size}:rate=10:duration={seconds}", *options, str(path)],
        check=True, stdin=subprocess.DEVNULL,
    )
    return path


def run(source, mime, thumbs, max_bytes=10**9, max_edge=400, uploads=None):
    return subprocess.run(
        [sys.executable, "-I", worker.__file__, str(source), mime, str(thumbs / "out.jpg"),
         str(uploads or source.parent), str(thumbs), str(max_edge), str(max_bytes), str(PIXELS), "1024"],
        stdin=subprocess.DEVNULL, capture_output=True, text=True,
    )


class TestPictures:
    @pytest.mark.parametrize("name, mode", [
        ("a.png", "RGBA"), ("a.png", "P"), ("a.jpg", "RGB"), ("a.webp", "RGBA"), ("a.gif", "P"),
        ("a.bmp", "RGB"), ("a.tiff", "RGB"), ("a.avif", "RGB"),
    ])
    def test_ordinary_formats(self, tmp_path, name, mode):
        color = 3 if mode == "P" else (200, 30, 30, 128)[:len(mode)]
        Image.new(mode, (1200, 600), color).save(tmp_path / name)

        worker.save(worker.render(tmp_path / name, "image/any", 400, PIXELS), tmp_path / "out.jpg")

        with Image.open(tmp_path / "out.jpg") as thumbnail:
            assert thumbnail.format == "JPEG" and thumbnail.mode == "RGB" and thumbnail.size == (400, 200)

    def test_transparency_becomes_white(self, tmp_path):
        Image.new("RGBA", (600, 600), (0, 0, 0, 0)).save(tmp_path / "a.png")

        assert worker.render(tmp_path / "a.png", "image/png", 64, PIXELS).getpixel((30, 30)) == (255, 255, 255)

    def test_a_photo_taken_sideways_is_turned(self, tmp_path):
        photo = Image.new("RGB", (1200, 600), "blue")
        exif = photo.getexif()
        exif[0x0112] = 6
        photo.save(tmp_path / "a.jpg", exif=exif)

        assert worker.render(tmp_path / "a.jpg", "image/jpeg", 400, PIXELS).size == (200, 400)

    @pytest.mark.filterwarnings("ignore::PIL.Image.DecompressionBombWarning")
    def test_too_many_pixels_are_refused_before_decoding(self, tmp_path):
        Image.new("1", (8000, 8000)).save(tmp_path / "a.png")

        with pytest.raises((worker.Unreadable, Image.DecompressionBombError)):
            worker.render(tmp_path / "a.png", "image/png", 400, PIXELS)

    def test_a_rare_format_under_a_common_name_is_not_opened(self, tmp_path, monkeypatch):
        (tmp_path / "evil.jpg").write_bytes(
            b"%!PS-Adobe-3.0 EPSF-3.0\n%%BoundingBox: 0 0 100 100\n%%EndComments\nshowpage\n"
        )
        started = []
        monkeypatch.setattr(subprocess, "Popen", lambda *args, **_kwargs: started.append(args))

        with pytest.raises(OSError, match="cannot identify"):
            worker.render(tmp_path / "evil.jpg", "image/jpeg", 400, PIXELS)
        assert started == []


class TestFilms:
    @pytest.mark.parametrize("name, options", [
        ("a.mp4", ["-pix_fmt", "yuv420p"]),
        ("a.mov", ["-pix_fmt", "yuv420p"]),
        ("a.mkv", ["-pix_fmt", "yuv420p"]),
        ("a.webm", ["-c:v", "libvpx", "-deadline", "realtime"]),
        ("a.avi", ["-c:v", "mpeg4"]),
        ("a.ts", ["-c:v", "mpeg2video"]),
        ("a.mpg", ["-c:v", "mpeg2video", "-r", "25"]),
        ("a.flv", ["-c:v", "flv"]),
        ("a.wmv", ["-c:v", "wmv2"]),
        ("a.ogv", ["-c:v", "libtheora"]),
    ])
    def test_ordinary_containers(self, tmp_path, name, options):
        film(tmp_path / name, *options)

        assert worker.render(tmp_path / name, "video/any", 400, PIXELS).size == (400, 225)

    def test_a_film_shorter_than_a_second(self, tmp_path):
        film(tmp_path / "a.mp4", "-pix_fmt", "yuv420p", seconds="0.4")

        assert worker.render(tmp_path / "a.mp4", "video/mp4", 400, PIXELS).size == (400, 225)

    def test_a_manifest_named_mp4_does_not_open_another_film(self, tmp_path):
        (tmp_path / "victim").mkdir()
        (tmp_path / "attacker").mkdir()
        film(tmp_path / "victim" / "private.mp4", "-pix_fmt", "yuv420p", "-movflags", "+faststart")
        (tmp_path / "attacker" / "mine.mp4").write_text(MANIFEST, encoding="utf-8")

        with pytest.raises(worker.Unreadable, match="(?i)whitelist"):
            worker.render(tmp_path / "attacker" / "mine.mp4", "video/mp4", 400, PIXELS)

    def test_a_huge_frame_is_refused(self, tmp_path):
        film(tmp_path / "a.mkv", "-c:v", "mjpeg", "-frames:v", "1", size="8000x8000")

        with pytest.raises(worker.Unreadable):
            worker.render(tmp_path / "a.mkv", "video/x-matroska", 400, PIXELS)

    def test_both_attempts_fit_the_time_the_server_allows(self):
        import upload_server as us

        assert sum(seconds for _seek, seconds in worker.VIDEO_ATTEMPTS) + 3 < us.THUMB_GENERATION_TIMEOUT

    def test_ffmpeg_reads_only_the_local_file_and_has_limits(self, tmp_path):
        command = worker.video_command("ffmpeg", tmp_path / "a.mp4", "1", 400, PIXELS)
        before = command[:command.index("-i")]

        for option, value in (("-protocol_whitelist", "file"), ("-max_pixels", str(PIXELS)),
                              ("-format_whitelist", worker.VIDEO_CONTAINERS)):
            assert before[before.index(option) + 1] == value


class TestProcess:
    def test_exit_codes_and_reasons(self, tmp_path):
        thumbs = tmp_path / "thumbs"
        uploads = tmp_path / "uploads"
        thumbs.mkdir()
        uploads.mkdir()
        good, broken = uploads / "good.png", uploads / "private name.mp4"
        Image.new("RGB", (100, 100)).save(good)
        broken.write_bytes(b"\0" * 5000)

        done = run(good, "image/png", thumbs)
        assert (done.returncode, done.stderr) == (worker.DONE, "") and (thumbs / "out.jpg").is_file()
        (thumbs / "out.jpg").unlink()

        failed = run(broken, "video/mp4", thumbs)
        assert failed.returncode == worker.UNREADABLE
        assert 0 < len(failed.stderr) <= worker.MAX_REPORT_CHARS and "private" not in failed.stderr

        for refused in (
            run(good, "image/png", thumbs, max_bytes=10),
            run(good, "image/png", thumbs, max_edge=63),
            run(good, "text/plain", thumbs),
            run(good, "image/png", thumbs, uploads=thumbs),
            run(uploads / "absent.png", "image/png", thumbs),
        ):
            assert (refused.returncode, refused.stderr) == (worker.REFUSED, "")
        assert list(thumbs.iterdir()) == []

    def test_a_full_disk_is_not_blamed_on_the_picture(self, tmp_path, monkeypatch):
        frame = Image.new("RGB", (10, 10))

        def full(*_args, **_kwargs):
            raise OSError(28, "No space left on device")

        monkeypatch.setattr(frame, "save", full)

        with pytest.raises(worker.NotSaved, match="No space left"):
            worker.save(frame, tmp_path / "out.jpg")

    @pytest.mark.skipif(sys.platform == "win32", reason="rlimits are a Unix feature")
    def test_memory_and_time_are_limited(self):
        script = (
            "import resource, thumbnail_worker as w; w.limit_resources(1024);"
            "print(resource.getrlimit(resource.RLIMIT_AS)[0], resource.getrlimit(resource.RLIMIT_CPU)[0])"
        )
        result = subprocess.run([sys.executable, "-c", script], capture_output=True, text=True, check=True,
                                cwd=worker.Path(worker.__file__).parent)
        assert result.stdout.split() == [str(1024 * 1024 * 1024), str(worker.CPU_SECONDS)]
