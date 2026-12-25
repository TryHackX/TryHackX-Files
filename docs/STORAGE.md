# TryHackX Files storage

This document explains local file storage, relocation and multi-disk deployments.

## Default layout and integrity

| Directory | Contents | Runtime constant |
|---|---|---|
| `uploads/` | one directory per stored file plus its manifest, and the default quarantine | `UPLOADS_DIR` |
| `data/` | see below | `DATA_DIR` |

Both directories are outside `public/`. PHP and Python must resolve exactly the same path.

What `data/` holds, and whether it can be made again:

| In `data/` | Contents | When lost |
|---|---|---|
| `thumbs/` | thumbnails | made again when needed |
| `settings.cache.json`, `*.lock`, `mail-worker.json` | copy of the settings for speed, locks, state of the mail worker | made again at once |
| `ads/` | banners of advertisements people paid for | **gone** |
| `lang/` | languages added in **Settings → Languages** | **gone** |
| `file-quarantine/` | deleted files kept by versions before 2.82 | **gone** |
| `install.lock` | keeps the installer closed | the configuration file closes it too |
| `.appkey` | encryption key of a development installation without `APP_SECRET_KEY` | saved SMTP, CAPTCHA and payment keys cannot be read |

Copy the whole folder in every backup and before every move.

Every new `uploads/<id>/` contains one named file and `.filehost-storage-v1.json`. The manifest
stores format version, exact name, size and upload-time SHA-256. PHP reads, Python downloads,
collection ZIPs and thumbnails require a manifest consistent with the database rather than
choosing an arbitrary directory entry.

### Trash: the quarantine of deleted files

**Administration → Settings → Storage → Trash** accepts 0–3650 days; a new installation keeps deleted files
for 14. Zero permanently deletes after queue processing. With a positive value a deletion moves the file
directory to `uploads/.quarantine/<id>/payload`, records metadata, reason, actor and checksum, and publishes
the database state. Nothing is copied, so it takes no extra space and no time, whatever the size of the file.
Bundles made by older versions in `data/file-quarantine/` can still be restored and expire as before.

- **Moderation → Trash** lists every deleted file with its owner, who deleted it, why, and the day it goes.
  An administrator restores it or deletes it for good there, with the password of the panel.
- **My files → Trash** shows an account what it has deleted itself. What the staff, a report or a rule removed
  is not there. A restored file has to fit the limit of the account again. The switch **Users can take deleted
  files back themselves** turns this off.
- `scripts/file-quarantine.php` (`list`, `restore ID`, `purge ID --force`) does the same from the command line.

A restored file keeps its link, options and places in collections, and its retention starts again.

