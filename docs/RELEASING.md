# Releasing TryHackX Files

This checklist is for every tagged release. Run it from the repository root. A release must be
built from a reviewed commit, never directly from a working deployment directory containing
uncommitted runtime data.

## 1. Freeze the release scope

Before staging files:

1. finish the release notes and version update. The number appears in `src/config.php`
   (`APP_VERSION`), the fallback in `scripts/mail-worker.php`, `SERVER_VERSION` in
   `sidecar/config.py`, the first `## [x.y.z]` heading of `CHANGELOG.md` and the sentences in
   `docs/MIGRATION.md`, `docs/P24.md` and `docs/ROADMAP.md`; `scripts/check-repository-policy.php`
   fails when they disagree. Also state the schema version in `docs/MIGRATION.md` and describe any
   change to `scripts/*.service` or `requirements-lock.txt` there, because the operator applies
   those with `FILEHOST_UNITS_ONLY=1 bash scripts/install-debian.sh` and a rebuilt `venv/`;
2. make `LICENSE`, the README license section and package metadata agree;
3. identify the copyright holder and an approved commercial-licensing contact channel;
4. preserve the licenses and notices of bundled third-party components;
5. back up the database, `config/config.local.php`, `data/` and `uploads/` outside the
   repository;
6. keep one version in `CHANGELOG.md`: the new section replaces the one of the previous release. Facts that stay
   true belong in the guides, not there.

Never publish an installation key, database credentials, sessions, payment credentials, uploaded
files, thumbnails, advertisements or logs. Do not use `git clean -fdx` or `git clean -fdX` in an
installed TryHackX Files tree: both commands can erase ignored production state.

Then compare the locked libraries with the public list of known holes:

```bash
python3 scripts/check-known-vulnerabilities.py
```

GitHub does the same every Monday (**Actions → Known holes in libraries**) and sends a mail when something
turns up. It stops doing so after 60 days without a commit, until somebody switches the workflow on again.
Neither covers `ffmpeg`, which comes from the system: check that the server has the current version.

## 2. Remove only reproducible local artifacts

The following cleanup is deliberately allowlisted. It does not touch `config/`, `data/` or
`uploads/`.

PowerShell:

```powershell
$releaseCachePaths = @(
    '.ruff_cache',
    '.pytest_cache',
    '__pycache__',
    'tests/python/__pycache__',
    'tests/php/.phpunit.cache',
    'src/data',
    'tools/phpunit.phar'
)

foreach ($releaseCachePath in $releaseCachePaths) {
    if (Test-Path -LiteralPath $releaseCachePath) {
        Remove-Item -LiteralPath $releaseCachePath -Recurse -Force
    }
}

Get-ChildItem -LiteralPath 'tests/php' -Directory -Force |
    Where-Object { $_.Name -like '.tmp-data-*' -or $_.Name -like '.tmp-uploads-*' } |
    Remove-Item -Recurse -Force
```

Debian/Bash:

```bash
rm -rf -- \
  .ruff_cache .pytest_cache __pycache__ tests/python/__pycache__ \
  tests/php/.phpunit.cache src/data tools/phpunit.phar

find tests/php -mindepth 1 -maxdepth 1 -type d \
  \( -name '.tmp-data-*' -o -name '.tmp-uploads-*' \) \
  -exec rm -rf -- {} +
```

`vendor/` and `venv/` are ignored and reproducible. They may remain for local testing; deleting
them is optional and requires reinstalling dependencies. Keep the tracked `tools/.gitkeep` file so
CI and the documented PHPUnit download command have a destination in a fresh clone.

## 3. Prove that private paths are ignored

PowerShell:

```powershell
$privatePaths = @(
    '.env',
    '.env.production',
    'config/config.local.php',
    'scripts/filehost-env.bat',
    'data/.appkey',
    'data/install.lock',
    'uploads/example-private-file.bin'
)

foreach ($privatePath in $privatePaths) {
    git check-ignore -q -- $privatePath
    if ($LASTEXITCODE -ne 0) {
        throw "Private path is not ignored: $privatePath"
    }
}
```

Debian/Bash:

```bash
for private_path in \
  .env .env.production config/config.local.php scripts/filehost-env.bat \
  data/.appkey data/install.lock uploads/example-private-file.bin
do
  git check-ignore -q -- "$private_path" || {
    echo "Private path is not ignored: $private_path" >&2
    exit 1
  }
done
```

The public protection files are intentional exceptions and must remain trackable:

