# TryHackX Files with Docker Compose

> **Status: tested end to end in CI.** The `docker-smoke` job of
> [the CI workflow](../.github/workflows/ci.yml) builds the image from scratch for every pull
> request and every push to `main`, installs a fresh schema on empty volumes and runs uploads and
> downloads through Apache, interrupted full and Range transfers, a killed upload server, lease
> recovery and the integrity reports. A release is tagged only after it passes. The job runs on
> x86-64 Linux, so treat the first start on another architecture, or on volumes from an older
> release, as a deployment test.

The image and Compose model:

- Apache serves only `/app/public`;
- `.dockerignore` excludes host runtime data, configuration, secrets, Git and virtual
  environments;
- Apache modules cover rewrite and the loopback proxy to Python;
- Supervisor runs Apache, upload server, mail worker and cleanup as appropriate;
- configuration-dependent workers wait for web installation instead of restart-looping;
- Python and cleanup run as `www-data`;
- PHP/Python runtime dependencies are pinned or explicitly installed.

## Services

| Service | Contents | Published port |
|---|---|---|
| `app` | Apache + PHP and Python upload server under Supervisor | `${HTTP_PORT:-8080}` → 80 |
| `db` | MySQL 8.4 | internal only |

The image is built on the official `php:8.5-apache-trixie` (PHP 8.5 and Python 3.13 on Debian 13),
pinned by digest; Dependabot refreshes tag and digest. It starts from
`php.ini-production` plus `docker/php-overrides.ini` (errors to the container log, no
`X-Powered-By`, PHP uploads up to 8 MiB for advertisement banners; file uploads go to the
upload server) and `docker/apache-security.conf` (no Apache version banner), and its GD supports
JPEG, PNG, WebP and FreeType. The Python environment is installed from `requirements-lock.txt`
before the sources are copied, so editing code does not reinstall it.

Apache and Python share one container because the public rules proxy transfer, ZIP, thumbnail,
ShareX and QR routes to loopback `127.0.0.1:8001`. Python trusts forwarded client addresses only
from its loopback peer.

## First start

```bash
cp .env.example .env
$EDITOR .env
docker compose up -d --build
docker compose ps
docker compose logs -f app
```

Set unique database passwords, the exact public `FILEHOST_CANONICAL_URL`, a random
`FILEHOST_INSTALL_TOKEN` of at least 32 characters and a narrow
`FILEHOST_INSTALL_ALLOW_IPS`.

Open `http://localhost:8080/install.php`, enter the bootstrap secret, then use:

- database host: `db`, not `localhost`;
- database user/password/name: values from `.env`;
- canonical URL: the same value as `FILEHOST_CANONICAL_URL`.

The installer writes `config/config.local.php` to the `appconfig` volume. Before that file exists,
Apache serves the installer while Python and the mail worker wait. The `app` health check can be
unhealthy during installation. After completion:

```bash
docker compose restart app
docker compose ps
```

After the installation empty `FILEHOST_INSTALL_TOKEN` and `FILEHOST_INSTALL_ALLOW_IPS` in `.env` and run
`docker compose up -d app`; a plain restart keeps the old values.

### Behind a proxy that ends HTTPS

Without this step every page answers **421 Misdirected Request**. The setting is a line in
`config/config.local.php` inside the volume, not a variable in `.env`. Find the address the proxy connects from (the
first column of the Apache log), and add it:

```bash
docker compose logs --tail 5 app
docker compose exec --user www-data app sh -c \
  "printf \"define('TRUSTED_PROXIES', '%s');\\n\" 172.18.0.1 >> config/config.local.php"
```

The proxy has to send `X-Forwarded-Proto: https` and the original `Host`. Name only your own proxy: whoever is on
this list can claim any visitor address.

## Volumes and backups

- `uploads` → `/app/uploads`: stored user files;
- `appdata` → `/app/data`: thumbnails, banners of advertisements, languages added in the panel and installer
  state ([STORAGE.md](STORAGE.md) says what cannot be made again);
- `appconfig` → `/app/config`: private local configuration;
- `db_data`: MySQL data.

