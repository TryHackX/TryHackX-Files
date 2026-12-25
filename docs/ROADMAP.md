# TryHackX Files roadmap

**Updated:** 2026-12-25 for version 2.82.0

Only work that is still open. What has been done is in [CHANGELOG.md](../CHANGELOG.md).

## Przelewy24: a run with a real merchant account

The checkout is complete and covered by tests against a simulated provider. What is missing needs real
credentials (`merchantId`, `posId`, CRC key and REST API key), which Przelewy24 gives to companies only. With
them: run the test of the connection in **Settings → Premium → Payment plugins** and then the list in
[P24.md](P24.md). Do not take real payments before that list passes.

## Remote storage (S3/MinIO, later Google Drive)

Local storage is the only one supported. This opens again when there is a real deployment that needs it and
a MinIO or S3 account to test with, in this order:

1. a `put/open/stream/delete/size/exists` interface with today's local storage behind it;
2. S3/MinIO with a tool that moves existing files both ways;
3. Google Drive, with OAuth refresh and API quotas.

Every backend must cover uploads, Range requests, speed limits, collection ZIPs, thumbnails, the deletion
queue, the integrity check, backups and the quarantine.
