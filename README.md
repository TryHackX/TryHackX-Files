<div align="center">

# TryHackX Files

**A fast, self-hosted file sharing application.**

[Repository](https://github.com/TryHackX/TryHackX-Files) ·
[TryHackX on GitHub](https://github.com/TryHackX)

PHP handles sessions, the administration panel and business logic. A loopback-only asynchronous
Python service streams files directly to disk and serves downloads without loading whole objects
into memory.

![PHP](https://img.shields.io/badge/PHP-8.1%2B-777BB4?logo=php&logoColor=white)
![Python](https://img.shields.io/badge/Python-3.11%2B-3776AB?logo=python&logoColor=white)
![MySQL](https://img.shields.io/badge/MySQL%208.0.1%2B%20%7C%20MariaDB%2010.6%2B-4479A1?logo=mysql&logoColor=white)
![Platform](https://img.shields.io/badge/Windows%20%7C%20Debian-informational)
![License](https://img.shields.io/badge/license-PolyForm%20Noncommercial%201.0.0-blue)
[![Donate: XMR · BTC · ETH](https://img.shields.io/badge/donate-XMR%20%C2%B7%20BTC%20%C2%B7%20ETH-f26822.svg)](#support-the-project)

</div>

## Support the project

TryHackX Files is written and maintained in spare time, and anybody may use it for noncommercial purposes. If it is useful
to you, please consider a donation: it pays for the server and keeps new releases coming. Any amount helps. Thank you!

<table>
  <thead>
    <tr><th>Currency</th><th>Network</th></tr>
  </thead>
  <tbody>
    <tr><td><b>Monero</b> (XMR)</td><td>Monero</td></tr>
    <tr><td colspan="2"><code>45hvee4Jv7qeAm6SrBzXb9YVjb8DkHtFtFh7qkDMxS9zYX3NRi1dV27MtSdVC5X8T1YVoiG8XFiJkh4p9UncqWGxHi4tiwk</code></td></tr>
    <tr><td><b>Bitcoin</b> (BTC)</td><td>Bitcoin (on-chain)</td></tr>
    <tr><td colspan="2"><code>bc1qncavcek4kknpvykedxas8kxash9kdng990qed2</code></td></tr>
    <tr><td><b>Ethereum</b> (ETH)</td><td>Ethereum (mainnet)</td></tr>
    <tr><td colspan="2"><code>0xa3d38d5Cf202598dd782C611e9F43f342C967cF5</code></td></tr>
  </tbody>
</table>

Send each coin only over the network named beside it. A transfer over a different network may never arrive. The same
addresses are on the home page of [tracker.tryhackx.org](https://tracker.tryhackx.org/), so you can compare each one with
a second source before you send.

## Features

- streamed multi-file drag-and-drop uploads with progress and guest deletion tokens;
- bounded-memory full and Range downloads which remain interruptible by an administrator;
- accounts, e-mail/admin activation, password recovery and e-mail changes;
- optional persistent sign-in with a per-device rotating token, a device list the owner can
  revoke, and a separate password window in front of the panel;
- files, collections and on-the-fly ZIP downloads;
- per-group storage, retention, bandwidth and renewable download-transfer allowances (guest
  usage is accounted by IP);
- granular staff permissions for reports, destructive moderation, traffic, audit, Premium
  metrics/payments/subscribers/refunds and advertising review/refunds/management/packages;
- permanent full access for every administrator account, including the installer-created owner;
- two-factor authentication, API keys, webhooks and durable notifications/e-mail outbox;
- abuse reporting, IP/e-mail/name bans and maintenance mode;
- a trash for deleted files, with restoring in the panel for the staff and for the accounts themselves;
- automatic retention, quota enforcement, payment reconciliation and cleanup;
- image/video thumbnails with resource caps;
- PL, EN, ES and ZH application translations plus validated custom JSON languages;
- free Font Awesome icons, or those of the operator's own Font Awesome 6 or 7 package (Pro included), added in
  the panel or with `scripts/icon-pack.php`;
- Premium plans and paid advertising;
- per-plan control over which enforced limits appear on each Premium card;
- tri-state sorting across panel tables, with server-side multi-column sorting for paged file and
  user lists and Shift-click priorities;
- built-in PayU and Przelewy24 server-side checkout with a shared idempotent ledger;
- receipts/invoices shared by Premium and Advertising: editing either settings panel changes the
  same seller/prefix/footer/enabled configuration;
- advertising zones, review queue, packages, statistics and image previews;
- administration broadcast messages through in-app, standard HTML e-mail or sanitized custom HTML;
- fail-closed English web installer;
- Windows launchers, native Debian systemd services and a Docker Compose option that CI installs
  and exercises end to end.

## Screenshots

*Version 2.83.3 with made-up files and accounts. Click a picture to see it in full size.*

<table>
  <tr>
    <td width="50%" valign="top">
      <a href="docs/images/upload.webp"><img src="docs/images/upload.webp" alt="The home page: files being uploaded, the options for new files and the finished links" width="100%"></a>
      <p align="center"><em>The home page. A password, an end date and a download limit are set before the upload, and every
      file gets a short link, a QR code and a delete token.</em></p>
    </td>
    <td width="50%" valign="top">
      <a href="docs/images/download.webp"><img src="docs/images/download.webp" alt="The page of a file with the preview of a picture" width="100%"></a>
      <p align="center"><em>The page behind a link, with a preview of pictures, films, sound, PDF and text.</em></p>
      <a href="docs/images/drop-box.webp"><img src="docs/images/drop-box.webp" alt="A drop box: a page where people without an account put files for its owner" width="100%"></a>
      <p align="center"><em>A drop box: people without an account put files straight on yours.</em></p>
    </td>
  </tr>
  <tr>
    <td width="50%" valign="top">
      <a href="docs/images/my-files.webp"><img src="docs/images/my-files.webp" alt="My files in the panel, three of them ticked" width="100%"></a>
      <p align="center"><em>My files: search, filters, and options of many files at once.</em></p>
    </td>
    <td width="50%" valign="top">
      <a href="docs/images/dashboard.webp"><img src="docs/images/dashboard.webp" alt="The dashboard of the panel: the state of the service, traffic and the most downloaded files" width="100%"></a>
      <p align="center"><em>The dashboard: does every part of the service work, traffic, what is downloaded most.</em></p>
    </td>
  </tr>
  <tr>
    <td width="50%" valign="top">
      <a href="docs/images/settings.webp"><img src="docs/images/settings.webp" alt="Settings of the groups in the light theme" width="100%"></a>
      <p align="center"><em>Settings, here the limits and permissions of groups, in the light theme.</em></p>
    </td>
    <td width="50%" valign="top">
      <a href="docs/images/phone.webp"><img src="docs/images/phone.webp" alt="Three screens on a phone: the page of a file, a collection and the dashboard" width="100%"></a>
      <p align="center"><em>On a phone: a file, a collection and the dashboard.</em></p>
    </td>
  </tr>
</table>

## Architecture

```text
Browser
  ├─ pages and browser API ──> Apache + PHP ──> MySQL
  │                                  └─> durable mail outbox ──> PHP mail worker
  └─ upload/download/ZIP/thumb ──> Apache proxy ──> Python :8001 ──> private storage
```

| Component | Technology |
|---|---|
| Web backend | PHP 8.1+, PDO and sessions |
| Transfer server | Python 3.11+, FastAPI, uvicorn, aiofiles and aiomysql |
| Database | MySQL 8.0.1+ or MariaDB 10.6+ |
| HTTP server | Apache 2.4 with `mod_proxy`, `mod_proxy_http`, `mod_rewrite`, `headers` |

The database prefix is configurable (default `fh_`). Migrations run under a global lock and
publish readiness only after the full schema contract passes. Python accepts transfers only
against the exact supported schema version.

## Installation

### Requirements

- PHP 8.1+ with `pdo_mysql`, `curl`, `mbstring`, `openssl`, `xml` (class `DOMDocument`: messages to all users
  written in HTML), preferably `fileinfo`, `gd` (with WebP) for cropping advertisement banners and `zip` for
  adding icon packages;
- MySQL 8.0.1+ or MariaDB 10.6+: the e-mail outbox uses `SELECT ... FOR UPDATE SKIP LOCKED`,
  which older servers reject. CI runs MySQL 8.4 and MariaDB 10.11, 11.4 and 11.8; older ones are accepted
  but not tested;
- Python 3.11+;
- Apache 2.4 with the modules listed above.

Place the project outside the public document root and set the virtual host `DocumentRoot`
exactly to the `public/` subdirectory. Configuration, storage, scripts and source code must never
be served directly.

### Windows / WampServer

The supported launch points are:

```bat
scripts\start-upload-server.bat
scripts\start-mail-worker.bat
```

The first script creates `venv`, installs hash-verified dependencies from
`requirements-lock.txt` (again whenever an upgrade changes that file) and starts the loopback server on
port 8001. Do not start a second copy of `upload_server.py`.

For production-like use, run both commands through Windows services or Task Scheduler. To enable
minimal logging for both launchers, copy the local environment template once:

```bat
copy scripts\filehost-env.bat.example scripts\filehost-env.bat
```

The example already contains `FILEHOST_MINIMAL_LOGS=1`. The copied file is ignored by Git.

### Debian 12/13 without Docker

```bash
sudo bash scripts/install-debian.sh
```

Then configure the Apache virtual host, complete the web installer and start the systemd units.
The full procedure is in [docs/DEBIAN.md](docs/DEBIAN.md). A later release that changes the units
is applied with `sudo FILEHOST_UNITS_ONLY=1 bash scripts/install-debian.sh`, which keeps the
installation's service account and touches nothing but the units.

### Web installer

Before the first request, configure these variables for the PHP/Apache process:

```text
FILEHOST_INSTALL_TOKEN=<unique random secret, at least 32 characters>
FILEHOST_INSTALL_ALLOW_IPS=<operator IP or a narrow CIDR; loopback is allowed by default>
```

Generate a secret with `openssl rand -hex 32`, open `/install.php`, enter that secret and complete
the English wizard:

1. environment checks;
2. database connection;
3. canonical URL and first administrator;
4. schema/configuration publication.

The secret can be claimed by one IP-bound session for at most one hour. Successful setup writes
`config/config.local.php` and `data/install.lock`; either file closes the installer. Remove the
bootstrap environment variables after setup.

An installation that stopped half-way (a closed browser, a lost session, a restarted server) can be
started again: delete `data/install.bootstrap.claim`, open `/install.php` and go through the wizard
once more with the same database and administrator. The error log of PHP says when that file, or
an address missing from `FILEHOST_INSTALL_ALLOW_IPS`, is the reason for a "Not found".

Reinstallation is an offline recovery operation: stop services, back up database/storage/config,
then move installer state out of the project deliberately. The wizard never overwrites an
existing local configuration. A database that already belongs to an installation keeps its accounts
and settings, and only missing settings are added. The wizard makes a new `APP_SECRET_KEY`: put the
old one back into `config/config.local.php`, or type the SMTP, CAPTCHA and payment keys again.

## Configuration

The installer creates the untracked private file `config/config.local.php`:

```php
define('DB_HOST', 'localhost');
define('DB_USER', 'filehost');
define('DB_PASS', 'replace-me');
define('DB_NAME', 'filehost');
define('DB_PREFIX', 'fh_');
define('APP_CANONICAL_URL', 'https://files.example.com');
```

The canonical URL is mandatory and protects redirects, security e-mails and origin validation. A request
whose scheme, host or port differs from it gets **421 Misdirected Request**.

Behind a reverse proxy that ends HTTPS every request arrives as plain HTTP, so the whole site answers 421
until the proxy is named in the same file:

```php
define('TRUSTED_PROXIES', '172.18.0.1');
```

List the exact addresses your proxy connects from, separated by commas; ranges do not work. Name only your
own proxy: whoever is on this list can claim any visitor address. The proxy has to send
`X-Forwarded-Proto: https` and the original `Host`. With Docker see [docs/DOCKER.md](docs/DOCKER.md).

Database secrets are encrypted with a stable `APP_SECRET_KEY` of at least 32 bytes. Production
should supply it through a secret manager or preserve the installer-generated value. Back it up:
loss or uncoordinated rotation makes encrypted settings unreadable. The file fallback
`data/.appkey` is allowed only in an explicit development/local/test environment.

Application limits, mail, moderation, payments, ads, retention and cleanup are configured in the
administration panel. Python refreshes database-backed settings automatically.

### Minimal logs

This is an operating-system environment variable, not a PHP setting and not a line in
`upload_server.py`:

```text
FILEHOST_MINIMAL_LOGS=1
```

On Windows, put it in the ignored `scripts\filehost-env.bat` described above. On Debian, set it
in `/etc/default/filehost` and restart both systemd services. In Docker only, place it in `.env`.

It silences routine messages about the start, downloads and mail batches. Warnings and errors remain.
Requests are logged by Apache, never by the upload server.

### Other environment variables

Operating-system environment variables. Where to set them depends on who reads them:

- on Debian, `/etc/default/filehost` reaches the two systemd services (the upload server, with the
  cleanup it may run, and the mail worker); web PHP gets its environment from the Apache service
  or, with PHP-FPM, from `env[...]` lines in the site's pool;
- on Windows, `scripts\filehost-env.bat` reaches the two launchers, not WampServer's Apache;
- in Docker, `.env` only fills in `docker-compose.yml`, which passes every variable below to the
  whole container.

| Variable | Default | Read by | Effect |
|---|---|---|---|
| `FILEHOST_DB_POOL_MAX` | `20` | upload server | Size of its database connection pool (5-100). |
| `FILEHOST_DB_ACQUIRE_TIMEOUT` | `10` | upload server | Seconds a request waits for a free pooled connection before it is answered with 503 (1-120). |
| `FILEHOST_IO_THREADS` | `64` | upload server | Threads for the file I/O of all transfers (8-256). |
| `FILEHOST_THUMB_WORKERS`, `FILEHOST_THUMB_MAX_INPUT_BYTES`, `FILEHOST_THUMB_MAX_SOURCE_PIXELS`, `FILEHOST_THUMB_MAX_MEMORY_MB` | see `.env.example` | upload server | Caps for the thumbnail workers that parse untrusted media. |
| `FILEHOST_DOWNLOAD_LEASE_SECONDS` | `120` | upload server | Lease for interrupted-download recovery (5-600). |
| `APP_ENV` | `production` | PHP, web and CLI | Only `dev`, `development`, `local` or `test` allow the file fallback `data/.appkey` for `APP_SECRET_KEY`; keep the default on a real installation and supply the key explicitly. Set it for web PHP as well as for the services, or the two disagree about the key. |

`FILEHOST_SERVICE_USER`, `FILEHOST_SERVICE_GROUP`, `FILEHOST_PHP_SAPI`, `FILEHOST_INSTALL_DB`,
`FILEHOST_UNITS_ONLY` and `FILEHOST_CHANGE_ACCOUNT` are switches of the Debian installer, given on
its command line (`sudo FILEHOST_UNITS_ONLY=1 bash scripts/install-debian.sh`); in
`/etc/default/filehost` they do nothing. See [docs/DEBIAN.md](docs/DEBIAN.md).

### E-mail outbox worker

The mail worker is not Postfix and does not replace it. TryHackX Files commits outgoing messages to a
durable database outbox; the worker claims those rows and hands each message to the configured
transport. Postfix alone does not poll the TryHackX Files database, so the worker is required for
queued application e-mail.

**Settings → E-mail → Sending method** offers three transports:

| Method | Submission | Use it when |
| --- | --- | --- |
| PHP `mail()` (local sendmail) | the `sendmail_path` binary | shared hosting, where only `mail()` is available |
| Local mail server | SMTP to `127.0.0.1:25` | this host runs Postfix, Exim or another MTA |
| SMTP (external server) | SMTP to the configured relay | mail leaves through a provider |

Prefer **Local mail server** over `mail()` wherever a mail server runs on the same machine; in the sandbox of
the mail service `mail()` cannot work with Postfix. Why, how to loosen the sandbox, and how to run the worker
from cron instead: [docs/DEBIAN.md](docs/DEBIAN.md#5-start-services).

### Cleanup

The upload server runs the shared cleanup job every 15 minutes on a new installation
(**Settings → System**). It expires tokens, recovers abandoned leases, enforces quotas and retention,
reconciles payments, sends warnings and purges expired quarantine objects. Every step runs on its own; the
panel shows which one failed. To run it from cron instead, see
[docs/DEBIAN.md](docs/DEBIAN.md#6-cleanup-and-health).

Maintenance scripts always run as the service account (`sudo -u www-data php scripts/...`), never as root:
what a script creates as root can no longer be read by the upload service. The scripts that write files refuse
root and print the command to use.

## Payments and sales documents

PayU and Przelewy24 are native server-side providers. Saving a configured built-in provider makes
it active for both Premium plans and Advertising checkout. A payment grants a product only after
provider authentication, exact amount/currency correlation and idempotent fulfillment.

Przelewy24 additionally performs the provider-mandated transaction verification after a signed
notification. Refund acceptance is asynchronous and remains `REFUNDING` until the signed result.
See [docs/P24.md](docs/P24.md) for the protocol and pending merchant-sandbox checklist.

Receipt/invoice settings are deliberately one shared configuration. The Premium and Advertising
settings pages render and update the same database values, with an explicit note in both places.

## Permissions

Administrators implicitly hold every known permission and cannot be restricted by their group.
The installer-created owner account cannot be demoted, deactivated or deleted.
Each account has one plan/limits group. Selecting the `moderator` role automatically adds the
non-deletable Moderator system group as a second assignment. It contributes permissions and a
complete limit profile, but never replaces the account's plan or Premium expiry. Enforcement
combines both profiles and uses the more favourable file, storage, speed, concurrency, transfer
and retention allowance. A moderator can therefore buy Premium and the user list shows both
Moderator and the purchased plan group. Ordinary users never receive staff-only capabilities,
and administrators implicitly hold them all.

Configure the Moderator group's shared permissions in **Settings → Groups**. In
**Users → Manage user**, selecting or removing the `moderator` role attaches or clears that group
automatically; the separate group action continues to select the account's plan/limits group.
Parent dependencies are enforced when saving, for example:

- resolving/deleting reported files requires report visibility;
- Premium refunds require payment-ledger visibility;
- advertising refunds require advertising approval access.

Controllers and declarative route policy re-check every capability; hiding a tab is not the
security boundary.

Username, e-mail and new-password length policy is configured in **Settings → Security → Access
Control**. New credentials use those values immediately. Sign-in and current-password
verification retain bounded legacy maxima so lowering a creation policy cannot lock out an
existing account.

## Repository layout

```text
public/                 only Apache DocumentRoot; pages, browser API and assets
src/                    application bootstrap, repositories, controllers and views
config/                 private installation configuration
docs/                   deployment, storage, migration, releases and roadmap
docker/                 optional image, Apache and Supervisor configuration
scripts/                workers, cleanup, integrity checks and Debian installer
tests/                  PHPUnit, pytest, Node and smoke tests
upload_server.py        FastAPI upload/download service: its start and list of addresses
sidecar/                the parts of that service: uploads, downloads, ZIPs, thumbnails, webhooks
requirements-lock.txt   hash-locked Python runtime dependencies
uploads/                private runtime file bytes
data/                   private runtime state and generated cache
```

## Documentation

- [Native Debian deployment](docs/DEBIAN.md)
- [Upgrade and rollback](docs/MIGRATION.md)
- [Storage and multi-disk layout](docs/STORAGE.md)
- [API for programs and ShareX](docs/API.md)
- [Payments and advertising: rules of the code](docs/PAYMENTS.md)
- [Places in the code that are easy to break](docs/PITFALLS.md)
- [Przelewy24 integration](docs/P24.md)
- [Tests](tests/README.md)
- [Release procedure](docs/RELEASING.md)
- [Docker status and usage](docs/DOCKER.md)
- [Open roadmap](docs/ROADMAP.md)
- [Security policy](SECURITY.md)
- [Licensing overview](LICENSING.md)
- [Contribution policy](CONTRIBUTING.md)

## Security

- bcrypt password hashing and hashed capability tokens;
- prepared PDO statements;
- explicit CSRF protection and fresh-authentication checks for sensitive browser actions;
- strict canonical-origin validation and CSP on major surfaces;
- encrypted stored secrets;
- signed and idempotent payment callbacks;
- storage outside the web root with manifest/checksum validation;
- fail-closed installer and schema readiness;
- role plus capability checks for every delegated moderation endpoint.

Report vulnerabilities privately as described in [SECURITY.md](SECURITY.md).

## License

TryHackX Files is source-available under the
[PolyForm Noncommercial License 1.0.0](LICENSE). Noncommercial use is permitted under that
license; commercial use requires a separate written agreement with the project owner.

See [LICENSING.md](LICENSING.md) for the licensing overview and
[THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md) for components that remain under their own terms.
