#!/usr/bin/env python3
"""Compare the locked libraries with the public list of known holes (https://osv.dev).

Exit code 0: nothing known, 1: a hole was found, 2: the list could not be read.
"""

import json
import re
import sys
import urllib.error
import urllib.request
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
API = "https://api.osv.dev/v1"
LOCKS = (("requirements-lock.txt", "PyPI"), ("requirements-dev-lock.txt", "PyPI"), ("composer.lock", "Packagist"))
# A hole that does not concern this application: its id and why.
ACCEPTED = {
    "GHSA-rr9w-vmjp-9cg9": "Pillow: only ImageMath, which nothing here uses.",
}


def locked(name: str, text: str) -> list[tuple[str, str]]:
    if name.endswith(".lock"):
        lock = json.loads(text)
        return [(p["name"], p["version"].lstrip("v")) for p in lock["packages"] + lock["packages-dev"]]
    return re.findall(r"^([A-Za-z0-9._-]+)==([^\s;\\]+)", text, re.MULTILINE)


def ask(path: str, question: dict | None = None) -> dict:
    data = None if question is None else json.dumps(question).encode()
    request = urllib.request.Request(API + path, data, {"Content-Type": "application/json"})
    with urllib.request.urlopen(request, timeout=30) as answer:
        return json.load(answer)


def fixed_in(hole: dict, package: str) -> str:
    versions = {
        event["fixed"]
        for affected in hole.get("affected", ())
        if affected.get("package", {}).get("name", "").lower() == package.lower()
        for span in affected.get("ranges", ())
        if span.get("type") != "GIT"
        for event in span.get("events", ())
        if "fixed" in event
    }
    return ", ".join(sorted(versions)) or "no version yet"


def holes(packages: dict[tuple[str, str, str], list[str]]) -> list[str]:
    asked = list(packages)
    answers = ask("/querybatch", {"queries": [
        {"package": {"name": name, "ecosystem": ecosystem}, "version": version} for name, version, ecosystem in asked
    ]})["results"]
    if len(answers) != len(asked):
        raise ValueError(f"asked about {len(asked)} libraries, got {len(answers)} answers")
    found = []
    for (name, version, _), answer in zip(asked, answers, strict=True):
        for entry in answer.get("vulns", ()):
            if entry["id"] in ACCEPTED:
                continue
            hole = ask("/vulns/" + entry["id"])
            if hole.get("withdrawn"):
                continue
            title = hole.get("summary") or hole.get("details", "").strip().split("\n")[0]
            files = ", ".join(packages[name, version, _])
            found.append(f"{name} {version} ({files}): {entry['id']} {title} Fixed in: {fixed_in(hole, name)}")
    return found


def main() -> int:
    packages: dict[tuple[str, str, str], list[str]] = {}
    for file, ecosystem in LOCKS:
        for name, version in locked(file, (ROOT / file).read_text(encoding="utf-8")):
            packages.setdefault((name, version, ecosystem), []).append(file)
    if not packages:
        print("No locked libraries were found.", file=sys.stderr)
        return 2
    try:
        found = holes(packages)
    except (urllib.error.URLError, TimeoutError, ValueError, KeyError) as problem:
        print(f"The list of known holes could not be read: {problem}", file=sys.stderr)
        return 2
    for line in found:
        print(f"::error title=A library with a known hole::{line}")
    print(f"{len(packages)} libraries checked, {len(found)} known holes.")
    return 1 if found else 0


if __name__ == "__main__":
    sys.exit(main())