Quarantine retention can temporarily require an additional copy of deleted file bytes. A custom
`FILE_QUARANTINE_PATH` requires its own mount and backup.

### Making a copy

Switch maintenance mode on (**Settings → General**) and wait until the dashboard shows no running uploads.
Then, in the folder with `docker-compose.yml`:

```bash
umask 077
mkdir -p backup
docker compose exec -T db sh -c \
  'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mysqldump -uroot --single-transaction --routines --triggers "$MYSQL_DATABASE"' \
  > backup/database.sql
docker compose run --rm --no-deps -T --user root --entrypoint tar app \
  -C /app -cf - uploads data config > backup/files.tar
tail -n 1 backup/database.sql
tar -tf backup/files.tar | grep -c '^uploads/.*[^/]$'
```

The first check has to print `-- Dump completed`, the second one the number of stored files with their manifests.
The copy holds the keys and the personal data of the site: keep it off the server and away from others.

### Restoring it

```bash
docker compose stop app
docker compose exec -T db sh -c \
  'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -uroot -e "DROP DATABASE \`$MYSQL_DATABASE\`; CREATE DATABASE \`$MYSQL_DATABASE\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"'
docker compose exec -T db sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mysql -uroot "$MYSQL_DATABASE"' < backup/database.sql
docker compose run --rm --no-deps -T --user root --entrypoint tar app -C /app -xf - < backup/files.tar
docker compose up -d app
```

Files uploaded after the copy stay in the volume without a row in the database; `check-storage-integrity.php` lists them.

Restoring only configuration or only installer state does not reopen setup: either an existing
configuration or lock closes the installer.

An installation that stopped half-way is started again after
`docker compose exec app rm -f data/install.bootstrap.claim`.

## Upgrading

1. Read the notes of the release in [CHANGELOG.md](../CHANGELOG.md) and make a copy as above.
2. Get the new release. In a clone of the repository:

   ```bash
   git fetch --tags
   git checkout vX.Y.Z
   ```

   Without Git, unpack the archive of the release over the folder. `.env` stays.
3. Build the image and start it. The volumes are kept:

   ```bash
   docker compose build --pull app
   docker compose up -d
   ```

4. Update the database and start the workers again:

   ```bash
   docker compose exec --user www-data app php scripts/migrate.php
   docker compose restart app
   ```

5. Run the commands of [Validation](#validation) and switch maintenance mode off.

To go back, check out the previous tag, build it, and restore the copy: old code does not work with a newer
database. The mail worker waits for the database by itself after a restart of the machine; after a long outage it
may need a few minutes to try again.

## Minimal logs and metrics

Set `FILEHOST_MINIMAL_LOGS=1` in `.env` to silence routine messages about the start, downloads and mail batches.
Warnings and errors remain, and Apache keeps logging requests.

`/metrics` is not publicly proxied. Scrape it inside the container:

```bash
docker compose exec app curl -s http://127.0.0.1:8001/metrics
```

For remote scraping set a token
(`docker compose exec --user www-data app php scripts/set-setting.php metrics_token VALUE`), add an explicit private
proxy route and send `Authorization: Bearer <token>`.

## Validation

```bash
docker compose ps
docker compose exec app curl --fail http://127.0.0.1:8001/ready
docker compose exec --user www-data app php scripts/check-db-integrity.php
docker compose exec --user www-data app php scripts/check-storage-integrity.php --json
```

`docker compose exec` runs as root unless `--user` says otherwise. Run the PHP scripts as
`www-data`, the account Apache and the workers use, so that nothing they write into the volumes
belongs to root.

Then upload and download a file through Apache, test a Range response and a collection ZIP.
The CI `docker-smoke` job performs a stricter isolated test, including client-IP forwarding, a second
request while the last allowed download runs, broken full/Range bodies, process termination and lease
recovery. Requests that start at the same moment are tested by `tests/python/test_real_database.py` on
MySQL 8.4 and MariaDB 10.11, 11.4 and 11.8.

`FILEHOST_DOWNLOAD_LEASE_SECONDS` accepts 5–600 seconds; keep the production default of 120.
The value 5 is only for isolated smoke tests.

Never commit `.env`, and never run `docker compose down --volumes` against production data.
