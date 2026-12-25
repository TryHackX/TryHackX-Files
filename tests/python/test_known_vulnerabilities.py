import importlib.util
import json
import urllib.error
from pathlib import Path

import pytest

SCRIPT = Path(__file__).resolve().parents[2] / "scripts/check-known-vulnerabilities.py"
spec = importlib.util.spec_from_file_location("check_known_vulnerabilities", SCRIPT)
check = importlib.util.module_from_spec(spec)
spec.loader.exec_module(check)

HOLE = {
    "id": "GHSA-1", "summary": "A picture runs code.",
    "affected": [
        {"package": {"name": "Pillow"}, "ranges": [
            {"type": "ECOSYSTEM", "events": [{"introduced": "0"}, {"fixed": "12.3.0"}]},
            {"type": "GIT", "events": [{"fixed": "abc123"}]},
        ]},
        {"package": {"name": "another"}, "ranges": [{"type": "ECOSYSTEM", "events": [{"fixed": "9.9"}]}]},
    ],
}


def answers(monkeypatch, vulnerable, holes):
    asked = []

    def ask(path, question=None):
        if question is None:
            return holes[path.removeprefix("/vulns/")]
        asked.extend(question["queries"])
        return {"results": [
            {"vulns": [{"id": i} for i in vulnerable.get(q["package"]["name"], ())]} if q["package"]["name"] in vulnerable else {}
            for q in question["queries"]
        ]}

    monkeypatch.setattr(check, "ask", ask)
    return asked


def test_every_locked_library_is_asked_about(monkeypatch, capsys):
    asked = answers(monkeypatch, {}, {})
    assert check.main() == 0
    names = {(q["package"]["name"], q["package"]["ecosystem"]) for q in asked}
    assert {("pillow", "PyPI"), ("pytest", "PyPI"), ("phpstan/phpstan", "Packagist")} <= names
    assert all(q["version"][0].isdigit() for q in asked)
    composer = json.loads((SCRIPT.parent.parent / "composer.lock").read_text(encoding="utf-8"))
    assert sum(q["package"]["ecosystem"] == "Packagist" for q in asked) == len(composer["packages"] + composer["packages-dev"])
    assert "0 known holes" in capsys.readouterr().out


def test_a_hole_is_named_with_the_version_that_closes_it(monkeypatch, capsys):
    answers(monkeypatch, {"pillow": ["GHSA-1", "GHSA-2"]}, {"GHSA-1": HOLE, "GHSA-2": {"id": "GHSA-2", "withdrawn": "2026-01-01"}})
    assert check.main() == 1
    out = capsys.readouterr().out
    assert out.count("::error") == 1
    assert "GHSA-1 A picture runs code. Fixed in: 12.3.0" in out

    monkeypatch.setitem(check.ACCEPTED, "GHSA-1", "not used here")
    assert check.main() == 0


def test_what_was_accepted_is_still_not_used():
    root = SCRIPT.parent.parent
    files = [root / "upload_server.py", root / "scripts/thumbnail_worker.py", *root.glob("sidecar/*.py")]
    code = "".join(file.read_text(encoding="utf-8") for file in files)
    assert "GHSA-rr9w-vmjp-9cg9" not in check.ACCEPTED or "ImageMath" not in code


@pytest.mark.parametrize("problem", [urllib.error.URLError("no network"), TimeoutError(), ValueError("not JSON")])
def test_silence_is_not_good_news(monkeypatch, capsys, problem):
    def ask(_path, _question=None):
        raise problem

    monkeypatch.setattr(check, "ask", ask)
    assert check.main() == 2
    assert "could not be read" in capsys.readouterr().err
