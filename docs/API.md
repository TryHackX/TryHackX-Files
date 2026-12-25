# TryHackX Files API

Programs use an account through an API key. Create one in the panel under **My Files → API Keys**. The key
is shown once. It works only on the files of its account and gives no access to settings, to the password
or to files of other people. Revoke it in the same place.

When you create a key you choose what it may do and how long it works:

| Right | What it opens |
|---|---|
| `upload` | uploading files |
| `read` | the lists of files and collections and the totals |
| `edit` | changing the options of a file, making collections and adding files to them |
| `delete` | deleting files |

Give a program only what it needs: whoever gets hold of a key that may only upload can delete nothing. Keys
made before version 2.82 have full access and no end date.

Changing the password, the e-mail address or two-factor sign-in deletes every key of the account.

## Sending the key

Every request carries the key in one of these headers:

```text
Authorization: Bearer fh_your_key
X-API-Key: fh_your_key
```

The examples below expect it in a variable:

```bash
KEY=fh_your_key
```

## Addresses

| Request | Answer |
|---|---|
| `GET /api/v1/whoami` | the account behind the key, what the key may do and the version of the program |
| `GET /api/v1/files` | the files of the account, newest first |
| `GET /api/v1/files/{id}` | one file |
| `PATCH /api/v1/files/{id}` | changes the options of one file |
| `DELETE /api/v1/files/{id}` | deletes one file |
| `GET /api/v1/collections` | the collections of the account, newest first |
| `POST /api/v1/collections` | makes a collection |
| `GET /api/v1/collections/{id}` | one collection with its files |
| `POST /api/v1/collections/{id}/files` | adds files to a collection |
| `GET /api/v1/stats` | number of files, their size and downloads |
| `POST /api/sharex` | uploads one file |

`HEAD` works wherever `GET` does.

## Uploading

The body is the file itself, not a form. `X-Filename` is its name; write letters outside ASCII the way
they are written in an address (`za%C5%BC%C3%B3%C5%82%C4%87.png`).

```bash
curl -H "Authorization: Bearer $KEY" -H "X-Filename: photo.png" \
  --data-binary @photo.png https://files.example.com/api/sharex
```

```json
{"success": true, "id": "k3v9x2mq7p", "delete_token": "…"}
```

The file is at `https://files.example.com/f/` followed by the `id`. The `delete_token` lets
anyone who has it delete the file, also without the key.

These headers set the options of the new file. ShareX sends them too when you add them to the uploader.

| Header | Value |
|---|---|
| `X-Expiry-Days` | the file goes after so many days, `0` for never |
| `X-Max-Downloads` | the link closes after so many downloads, `0` for no limit |
| `X-On-Limit-Action` | what happens then: `keep` the file or `delete` it |
| `X-One-Time` | `true` for a link that works once |

```bash
curl -H "Authorization: Bearer $KEY" -H "X-Filename: photo.png" -H "X-Expiry-Days: 7" -H "X-One-Time: true" \
  --data-binary @photo.png https://files.example.com/api/sharex
```

A password is set with a second request (see below) before you pass the link on.

The limits of the account apply: file size, storage and the list of blocked extensions. A file with a
blocked extension is stored with `.blocked` at the end of its name.

## Listing files

```bash
curl -H "Authorization: Bearer $KEY" "https://files.example.com/api/v1/files?per_page=50"
```

```json
{
  "per_page": 50,
  "next_cursor": "MTc2NjYxODQwMDprM3Y5eDJtcTdw",
  "files": [
    {
      "id": "k3v9x2mq7p",
      "name": "photo.png",
      "mime": "image/png",
      "size": 48213,
      "sha256": "9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08",
      "downloads": 4,
      "uploaded_at": 1766618400,
      "one_time": false,
      "has_password": false,
      "expires_at": 0,
      "max_downloads": 0,
      "on_limit_action": "keep",
      "url": "https://files.example.com/f/k3v9x2mq7p"
    }
  ]
}
```

`per_page` is 1 to 100. Pass `next_cursor` as `cursor` to get the next page; `null` means there is none.
Times are seconds since 1970, and `expires_at` is 0 when the link does not expire. `sha256` is the checksum of
the content; it is `null` for a file stored before version 2.82 until the housekeeping has read it.