- `data/.htaccess` and `data/index.php`;
- `uploads/.htaccess` and `uploads/index.php`.

Use `git status --short --ignored` to inspect both the release candidates and ignored local state.
A large ignored `uploads/` directory is expected in an installed development instance; it must
not be staged or deleted as release cleanup.

## 4. Run the release gates

Run everything in [tests/README.md](../tests/README.md): the quick checks, PHPUnit on a fresh test database, pytest and
the page tests. A change of the schema also needs its entry in the contract snapshots described there, and an upgrade
of a copy of a real installation by [MIGRATION.md](MIGRATION.md).

The Docker job runs on GitHub and has to pass before the tag.

## 5. Stage and inspect the exact release

Stage only after the ignore checks and tests pass:

```text
git add --all
git status --short
git diff --cached --stat
git diff --cached --check
```

Review every staged path. In particular, the staged set must not contain:

- `.env` variants other than `.env.example`;
- `config.local.php` or `scripts/filehost-env.bat`;
- generated contents of `data/`, `uploads/` or `src/data/`;
- logs, database dumps, caches, `vendor/`, `venv/` or downloaded test tools.

Check staged file sizes. Investigate every unexpected file over 10 MiB before committing.

PowerShell:

```powershell
$largeStagedFiles = git diff --cached --name-only --diff-filter=ACMR |
    ForEach-Object {
        if (Test-Path -LiteralPath $_ -PathType Leaf) {
            $stagedItem = Get-Item -LiteralPath $_
            if ($stagedItem.Length -gt 10MB) {
                [PSCustomObject]@{
                    Path = $_
                    MiB = [math]::Round($stagedItem.Length / 1MB, 2)
                }
            }
        }
    }

$largeStagedFiles | Format-Table -AutoSize
if ($largeStagedFiles) { throw 'Unexpected large staged files require review.' }
```

Debian/Bash:

```bash
large_staged=0
while IFS= read -r staged_path; do
  [ -f "$staged_path" ] || continue
  staged_size=$(stat -c '%s' -- "$staged_path")
  if [ "$staged_size" -gt 10485760 ]; then
    printf '%s (%s bytes)\n' "$staged_path" "$staged_size" >&2
    large_staged=1
  fi
done < <(git diff --cached --name-only --diff-filter=ACMR)
[ "$large_staged" -eq 0 ]
```

Run `php scripts/check-repository-policy.php` once more against the final staged working tree.

## 6. Publish the commit, then the tag

Verify the author identity that Git will embed permanently in public history. If the personal
mailbox must stay private, use the exact GitHub-provided `noreply` address from **GitHub
Settings -> Emails**; do not invent or guess the numeric form:

```text
git config --local --get user.name
git config --local --get user.email
```

Create and push the release commit first:

```text
git commit -m "Prepare TryHackX Files X.Y.Z"
git push origin main
```

Wait until the CI run of that push to `main` has passed completely, the Docker smoke included
(the Actions tab, or `gh run watch`). Pushing the tag together with `main` only starts a second,
identical run and gives no verdict before the tag exists, so tag afterwards, from that exact
commit:

```text
git tag -a vX.Y.Z -m "TryHackX Files X.Y.Z"
git push origin vX.Y.Z
```

Only the newest release is supported ([SECURITY.md](../SECURITY.md)), so only its tag is kept.
Publish a GitHub Release from the new tag with the text of the version's section in `CHANGELOG.md`, then
delete the previous release and tag:

```text
gh release create vX.Y.Z --verify-tag --title "TryHackX Files X.Y.Z" --notes-file notes.md
gh release delete vA.B.C --yes
git tag -d vA.B.C
git push origin --delete refs/tags/vA.B.C
```

Operators deploy the tagged source archive
(`https://github.com/TryHackX/TryHackX-Files/archive/refs/tags/vX.Y.Z.tar.gz`) or a checkout of
the tag, never a copy made from a live working directory. Security-relevant configuration and
migration steps belong in the changelog section and in [MIGRATION.md](MIGRATION.md).

Keep private vulnerability reporting (**Settings → Advanced Security**;
[SECURITY.md](../SECURITY.md) sends reporters there), Dependabot alerts and GitHub secret scanning
enabled. `main` is not branch-protected, so the green run before tagging is checked by hand. A
ruleset that requires the CI checks would enforce it; it has to name the job names in
`.github/workflows/ci.yml`, which change whenever the test matrix does.
