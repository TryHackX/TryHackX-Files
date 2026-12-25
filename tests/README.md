# Tests

The project has independent PHP, Python and browser-JavaScript suites, all used by
[CI](../.github/workflows/ci.yml). Do not hard-code test/assertion counts in documentation; the
current runner output is authoritative.

CI covers PHP 8.1, 8.2, 8.4, 8.5 and 8.6 with MySQL 8.4 and MariaDB 10.11, 11.4 and 11.8 (the pairs are
listed in the workflow; 8.2 with MariaDB 10.11 is Debian 12, 8.6 with MariaDB 11.8 is the production
combination), plus Python 3.11, 3.13 and 3.14, and Node.js 24. Separate policy checks validate syntax, pinned action SHAs, lock hashes and agreement,
digest-pinned container bases, the release number in every file that states it, and common secret
formats. The database images of the test jobs are deliberately not pinned, so that a new patch release of MySQL or
MariaDB is tried as soon as it appears. They also check that each lock satisfies every name and version range of the
requirements file it was compiled from, and that the uv version below is the one
`requirements-dev.txt` pins.

## Quick checks

They need no database: PHP 8.1+, Python 3.11+, Node.js 20.10+ and Composer.

```bash
composer install --no-interaction --no-progress --prefer-dist --no-scripts
python -m venv venv
venv/bin/python -m pip install --require-hashes -r requirements-dev-lock.txt

php scripts/check-repository-policy.php
composer validate --strict
composer analyse
venv/bin/python -m ruff check .
venv/bin/python -m compileall -q upload_server.py sidecar scripts/thumbnail_worker.py tests/python
find public scripts src tests/php -type f -name '*.php' -print0 | xargs -0 -n1 php -l
node --test tests/js/*.test.js
bash tests/shell/install-debian-test.sh
bash tests/shell/gh-annotate-test.sh
```

On Windows the interpreter is `venv\Scripts\python.exe`, and PHP files are checked with
`Get-ChildItem public,scripts,src,tests/php -Recurse -Filter *.php | ForEach-Object { php -l $_.FullName }`.
Composer installs only the pinned analyser; the program itself has no Composer packages.

## PHPUnit

The suite covers repositories, HTTP/API controllers, declarative routes, permissions, migrations,
schema integrity, payments, advertising, notifications, quotas, concurrent leases and security
regressions. `HttpGatesTest` calls every API route over HTTP as a visitor and as an ordinary account,
and `fixtures/api-routes.json` lists who may call which route, so a new or changed route needs a
deliberate change there. Every run creates a freshly named database, builds/migrates the schema and deletes
only that guarded test database plus private temporary storage.

The PHPUnit line depends on the PHP version, and CI pins each phar by SHA-256 (the policy check
fails when a checksum used in the workflow is missing from this table):

| PHP | PHPUnit | SHA-256 |
|---|---|---|
| 8.1, 8.2 | 10.5.66 | `42bcac97bbf9fb1aecf5a7d6a1b37123a11e7e295458978f0e268999f6d9e50f` |
| 8.3, 8.4, 8.5, 8.6 | 12.5.39 | `cf9a68e3e294257fac2da235c2dcfef29efd90462cafd67941ef32f52142dfce` |

```bash
curl --fail --location --silent --show-error \
  --output tools/phpunit.phar \
  https://phar.phpunit.de/phpunit-12.5.39.phar
echo "cf9a68e3e294257fac2da235c2dcfef29efd90462cafd67941ef32f52142dfce  tools/phpunit.phar" \
  | sha256sum --check --strict
```

On Windows without `sha256sum`: `Get-FileHash tools\phpunit.phar -Algorithm SHA256`.

Linux/macOS/CI:

```bash
export ALLOW_DESTRUCTIVE_TEST_DB=YES
export TEST_DB_NONCE="$(php -r 'echo bin2hex(random_bytes(12));')"
export TEST_DB_NAME="filehost_local_test_${TEST_DB_NONCE}"
export TEST_DB_HOST=127.0.0.1
export TEST_DB_USER=filehost_test_runner
export TEST_DB_PASS='dedicated-test-password'
php tools/phpunit.phar -c tests/php/phpunit.xml
```

PowerShell:

```powershell
$env:ALLOW_DESTRUCTIVE_TEST_DB = 'YES'
$env:TEST_DB_NONCE = php -r "echo bin2hex(random_bytes(12));"
$env:TEST_DB_NAME = "filehost_local_test_$env:TEST_DB_NONCE"
$env:TEST_DB_HOST = '127.0.0.1'
$env:TEST_DB_USER = 'filehost_test_runner'
$env:TEST_DB_PASS = 'dedicated-test-password'
php tools/phpunit.phar -c tests/php/phpunit.xml
```

The account may work only with databases made for tests:

```sql
CREATE USER 'filehost_test_runner'@'localhost' IDENTIFIED BY 'dedicated-test-password';
GRANT ALL PRIVILEGES ON `filehost\_%test\_%`.* TO 'filehost_test_runner'@'localhost';
```

The nonce must be fresh hexadecimal text 16–64 characters long, and the database name must end
exactly in `_test_<nonce>`. The bootstrap reads configured production coordinates without
executing `config.local.php` and refuses the production database. For a server on another port set `TEST_DB_PORT` (for example
`3308`) or write the host as `127.0.0.1:3308`.