```bash
curl -H "Authorization: Bearer $KEY" "https://files.example.com/api/v1/files?per_page=50&cursor=NEXT_CURSOR"
```

## One file, deleting, totals

```bash
curl -H "Authorization: Bearer $KEY" https://files.example.com/api/v1/files/FILE_ID
curl -X DELETE -H "Authorization: Bearer $KEY" https://files.example.com/api/v1/files/FILE_ID
curl -H "Authorization: Bearer $KEY" https://files.example.com/api/v1/stats
curl -H "Authorization: Bearer $KEY" https://files.example.com/api/v1/whoami
```

Deleting answers `{"deleted": "FILE_ID"}`. The administrator may keep deleted files for some days.

## Options of a file

```bash
curl -X PATCH -H "Authorization: Bearer $KEY" -H "Content-Type: application/json" \
  -d '{"password": "correct horse", "expiry_days": 7, "max_downloads": 5}' \
  https://files.example.com/api/v1/files/FILE_ID
```

Only the fields you send change, and the answer is the file as it is now.

| Field | Value |
|---|---|
| `password` | at least 8 characters, `null` for no password |
| `expiry_days` | days from now, 0 for never |
| `max_downloads` | 0 for no limit |
| `on_limit_action` | `"keep"` or `"delete"` |
| `one_time` | `true` or `false` |

## Collections

A collection puts 2 to 200 files of the account under one link. It takes the options above as well.

```bash
curl -H "Authorization: Bearer $KEY" -H "Content-Type: application/json" \
  -d '{"name": "Holiday", "file_ids": ["FILE_ID", "OTHER_ID"], "expiry_days": 30}' \
  https://files.example.com/api/v1/collections
```

```json
{
  "id": "c7m2p9x4kq",
  "name": "Holiday",
  "file_count": 2,
  "size": 96426,
  "downloads": 0,
  "created_at": 1766618400,
  "one_time": false,
  "has_password": false,
  "expires_at": 1769210400,
  "max_downloads": 0,
  "on_limit_action": "keep",
  "url": "https://files.example.com/collection.php?id=c7m2p9x4kq",
  "skipped": []
}
```

A file with a password joins only with it: send `"passwords": {"FILE_ID": "its password"}`. Files left out are
named in `skipped`. Adding files later answers how many joined:

```bash
curl -H "Authorization: Bearer $KEY" -H "Content-Type: application/json" \
  -d '{"file_ids": ["THIRD_ID"]}' https://files.example.com/api/v1/collections/COLLECTION_ID/files
```

```json
{"added": 1, "skipped": []}
```

## Limits and errors

One key may send 120 requests a minute to `/api/v1`. Every answer says how many are left:
`X-RateLimit-Limit`, `X-RateLimit-Remaining` and `X-RateLimit-Reset` (the time of the next window). A script on
another web page can call `/api/v1` and read these headers, but it cannot upload.

An error has a 4xx or 5xx status. `/api/v1` answers `{"error": "…"}`, the upload address `{"detail": "…"}`.

| Status | Meaning |
|---|---|
| 400 | a wrong file id or cursor, an empty file, no `X-Filename`, a field or a header with a wrong value |
| 401 | the key is missing, wrong, revoked or past its date |
| 403 | the key is not allowed to do that (`needs` names the missing right), the network address is banned, the account is not active, or the file itself is not accepted here (`"code": "blocked_file"`) |
| 404 | no such address, or no such file on this account |
| 405 | the address does not support this method |
| 413 | the file is larger than the account may upload |
| 429 | too many requests; `Retry-After` says how many seconds to wait |
| 503 | maintenance, or the storage is not available right now |
| 507 | no space left: the quota of the account or the disk of the server |

## ShareX

The window that shows a new key also offers a ready `.sxcu` file. In ShareX open **Destinations → Custom
uploader settings → Import → From file…** and set the uploader as active. The file is made for ShareX 14 and
newer. Files downloaded from TryHackX Files 2.81.6 and older give a broken link; replace them.
