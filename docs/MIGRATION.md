# Upgrading an existing TryHackX Files installation

This guide upgrades a running installation to **2.83.0**, database schema **68**. It works from any
older release: all missing database steps run in one go. Containers have their own guide,
[DOCKER.md](DOCKER.md).

The commands are for Debian and Ubuntu with the program in `/var/www/filehost`. Paste them in the
order given. Section 5 has the way back, section 6 is for Windows.

## 1. What the new release needs

- PHP 8.1+ with `pdo_mysql`, `curl`, `mbstring`, `openssl`, `xml` and preferably `fileinfo`;
- Python 3.11+;
- MySQL 8.0.1+ or MariaDB 10.6+ (the e-mail outbox needs `FOR UPDATE SKIP LOCKED`);
- Apache 2.4 with `proxy`, `proxy_http`, `rewrite`, `headers` and preferably `expires`;
- a virtual host whose `DocumentRoot` is exactly `public/`;
- free disk space for the copy made in section 2.

Read the **Upgrade notes** of the release in [CHANGELOG.md](../CHANGELOG.md) before you start.

## 2. Make a copy

The dump holds password digests, e-mail and IP addresses, and the archive holds `config.local.php`
with the database password and the encryption key, so everything is written by root for root only:

```bash
sudo -i
umask 077
install -d -m 0700 /backup
cd /var/www/filehost
mariadb-dump --single-transaction --routines --triggers filehost > /backup/filehost-db.sql
tar --xattrs --acls -czf /backup/filehost-runtime.tar.gz uploads data config/config.local.php
find uploads -type f -print0 | sort -z | xargs -0 sha256sum > /backup/filehost-uploads.sha256
tar -tzf /backup/filehost-runtime.tar.gz | grep -c '^uploads/.*[^/]$'
wc -l < /backup/filehost-uploads.sha256
exit
```

The last two numbers have to be the same: the number of stored files with their manifests. With
MySQL the first command is `mysqldump`; add `-h`, `-u` and `-p` for a database on another machine.

- Switch maintenance mode on first (**Settings → General**). New uploads and downloads stop at once,
  the running ones finish, and the housekeeping removes no files. Start the copy when the dashboard
  shows no running uploads, and switch the mode off afterwards. Without it a file sent meanwhile is in
  only one half of the copy. Stopping both services instead
  (`sudo systemctl stop filehost-upload filehost-mail-worker`) breaks off the transfers that run.
- Folders moved out of the project (`UPLOADS_PATH`, `DATA_PATH`, `FILE_QUARANTINE_PATH` in
  `config/config.local.php`) are not in `uploads` or `data`: add their paths to the `tar` and `find`
  commands.
- Move the copy off the server and remove it from `/backup` once the upgrade is done.
- `APP_SECRET_KEY` in `config.local.php` (or `data/.appkey` of an old development installation)
  decrypts the SMTP, CAPTCHA and payment keys. Without it they have to be typed again. A key kept in a
  file can be given as `APP_SECRET_KEY=hex:<exact 64 hex characters>`.

## 3. Upgrade

Unpack the release next to the site and build its Python environment while the site still works.
Replace `X.Y.Z` with the version:

```bash
sudo install -d -o "$USER" -g "$USER" /var/www/filehost-new
curl -fL https://github.com/TryHackX/TryHackX-Files/archive/refs/tags/vX.Y.Z.tar.gz \
  | tar -xz --strip-components=1 -C /var/www/filehost-new
sudo python3 -m venv /var/www/filehost/venv-new
sudo /var/www/filehost/venv-new/bin/python -m pip install --require-hashes \
  -r /var/www/filehost-new/requirements-lock.txt
```

Now the switch. Transfers in progress are broken off, and the site answers "is being upgraded" for a
moment:

```bash
cd /var/www/filehost
SERVICE_USER="$(systemctl show --property=User --value filehost-upload)"
sudo systemctl stop filehost-upload filehost-mail-worker
sudo rsync -rlt --delete \
  --exclude '/config/' --exclude '/uploads/' --exclude '/data/' \
  --exclude '/venv*/' --exclude '/.env' --exclude '/.git/' \
  /var/www/filehost-new/ /var/www/filehost/
sudo mv venv venv-old
sudo mv venv-new venv
sudo -u "$SERVICE_USER" php scripts/migrate.php
sudo FILEHOST_UNITS_ONLY=1 bash scripts/install-debian.sh
```

- `migrate.php` ends with 0 when the schema is current and ready. 2 means that a step failed; the
  reason is printed and kept in the table `fh_migration_journal`. Go to section 5.