**Space for the trash** (10 GiB) limits what all of it takes together: the oldest files go first, also before
their days are over. Expiry and this limit are applied by the housekeeping (`scripts/cleanup.php`, or the
upload service's built-in scheduler), so keep it running while the trash is on; the panel warns when it is not.

A dedicated volume may be configured:

```php
define('FILE_QUARANTINE_PATH', '/mnt/recovery/filehost-quarantine');
```

It may not overlap `UPLOADS_DIR` or `public/` after symlink resolution. Files are then copied, the
copy is compared with the original and only then is the original removed; requests only queue that
work for the housekeeping. Restoring copies too, so a file above 200 MiB comes back at the next housekeeping. An original that no longer matched the checksum taken at
upload is kept as it is, with a remark in `scripts/file-quarantine.php list`. Include the volume in
backup and capacity monitoring.

Deleting one's own account bypasses the trash so the request leaves no recoverable copy; copies
of files the owner or a rule had removed earlier go at the next housekeeping. What an administrator or a
moderator removed stays for its whole period, and an account deleted by an administrator is quarantined
like any other administrative delete.

## Large uploads in parts

A file larger than two parts goes from the browser in parts, one request after another. The server keeps what has
arrived in `uploads/.staging/`, so after a broken connection, a restart of the service or even a closed tab the upload
goes on from that byte. Choosing the same file again in the same browser is enough; the browser keeps a key of the
unfinished upload, the database only its SHA-256.

| Setting (Settings → Storage) | Default | Effect |
|---|---|---|
| A broken upload can go on for | 24 hours | then what has arrived is deleted; 0 sends every file in one piece |
| Size of a part | 16 MiB | on a fast connection a part grows up to four times that size |

The whole file is reserved and counted in the limits when it starts. After ten quiet minutes the reservation shrinks to
what has arrived, and it is taken again when the upload goes on. ShareX and the API send a file in one piece.

A proxy or CDN in front of the site has to pass everything under `/api/upload/` and accept requests of four parts
(64 MiB with the default). Where these addresses are missing, the page sends the file in one piece by itself.

## Films and large previews

PHP checks who may see a file and then names an address under `/api/preview`, where the upload server sends it: every
film and sound, and every other preview above 1 MiB (8 MiB for a picture embedded on another page). No PHP process waits
while somebody watches. What limits the number of viewers is the connection of the server and, as with downloads, the
number of requests Apache serves at once (`MaxRequestWorkers`, 150 on Debian unless you change it). The address is
signed, works for one network and six to twelve hours, and stops as soon as the link is closed or deleted or its
password changes.
Files embedded on other pages are listed with the running downloads, where an administrator can stop them.

The bytes are charged to the transfer allowance of the viewer and go at the download speed of the group, as before.
**Settings → Storage → The upload server sends films and large previews** gives the work back to PHP, with its limit of
a few at once.

## Free space and limits for guests

| Setting (Settings → Storage) | Default | Effect |
|---|---|---|
| Always keep free on the disk | 5 GiB, or a tenth of a smaller disk | an upload that would leave less is refused with HTTP 507; downloads, the panel and the database keep working |
| What a guest may upload per day | 2 GiB | counted for one network (an IPv4 address or an IPv6 /64) over the last 24 hours, running uploads included; accounts have their own quota |
| “uploads” folder limit | off | the sum of all stored files |

Zero switches a limit off.

The upload server compares the folder with the database once a day and shows the result in
**Settings → Storage**: files without data on the disk and folders without a database entry. It
deletes nothing by itself. To list and remove such folders:

```bash
sudo -u www-data php scripts/check-storage-integrity.php
sudo -u www-data php scripts/check-storage-integrity.php --remove-orphans
```

Only folders older than a day and unknown to the files, the deletion queue and the quarantine are
listed. Removal is refused when more than half of all folders look orphaned, which is what a wrong
`UPLOADS_PATH` or database looks like; `--force` overrides that.

The hidden file `uploads/.filehost-storage` shows that the right disk is mounted. When it is missing and none
of the five newest files is in the folder either, the disk is taken as absent: file pages answer 503, uploads
and downloads are refused and the housekeeping removes nothing. Everything goes on by itself when the disk is
back. The marker is made automatically; leave it out of clean-ups.

One upload server may use a data directory. A second one refuses to start, because at start the
server deletes what uploads left unfinished. A stop lets running transfers finish for 20 seconds,
then breaks them off and removes what they left.

## When stored files are removed

| Reason | Where it is set | When |
|---|---|---|
| age | group, or **Settings → Storage** for groups that follow it | the period counts from the latest of: the upload, a change of the owner's group, the moment the period was shortened, a restore from the quarantine |
| account over its quota | group or account; the switch and the grace period are in **Settings → Storage** | oldest files first, once the grace period is over |
| file over the size limit | a switch of its own, off by default | largest first, once the grace period is over |
| by hand | **Files → Cleanup Files** | at once, after a preview |

Owners are warned before the first three and told after them. A change of the rules that would remove files
already stored is counted and has to be confirmed. All of it goes through the quarantine above.

## Files that must not come back

A moderator who deletes a reported file can tick **Do not accept this file again**, and delete the other copies of it
in the same step. An administrator can do the same with any file in the trash. The upload server then refuses that
content under every name, from the page and from an API key, and the staff gets a notification at the next
housekeeping. **Moderation → Blocked files** lists them with the attempts, deletes copies and unblocks.

Files are recognised by the SHA-256 of their content, kept in `files.sha256`. The housekeeping fills it in for files
stored before, a thousand at a time. A file changed by one byte is a different file, so this stops repeats and nothing
more.

## When data about people is removed

| Data | When it goes |
|---|---|
| text of a message | once it is sent or its link has expired; the line with the address after 30 days |
| message that could not be sent | after 30 days |
| messages to the address of a deleted account | together with the account |
| account nobody confirmed | 7 days after its activation link expired (**Settings → Security**, 0 = never) |
| address an account moved away from | after the period it is held for (**Settings → Security**), or together with the account |
| buyer's name and e-mail in an order | unpaid: together with the account; paid: after 6 years (**Settings → Premium** or **Ads**, 0 = never) |
| address of a guest in a transfer allowance | shortly after its day (3), week (15), month (63) or year (732 days) |
| who sent an abuse report, with their text and address | 12 months after the decision (**Settings → General**, 0 = never); the name of the file and the decision stay |
| finished webhook deliveries | after 30 days |
| address and browser of a signed-in device | when it signs out or its session runs out; its name and a digest of its network after 90 days |
| API key past its date | after 30 days |
| name of the administrator who changed a setting | with the save itself, once 50 newer ones are stored |
| address and account of whoever tried to upload a blocked file | the address with the transfer log, the account with itself |

The housekeeping does this, so it has to run. The periods are useful for the privacy policy of the site.

## Relocating uploads

Add the new paths to `config/config.local.php`:

```php
define('UPLOADS_PATH', '/mnt/storage/uploads');
define('DATA_PATH', '/mnt/storage/data');         // optional
```

On Windows it is the same with `D:/filehost-uploads`. Absolute paths are used directly, relative ones
start in the project folder, and forward slashes work everywhere. The folder must not be inside `public/`
or `data/`, or contain them, and its path must not contain quotation marks.

The order matters: copy first, then change the path. An empty new folder hides all files, and with
`DATA_PATH` also the banners and added languages.

```bash
cd /var/www/filehost
SERVICE_USER="$(systemctl show --property=User --value filehost-upload)"
SERVICE_GROUP="$(systemctl show --property=Group --value filehost-upload)"
sudo systemctl stop filehost-upload filehost-mail-worker
sudo install -d -o "$SERVICE_USER" -g "$SERVICE_GROUP" -m 0750 /mnt/storage/uploads /mnt/storage/data
sudo rsync -aHAX --info=progress2 uploads/ /mnt/storage/uploads/
sudo rsync -aHAX --info=progress2 data/ /mnt/storage/data/          # only with DATA_PATH
sudo nano config/config.local.php                                    # add the lines above
sudo FILEHOST_UNITS_ONLY=1 bash scripts/install-debian.sh
```

The last command opens the new folders for the sandboxed upload service (`ProtectSystem=strict`) and starts
both services. It is needed after every change of `UPLOADS_PATH`, `DATA_PATH` or `FILE_QUARANTINE_PATH`,
also one made in **Settings → Storage**: with a plain restart downloads would work while uploads fail with
"read-only file system".

Both halves of the program must then name the same folder:

```bash
sudo -u "$SERVICE_USER" php scripts/check-storage-integrity.php
curl -s http://127.0.0.1:8001/ready; echo
```

Try an old download and a new upload, and delete the old copy only afterwards. Database rows store file
IDs, not paths, so nothing changes in the database.

On Windows, with both `.bat` windows closed:

```powershell
robocopy C:\wamp64\www\filehost\uploads D:\filehost-uploads /E /COPY:DAT /DCOPY:DAT
```

### Legacy objects without manifests

```bash
sudo -u www-data php scripts/check-storage-integrity.php --repair-missing --json
sudo -u www-data php scripts/check-storage-integrity.php --json
```

Repair as the service account: a manifest written as root is private to root, and the very files
it repaired would stop downloading. `--repair-missing` therefore refuses root (the read-only check
does not). Repair creates a manifest only when the database name/size exactly match a regular file
and never follows a symlink. Exit code 0 means valid, 2 means missing/corrupt data, 1 means the
checker itself failed and 77 that it refused to repair as root.

## Multiple disks

TryHackX Files writes to one directory and does not distribute objects across application-managed
roots. Pool disks at the operating-system layer and point `UPLOADS_PATH` at the resulting volume.

Recommended choices:

| Environment | Choice |
|---|---|
| Windows, simple expandable pool | Storage Spaces |
| Linux, existing independent filesystems | mergerfs with `category.create=mfs` |
| Linux, one expandable block volume | LVM |
| Disk-failure resilience | Storage Spaces Mirror/Parity, btrfs or ZFS redundancy |

### Windows Storage Spaces

```powershell
# WARNING: eligible disks added to the pool are erased.
Get-PhysicalDisk -CanPool $true
New-StoragePool -FriendlyName FilePool -StorageSubSystemFriendlyName "Windows Storage*" `
    -PhysicalDisks (Get-PhysicalDisk -CanPool $true)
New-VirtualDisk -StoragePoolFriendlyName FilePool -FriendlyName FileSpace `
    -ResiliencySettingName Mirror -UseMaximumSize
Get-VirtualDisk FileSpace | Get-Disk | Initialize-Disk -PartitionStyle GPT -PassThru |
    New-Partition -AssignDriveLetter -UseMaximumSize |
    Format-Volume -FileSystem NTFS -NewFileSystemLabel Uploads
```

`Simple` maximizes capacity but any single-disk failure can destroy the pool. Mirror/Parity
reduces usable capacity. None of these replaces backup.

### Linux mergerfs

The disks have to be mounted already (`/mnt/disk1` and so on, each with its own line in `/etc/fstab`). The
pool is one more line, which must not be broken in two:

```bash
sudo apt install mergerfs
sudo mkdir -p /mnt/storage
echo '/mnt/disk1:/mnt/disk2:/mnt/disk3 /mnt/storage fuse.mergerfs defaults,nofail,allow_other,category.create=mfs,minfreespace=20G,fsname=mergerfs 0 0' | sudo tee -a /etc/fstab
sudo findmnt --verify
sudo systemctl daemon-reload
sudo mount -a
findmnt /mnt/storage
```

`findmnt --verify` prints warnings (`[W]`) about the list of disks, which are fine; an error (`[E]`) is not.
The last command has to show `/mnt/storage` with the type `fuse.mergerfs`. When it prints nothing, the pool
is not mounted and everything written there lands on the system disk: stop and find the reason first.

Each object remains wholly on one filesystem. `mfs` places new objects on the disk with the most free
space, and `minfreespace` is what stays free on each of them: lower it for disks of less than about 100 GB,
otherwise they count as full.

### Linux LVM

```bash
sudo pvcreate /dev/sdb /dev/sdc
sudo vgcreate vg_files /dev/sdb /dev/sdc
sudo lvcreate -l 100%FREE -n lv_uploads vg_files
sudo mkfs.ext4 /dev/vg_files/lv_uploads
sudo mkdir -p /mnt/storage
echo "UUID=$(sudo blkid -s UUID -o value /dev/vg_files/lv_uploads) /mnt/storage ext4 defaults,nofail 0 2" | sudo tee -a /etc/fstab
sudo findmnt --verify
sudo systemctl daemon-reload
sudo mount -a
findmnt /mnt/storage
```

A linear non-RAID LVM volume can be damaged by one disk failure. Use appropriate redundancy and
tested backups.

### Start the service only with the disk

`nofail` lets the server start without the extra disk. So that the upload service does not write into the
empty folder underneath, make it wait for the mount:

```bash
sudo mkdir -p /etc/systemd/system/filehost-upload.service.d
printf '[Unit]\nRequiresMountsFor=/mnt/storage\n' | sudo tee /etc/systemd/system/filehost-upload.service.d/20-disk.conf
sudo systemctl daemon-reload
sudo systemctl restart filehost-upload
```

## Why distribution is not implemented in PHP/Python

Both runtimes resolve files for downloads, interruptible streams, collection ZIPs, thumbnails, preview,
deletion and accounting. Searching multiple roots would duplicate critical logic and turn a
temporarily unavailable root into ambiguous “missing” files. Operating-system pooling provides
one consistent namespace without that application-level failure mode.

A future remote backend requires a real storage interface, then tested local, S3/MinIO and
possibly Google Drive drivers. It must cover Range, throttling, ZIPs, thumbnails, deletion,
quarantine, migration and rollback. This remains deferred in [ROADMAP.md](ROADMAP.md).

## Capacity controls

- global upload-directory cap and group-level quotas;
- per-group retention, with the global retention value used only as fallback;
- file/collection expiry and download limits;
- quota enforcement grace window;
- optional deleted-file quarantine.

Use the panel for policy and monitor filesystem free space externally.

## Thumbnail resource limits

| Environment variable | Default | Enforced range |
|---|---:|---:|
| `FILEHOST_THUMB_WORKERS` | `2` | 1–4 processes |
| `FILEHOST_THUMB_MAX_INPUT_BYTES` | `268435456` | 1 MiB–1 GiB |
| `FILEHOST_THUMB_MAX_SOURCE_PIXELS` | `40000000` | 1–100 million pixels |
| `FILEHOST_THUMB_MAX_MEMORY_MB` | `1024` | 256–8192 MiB of address space per process, Linux only; `0` = no limit |

Untrusted media is parsed in a separate process (`scripts/thumbnail_worker.py`) that opens only
JPEG, PNG, GIF, WebP, BMP, TIFF and AVIF images and MOV/MP4, Matroska/WebM, AVI, MPEG, Ogg, FLV and
ASF films, for at most 20 seconds and 16 MiB of output. At most 4 requests wait for one thumbnail
and 16 for all of them; the rest get a 503 at once. A file that could not be read is not tried again
for 7 days, one that ran out of time for a day: an empty `data/thumbs/<id>.brak` marks it. Delete
these marks after an update of Pillow or ffmpeg that adds a format. Failure falls back to an icon and
does not prevent original-file download; the reason is in the service log, one line a minute at
most. A one-time file never gets a thumbnail.