Two runs may share one checkout: the database, the storage folders and the folders of the test web
server all carry the nonce of their run. Failures that the tests cause on purpose are written to
`tests/php/.phpunit.cache/php-error.<pid>.log`; the path is printed at the end of the run, so
anything PHP prints on the screen is a real problem.

Every test class cleans up the tables it used and has to pass alone and in any order; one CI job
runs the suite with `--order-by=reverse`. Request-level tests extend `HttpTestCase`, which starts
one `php -S` server per class, gives every test its own client address and puts changed settings
back. `RepoTestCase::makeUser()` inserts an account with a cheap password hash; only tests of
registration and sign-in go through the real functions.

A change of the database is a new step in `src/includes/schema/MigrationSteps.php` and an entry in
`SchemaContracts.php`. `MigrationJournalTest` prints the value `Database::SCHEMA_CONTRACT` needs then,
and compares a database of the first public release (`fixtures/schema-62.txt`) after the upgrade with
a fresh one.

## pytest

```bash
python -m pip install --require-hashes -r requirements-dev-lock.txt
python -m pytest tests/python -q
```

The suite covers file-server helpers and asynchronous protocols including Range/throttling,
reservations, transfer settlement, heartbeat leases, interrupted streams and upload boundaries.

`test_real_database.py` runs the upload server against a real MariaDB or MySQL server. It uses the
variables of the PHPUnit section except the nonce and the name (a fresh guarded database is made and
dropped by `tests/python/database.php`), and needs `php` on PATH or its path in `PHP_BINARY`. Without
`TEST_DB_HOST` these tests are skipped; `REQUIRE_TEST_DB=1`, as in CI, makes that a failure.

`requirements.txt` and `requirements-dev.txt` are human-maintained inputs. The runtime and test
locks include all transitive versions and hashes. They are compiled **universally** with `uv`
(pinned in `requirements-dev.txt`), so one file installs on Windows and on Linux with Python
3.11 or newer: platform-specific packages carry environment markers (`uvloop` is installed only
where it exists, `colorama` only on Windows). A plain `pip-compile` run on one machine cannot do
that, which is how production once ended up without `uvloop`.

```bash
python -m pip install uv==0.14.0
uv pip compile requirements.txt --universal --python-version 3.11 --generate-hashes --upgrade \
  -o requirements-lock.txt
uv pip compile requirements-dev.txt requirements.txt --universal --python-version 3.11 \
  --generate-hashes --allow-unsafe --upgrade -o requirements-dev-lock.txt
```

Without `--upgrade` the existing pins are kept and only new requirements are resolved. A pin that
no longer satisfies its requirement (a raised floor) is resolved again, to the newest release. To
take one exact version instead, for example the one a Dependabot pull request proposes, add
`-P name==version` (`--upgrade-package`) per package; uv leaves that option out of the file
header. Then prove that the result still installs and agrees with itself:

```bash
python -m venv /tmp/lockcheck && /tmp/lockcheck/bin/python -m pip install --require-hashes \
  -r requirements-dev-lock.txt && /tmp/lockcheck/bin/python -m pip check
python -m ruff check . && python -m pytest tests/python -q
php scripts/check-repository-policy.php
```

(`venv\Scripts\python.exe` on Windows.) The policy check fails when the two files disagree on a
shared pin or a requirement is missing from the lock. Update locks in an explicit change and run
both full suites; `pydantic` and `pydantic-core` always move together because pydantic pins the
core exactly.

## Node

```bash
node --test tests/js/*.test.js
```

These tests cover security-sensitive DOM renderers, declarative dispatch, modular panel behavior
and regressions which do not require a browser process. They run the real scripts against one shared
page model: `support/mini-dom.js` (elements, selectors, events, an HTML parser) and
`support/page.js` (`createPage()` with a scripted API, storage and timers, `loadPanelModule()` for the
panel). A new test starts from those two instead of its own stand-in.

## Browser

```bash
FILEHOST_BROWSER_URL=http://localhost:8080 FILEHOST_BROWSER_USER=name FILEHOST_BROWSER_PASSWORD=password \
  node tests/browser/pages.js
```

Walks a running, disposable installation in headless Chrome at 390 and 1366 pixels: upload, link,
download, a collection with a password, signing in and the panel. It needs Node.js 20.10 or newer and
Chrome or Chromium (`CHROME_PATH` names another one), and no packages. It leaves files and a collection
behind, so never point it at a real site. CI runs it against the Docker stack.

## Shell

```bash
bash tests/shell/install-debian-test.sh
```

Checks what `scripts/install-debian.sh` keeps when it runs again (service account, PHP handler,
local database, rendered units, storage drop-in, runtime directories) against a fixture unit, with
the package and Apache queries stubbed. It installs nothing; the directory-mode checks run on
Linux only. CI runs it after ShellCheck.

## Docker E2E

The `docker-smoke` job builds empty volumes, goes through the browser installer step by step
(`tests/smoke/install-wizard.sh`), applies the settings of the test (`tests/smoke/ci-settings.php`),
restarts the stack and waits for both Apache and `/ready`. It then exercises upload/download
through Apache, forwarded client IP, no-oversell concurrency, interrupted full and Range bodies,
hard uvicorn termination, lease recovery and final integrity reports.

Without Docker on your computer leave this gate to GitHub Actions. On a disposable machine the same steps are in the
job `docker-smoke` of `.github/workflows/ci.yml`; `docker compose down --volumes` at the end deletes the data of the
stack, so never run it next to a real installation.