- The last command renders the systemd units for the account they already use, with the folders from
  `config.local.php`, and starts both services. If you edited the units by hand, compare
  `systemctl cat filehost-upload` with `scripts/filehost-upload.service` first and keep your changes in a
  drop-in.
- Installed with git? Replace the `curl` and `rsync` steps with
  `sudo git -C /var/www/filehost fetch --tags` and `sudo git -C /var/www/filehost checkout vX.Y.Z`, and
  build the environment after the checkout from `/var/www/filehost/requirements-lock.txt`.
- Upgrading from a release older than 2.82 whose panel was used to **add a language**: such languages
  were saved in `src/lang` (any code other than `en`, `es`, `pl`, `zh`) and `rsync` deletes them. Run
  `sudo cp -a src/lang /backup/filehost-lang` before it and `sudo cp -an /backup/filehost-lang/. src/lang/`
  after it. The upgrade moves them to `data/lang`, where later upgrades leave them alone. Changes made to
  `es` and `zh` have to be uploaded again.

## 4. Check the result

```bash
curl --fail --silent --show-error http://127.0.0.1:8001/ready; echo
curl --fail --silent --show-error 'https://files.example.com/api.php?action=health'; echo
sudo -u "$SERVICE_USER" php scripts/check-db-integrity.php
sudo -u "$SERVICE_USER" php scripts/check-storage-integrity.php
systemctl --no-pager status filehost-upload filehost-mail-worker
```

`/ready` has to answer 200 with the new version and `"schema_version":68`; `uploads_dir` in it is the
folder the upload server uses, and it has to be the one named by `check-storage-integrity.php`. Then, in
the browser:

- [ ] the home page and the sign-in window open without errors in the console;
- [ ] a small file can be uploaded, downloaded and deleted; a collection downloads as a ZIP;
- [ ] the panel opens, **Dashboard** shows no warning, and saving any settings tab works;
- [ ] the queue in **Settings → E-mail** does not grow;
- [ ] the points of the **Upgrade notes** are done.

When everything works, usually after a few days:

```bash
sudo rm -r /var/www/filehost-new /var/www/filehost/venv-old
```

Three rules that always hold:

- PHP and the upload server move together. The server refuses to work with any schema but its own, so a
  half-done upgrade stops transfers instead of damaging data.
- Maintenance scripts run as the service account, never as root: a file made by root (a restored
  upload, a repaired manifest) could not be read by the upload service. The scripts that write files refuse
  root and print the right command.
- With your own Postfix, the sending method is **Local mail server (SMTP on 127.0.0.1:25)**. PHP `mail()`
  cannot work in the sandbox of the mail service ([DEBIAN.md](DEBIAN.md)).

## 5. When something goes wrong

**A migration step failed.** Read the reason and run the command again after fixing it:

```bash
sudo -u "$SERVICE_USER" php scripts/migrate.php
```

Meanwhile visitors get 503, and the site itself tries again only every five minutes. Never change
`schema_version` by hand.

**Back to the previous release.** Old code does not work with a newer schema, so the code and the
database go back together. Files uploaded after the upgrade are lost to the old database; save them first if
they matter.

```bash
cd /var/www/filehost
sudo systemctl stop filehost-upload filehost-mail-worker
# put the previous release into /var/www/filehost-new as in section 3, then:
sudo rsync -rlt --delete \
  --exclude '/config/' --exclude '/uploads/' --exclude '/data/' \
  --exclude '/venv*/' --exclude '/.env' --exclude '/.git/' \
  /var/www/filehost-new/ /var/www/filehost/
sudo mv venv venv-failed
sudo mv venv-old venv
sudo mariadb -e 'DROP DATABASE filehost; CREATE DATABASE filehost CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
sudo sh -c 'mariadb filehost < /backup/filehost-db.sql'
sudo rm -f data/settings.cache.json
sudo FILEHOST_UNITS_ONLY=1 bash scripts/install-debian.sh
```

`uploads/`, `data/` and the configuration are not touched by an upgrade, so they stay. Unpack them from
`/backup/filehost-runtime.tar.gz` only when they were damaged.

## 6. Windows

1. Copy the project folder and export the database (phpMyAdmin → Export).
2. Close the windows of `start-upload-server.bat` and `start-mail-worker.bat`.
3. Replace all files except `config`, `uploads`, `data` and `venv`.
4. Start both scripts again. The first one updates the Python packages by itself.
5. Open the site once: the first request updates the database.
