#!/usr/bin/env bash
set -Eeuo pipefail
# Without this, bash clears errexit inside $(...), and a failure shows up much later on another line.
shopt -s inherit_errexit

smoke_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=tests/smoke/gh-annotate.sh
. "${smoke_dir}/gh-annotate.sh"
SMOKE_FILE="tests/smoke/docker-transfer.sh"
failure_reported=0

# Runs only in the containers of the CI. The job log needs a GitHub login, so every failure is also a public
# annotation: what was checked, what was expected and what came back.
fail() {
  local label="$1" detail="$2" line="${3:-${BASH_LINENO[0]}}"
  echo "${label}: ${detail}" >&2
  # The line also goes into the title: summaries of a run show the title, not the location.
  gh_annotate_error "Docker smoke: ${label} (line ${line})" "${detail}" "${SMOKE_FILE}" "${line}"
  failure_reported=1
  exit 1
}

on_error() {
  local status=$? line="$1" command="$2"
  echo "docker-transfer.sh FAILED at line ${line}: ${command} (exit ${status})" >&2
  # A failing $(...) reports again from the line that used it; annotate that one only.
  if (( BASH_SUBSHELL == 0 )) && [[ "${failure_reported}" -eq 0 ]]; then
    failure_reported=1
    gh_annotate_error "Docker smoke failed at line ${line} (exit ${status})" "${command}" \
      "${SMOKE_FILE}" "${line}"
  fi
}
trap 'on_error "${LINENO}" "${BASH_COMMAND}"' ERR

: "${FILEHOST_CANONICAL_URL:?FILEHOST_CANONICAL_URL is required}"
: "${MYSQL_DATABASE:?MYSQL_DATABASE is required}"
: "${MYSQL_ROOT_PASSWORD:?MYSQL_ROOT_PASSWORD is required}"

work_dir="$(mktemp -d)"
on_exit() {
  local status=$?
  if [[ "${status}" -ne 0 ]]; then
    gh_annotate_compose_logs "Docker smoke: container log tail" app db
  fi
  rm -rf -- "${work_dir}"
}
trap on_exit EXIT

cookie_jar="${work_dir}/cookies.txt"
home_html="${work_dir}/home.html"

# Compare one value and say what was expected when it does not match.
expect() {
  local label="$1" expected="$2" actual="$3"
  if [[ "${actual}" != "${expected}" ]]; then
    fail "${label}" "expected '${expected}', got '${actual}'" "${BASH_LINENO[0]}"
  fi
}

json_field() {
  local field="$1"
  python3 -c \
    'import json,sys; value=json.load(sys.stdin).get(sys.argv[1], ""); print(value)' \
    "${field}"
}

sql() {
  docker compose exec --no-TTY \
    -e MYSQL_PWD="${MYSQL_ROOT_PASSWORD}" \
    db mysql --batch --skip-column-names --user=root "${MYSQL_DATABASE}" \
    --execute "$1"
}

# One HTTP exchange; leaves HTTP_STATUS and the start of HTTP_BODY for the caller to judge.
http_call() {
  local body_file="${work_dir}/http-body"
  : >"${body_file}"
  HTTP_STATUS="$(curl --silent --show-error --output "${body_file}" \
    --write-out '%{http_code}' "$@" || true)"
  HTTP_BODY="$(head -c 2000 "${body_file}" || true)"
}

require_status() {
  local label="$1" expected="$2" line="$3"
  if [[ "${HTTP_STATUS}" != "${expected}" ]]; then
    fail "${label}" "expected HTTP ${expected}, got ${HTTP_STATUS}: ${HTTP_BODY}" "${line}"
  fi
}

reload_upload_server() {
  docker compose exec --no-TTY app /app/venv/bin/python -c \
    'import urllib.request; print(urllib.request.urlopen("http://127.0.0.1:8001/reload", timeout=5).status)'
}

wait_ready() {
  local status=""
  for _attempt in {1..60}; do
    status="$(docker compose exec --no-TTY app /app/venv/bin/python -c \
      'import urllib.request; print(urllib.request.urlopen("http://127.0.0.1:8001/ready", timeout=2).status)' \
      2>/dev/null || true)"
    if [[ "${status}" == "200" ]]; then
      return 0
    fi
    sleep 1
  done
  fail "upload server readiness" "/ready never answered 200 (last: '${status}')" "${BASH_LINENO[0]}"
}

download_metric() {
  docker compose exec --no-TTY app /app/venv/bin/python -c \
    'import urllib.request
body = urllib.request.urlopen("http://127.0.0.1:8001/metrics", timeout=5).read().decode()
print(next(line.split()[1] for line in body.splitlines() if line.startswith("filehost_downloads_total ")))'
}

# The guest group's per-session file cap (guest_max_files, 5 by default) applies to every
# upload token, so a fresh token is fetched before the cap would refuse the next upload.
UPLOADS_PER_TOKEN=5
upload_token=""
uploads_on_token=0

fresh_upload_token() {
  local line="$1"
  http_call --cookie "${cookie_jar}" --cookie-jar "${cookie_jar}" \
    --header "X-CSRF-Token: ${csrf_token}" \
    --header 'Content-Type: application/json' \
    --request POST --data '{}' \
    "${FILEHOST_CANONICAL_URL}/api.php?action=verify_captcha"
  require_status "verify_captcha" 200 "${line}"
  upload_token="$(printf '%s' "${HTTP_BODY}" | json_field token)"
  [[ -n "${upload_token}" ]] || fail "verify_captcha" "no upload token in: ${HTTP_BODY}" "${line}"
  uploads_on_token=0
}

# upload_file <path> <name>  ->  UPLOADED_ID
upload_file() {
  local path="$1" filename="$2" line="${BASH_LINENO[0]}"
  if [[ -z "${upload_token}" || "${uploads_on_token}" -ge "${UPLOADS_PER_TOKEN}" ]]; then
    fresh_upload_token "${line}"
  fi
  http_call \
    --header "X-Filename: ${filename}" \
    --header "X-Upload-Token: ${upload_token}" \
    --data-binary "@${path}" \
    "${FILEHOST_CANONICAL_URL}/api/upload"
  require_status "upload ${filename}" 200 "${line}"
  uploads_on_token=$((uploads_on_token + 1))
  UPLOADED_ID="${HTTP_BODY%%:*}"
  [[ "${UPLOADED_ID}" =~ ^[A-Za-z0-9_-]{1,32}$ ]] \
    || fail "upload ${filename}" "no file id in response: ${HTTP_BODY}" "${line}"
}

# get_download_token <file id>  ->  DOWNLOAD_TOKEN
get_download_token() {
  local file_id="$1" line="${BASH_LINENO[0]}"
  http_call --cookie "${cookie_jar}" --cookie-jar "${cookie_jar}" \
    --header "X-CSRF-Token: ${csrf_token}" \
    --header 'Content-Type: application/json' \
    --request POST --data "{\"id\":\"${file_id}\"}" \
    "${FILEHOST_CANONICAL_URL}/api.php?action=get_download_token"
  require_status "get_download_token ${file_id}" 200 "${line}"
  DOWNLOAD_TOKEN="$(printf '%s' "${HTTP_BODY}" | json_field token)"
  [[ -n "${DOWNLOAD_TOKEN}" ]] \
    || fail "get_download_token ${file_id}" "no token in: ${HTTP_BODY}" "${line}"
}

wait_for_value() {
  local query="$1"
  local expected="$2"
  local actual=""
  for _attempt in {1..60}; do
    actual="$(sql "${query}")"
    if [[ "${actual}" == "${expected}" ]]; then
      return 0
    fi
    sleep 0.25
  done
  fail "SQL wait" "expected '${expected}', got '${actual}' for: ${query}" "${BASH_LINENO[0]}"
}

[[ -f "${smoke_dir}/abort-before-body.py" ]] \
  || fail "smoke helper" "tests/smoke/abort-before-body.py is missing from the checkout"

curl --fail --silent --show-error --cookie-jar "${cookie_jar}" \
  --output "${home_html}" "${FILEHOST_CANONICAL_URL}/"
csrf_token="$(sed -n 's/.*<meta name="csrf-token" content="\([^"]*\)".*/\1/p' \
  "${home_html}" | head -n1)"
[[ -n "${csrf_token}" ]] || fail "home page" "no csrf-token meta tag on ${FILEHOST_CANONICAL_URL}/"

# Basic public transfer through Apache, including one-time download-token consumption.
basic_payload="${work_dir}/basic.txt"
basic_download="${work_dir}/basic.download"
printf 'FileHost Docker CI transfer smoke\n' > "${basic_payload}"
upload_file "${basic_payload}" 'ci-basic.txt'
basic_id="${UPLOADED_ID}"

uploaded_ip="$(sql "SELECT uploaded_ip FROM fh_files WHERE id='${basic_id}'")"
python3 -c \
  'import ipaddress,sys; value=ipaddress.ip_address(sys.argv[1]); assert not value.is_loopback' \
  "${uploaded_ip}" \
  || fail "uploaded_ip" "expected the client address Apache saw, got '${uploaded_ip}'"

get_download_token "${basic_id}"
basic_token="${DOWNLOAD_TOKEN}"
basic_status="$(curl --silent --show-error --output "${basic_download}" --write-out '%{http_code}' \
  "${FILEHOST_CANONICAL_URL}/api/download?token=${basic_token}")"
expect "a basic download" "200" "${basic_status}"
cmp "${basic_payload}" "${basic_download}" \
  || fail "a basic download" "the downloaded bytes differ from the upload"
# Apache hangs up the moment Content-Length is met. A finished download must still count.
wait_for_value "SELECT downloads FROM fh_files WHERE id='${basic_id}'" "1"
reuse_status="$(curl --silent --output /dev/null --write-out '%{http_code}' \
  "${FILEHOST_CANONICAL_URL}/api/download?token=${basic_token}")"
expect "the same download link works again" "200" "${reuse_status}"
wait_for_value "SELECT COUNT(*) FROM fh_download_reservations WHERE resource_id='${basic_id}' AND state='completed'" "2"
expect "one download link counts once" "1" "$(sql "SELECT downloads FROM fh_files WHERE id='${basic_id}'")"

collection_id="ci$(python3 -c 'import secrets; print(secrets.token_hex(7))')"
collection_hash="$(docker compose exec --no-TTY app php -r 'echo password_hash("ci-collection-password", PASSWORD_BCRYPT);')"
sql "INSERT INTO fh_collections (id, name, delete_token, password_hash, created_at)
  VALUES ('${collection_id}', 'CI', 'ci-collection-secret', '${collection_hash}', UNIX_TIMESTAMP())"
sql "INSERT INTO fh_collection_files (collection_id, file_id, position) VALUES ('${collection_id}', '${basic_id}', 0)"
post_json() {
  http_call --cookie "${cookie_jar}" --cookie-jar "${cookie_jar}" --header "X-CSRF-Token: ${csrf_token}" \
    --header 'Content-Type: application/json' --request POST --data "$2" \
    "${FILEHOST_CANONICAL_URL}/api.php?action=$1"
}
post_json collection_zip_token "{\"id\":\"${collection_id}\"}"
expect "a locked collection gives no ZIP token" "True" "$(printf '%s' "${HTTP_BODY}" | json_field require_password)"
post_json verify_collection_password "{\"id\":\"${collection_id}\",\"password\":\"ci-collection-password\"}"
require_status "the password of a collection" 200 "${LINENO}"
post_json collection_zip_token "{\"id\":\"${collection_id}\"}"
require_status "the ZIP token of an unlocked collection" 200 "${LINENO}"
zip_token="$(printf '%s' "${HTTP_BODY}" | json_field token)"
zip_unlock="$(printf '%s' "${HTTP_BODY}" | json_field unlock)"
zip_url="${FILEHOST_CANONICAL_URL}/api/collection?id=${collection_id}&dt=${zip_token}"
http_call "${zip_url}"
require_status "a ZIP without the proof of the password" 403 "${LINENO}"
expect "a ZIP of an unlocked collection" "200" \
  "$(curl --silent --show-error --output "${work_dir}/ci.zip" --write-out '%{http_code}' "${zip_url}&t=${zip_unlock}")"
python3 -c 'import sys, zipfile; assert zipfile.ZipFile(sys.argv[1]).read("ci-basic.txt") == open(sys.argv[2], "rb").read()' \
  "${work_dir}/ci.zip" "${basic_payload}" || fail "a ZIP of an unlocked collection" "its content differs from the upload"

sharex_key="$(python3 -c 'import secrets; print(secrets.token_hex(24))')"
sharex_hash="$(printf '%s' "${sharex_key}" | sha256sum | cut -d' ' -f1)"
sql "INSERT INTO fh_users (username, email, password_hash, is_active, created_at)
  VALUES ('ci-sharex', 'ci-sharex@example.invalid', '!', 1, UNIX_TIMESTAMP())"
sql "INSERT INTO fh_api_keys (user_id, label, key_hash, key_prefix, created_at)
  SELECT id, 'ci', '${sharex_hash}', 'ci', UNIX_TIMESTAMP() FROM fh_users WHERE username='ci-sharex'"
http_call --header "Authorization: Bearer ${sharex_key}" --header 'X-Filename: ci-sharex.txt' \
  --data-binary "@${basic_payload}" "${FILEHOST_CANONICAL_URL}/api/sharex"
require_status "a ShareX upload" 200 "${LINENO}"
sharex_id="$(printf '%s' "${HTTP_BODY}" | json_field id)"
expect "a ShareX file belongs to the account of the key" "ci-sharex:$(stat -c %s "${basic_payload}")" \
  "$(sql "SELECT CONCAT(u.username, ':', f.size) FROM fh_files f JOIN fh_users u ON u.id=f.user_id
    WHERE f.id='${sharex_id}'")"
http_call --header 'Authorization: Bearer unknown' --header 'X-Filename: ci-sharex.txt' \
  --data-binary "@${basic_payload}" "${FILEHOST_CANONICAL_URL}/api/sharex"
require_status "a ShareX upload with an unknown key" 401 "${LINENO}"

thumb_payload="${work_dir}/thumb.png"
python3 -c '
import struct, sys, zlib
def chunk(kind, data):
    return struct.pack(">I", len(data)) + kind + data + struct.pack(">I", zlib.crc32(kind + data))
rows = (b"\0" + b"\x20\x60\xc0" * 640) * 480
open(sys.argv[1], "wb").write(
    b"\x89PNG\r\n\x1a\n" + chunk(b"IHDR", struct.pack(">IIBBBBB", 640, 480, 8, 2, 0, 0, 0))
    + chunk(b"IDAT", zlib.compress(rows)) + chunk(b"IEND", b""))
' "${thumb_payload}"
upload_file "${thumb_payload}" 'ci-thumb.png'
thumb_answer="$(curl --silent --show-error --output "${work_dir}/thumb.jpg" \
  --write-out '%{http_code} %{content_type}' "${FILEHOST_CANONICAL_URL}/api/thumb?id=${UPLOADED_ID}")"
expect "the thumbnail of a picture" "200 image/jpeg" "${thumb_answer}"
expect "the thumbnail starts like a JPEG" "ffd8ff" \
  "$(head -c 3 "${work_dir}/thumb.jpg" | od -An -tx1 | tr -d ' \n')"

# A browser offering gzip still gets a text download as stored: public/.htaccess keeps
# mod_deflate off the proxied downloads, so Content-Length (size, time left) survives.
gzip_payload="${work_dir}/gzip.txt"
gzip_download="${work_dir}/gzip.download"
gzip_headers="${work_dir}/gzip.headers"
python3 -c 'import sys; open(sys.argv[1], "w").write("compressible line\n" * 4096)' "${gzip_payload}"
upload_file "${gzip_payload}" 'ci-gzip.txt'
get_download_token "${UPLOADED_ID}"
gzip_status="$(curl --silent --show-error --header 'Accept-Encoding: gzip' \
  --dump-header "${gzip_headers}" --output "${gzip_download}" --write-out '%{http_code}' \
  "${FILEHOST_CANONICAL_URL}/api/download?token=${DOWNLOAD_TOKEN}")"
expect "a text download offered gzip" "200" "${gzip_status}"
if grep -qi '^content-encoding:' "${gzip_headers}" || ! grep -qi '^content-length:' "${gzip_headers}"; then
  fail "a text download offered gzip" \
    "expected Content-Length and no Content-Encoding, got: $(tr -d '\r' < "${gzip_headers}" | tr '\n' ' ')"
fi
cmp "${gzip_payload}" "${gzip_download}" \
  || fail "a text download offered gzip" "the downloaded bytes differ from the upload"

# Only the upload server limits uploads. A declared size above Apache's 1 GiB default body
# limit must reach it and be refused with its own JSON 413 (this stack allows 32 MB a file).
oversize="$(python3 -c '
import json, socket, sys, urllib.parse
base = urllib.parse.urlsplit(sys.argv[1])
sock = socket.create_connection((base.hostname, base.port or 80), timeout=20)
sock.sendall((
    "POST " + base.path.rstrip("/") + "/api/upload HTTP/1.1\r\nHost: " + base.netloc + "\r\n"
    "X-Filename: oversize.bin\r\nX-Upload-Token: " + sys.argv[2] + "\r\n"
    "Content-Type: application/octet-stream\r\nContent-Length: 1100000000\r\n"
    "Expect: 100-continue\r\n\r\n").encode())
data = b""
while True:
    head, sep, body = data.partition(b"\r\n\r\n")
    if sep and head.startswith(b"HTTP/1.1 100"):
        data = body
        continue
    if sep:
        length = next((int(line.split(b":", 1)[1]) for line in head.split(b"\r\n")
                       if line.lower().startswith(b"content-length:")), 0)
        if len(body) >= length:
            break
    part = sock.recv(65536)
    if not part:
        break
    data += part
status = head.split(b" ", 2)[1].decode() if sep else "no answer"
try:
    detail = json.loads(body.decode())["detail"]
except (ValueError, KeyError, TypeError):
    detail = "not the upload server: " + body[:160].decode("latin-1")
print(status + "|" + detail)
' "${FILEHOST_CANONICAL_URL}" "${upload_token}")"
expect "an upload declared over 1 GiB is judged by the upload server" "413" "${oversize%%|*}"
[[ "${oversize#*|}" == "File too large"* ]] \
  || fail "an upload declared over 1 GiB is judged by the upload server" "got: ${oversize#*|}"

quota_payload="${work_dir}/quota.bin"
head -c 20971520 /dev/zero >"${quota_payload}"
sql "UPDATE fh_users SET storage_limit=1048576 WHERE username='ci-sharex'"
http_call --header 'Expect:' --header "Authorization: Bearer ${sharex_key}" --header 'X-Filename: ci-quota.bin' \
  --data-binary "@${quota_payload}" "${FILEHOST_CANONICAL_URL}/api/sharex"
require_status "a refused upload without Expect" 507 "${LINENO}"
expect "the reason of the refusal" "Storage quota exceeded" "$(printf '%s' "${HTTP_BODY}" | json_field detail)"
http_call --header 'Expect:' --header 'X-Upload-Token: unknown' --header 'X-Filename: ci-quota.bin' \
  --data-binary "@${quota_payload}" "${FILEHOST_CANONICAL_URL}/api/upload"
require_status "an unknown upload token without Expect" 403 "${LINENO}"

# Five seconds and a slow limit make parallel and broken downloads visible without a race; only in this stack.
# The limit of a guest is in the guest group, not in the settings.
sql "UPDATE fh_groups SET limit_download=131072 WHERE slug='guest'"
expect "the guest group carries the test throttle" "131072" \
  "$(sql "SELECT limit_download FROM fh_groups WHERE slug='guest'")"
reload_upload_server >/dev/null

large_payload="${work_dir}/large.bin"
python3 -c \
  'from pathlib import Path; Path(__import__("sys").argv[1]).write_bytes(b"FH-CI-" * 87382)' \
  "${large_payload}"

# Cap=1: while one transfer owns the active counter effect, a second token must receive 410.
upload_file "${large_payload}" 'ci-cap.bin'
cap_id="${UPLOADED_ID}"
sql "UPDATE fh_files SET max_downloads=1 WHERE id='${cap_id}'"
get_download_token "${cap_id}"
cap_token_a="${DOWNLOAD_TOKEN}"
get_download_token "${cap_id}"
cap_token_b="${DOWNLOAD_TOKEN}"
cap_status_file="${work_dir}/cap-a.status"
curl --silent --show-error --output "${work_dir}/cap-a.bin" --write-out '%{http_code}' \
  "${FILEHOST_CANONICAL_URL}/api/download?token=${cap_token_a}" >"${cap_status_file}" &
cap_curl_pid=$!
wait_for_value \
  "SELECT COUNT(*) FROM fh_download_reservations WHERE resource_id='${cap_id}' AND state='started'" \
  "1"
cap_second_status="$(curl --silent --output /dev/null --write-out '%{http_code}' \
  "${FILEHOST_CANONICAL_URL}/api/download?token=${cap_token_b}")"
expect "a second token while the cap is held" "410" "${cap_second_status}"
# Judged by its HTTP status and bytes below, which say more than curl's exit code.
wait "${cap_curl_pid}" || true
expect "the capped download itself" "200" "$(cat "${cap_status_file}")"
cmp "${large_payload}" "${work_dir}/cap-a.bin" \
  || fail "the capped download itself" "the downloaded bytes differ from the upload"
wait_for_value "SELECT downloads FROM fh_files WHERE id='${cap_id}'" "1"
expect "the refused token stays unused" "0" \
  "$(sql "SELECT used FROM fh_download_tokens WHERE token='${cap_token_b}'")"

# A client disconnect in the middle of a full response consumes its capability but does not
# increment the durable file counter. The reservation must settle as released.
upload_file "${large_payload}" 'ci-partial.bin'
partial_id="${UPLOADED_ID}"
sql "UPDATE fh_files SET one_time=1 WHERE id='${partial_id}'"
get_download_token "${partial_id}"
partial_token="${DOWNLOAD_TOKEN}"
partial_exit=0
curl --silent --show-error --max-time 1 --output "${work_dir}/partial.bin" \
  "${FILEHOST_CANONICAL_URL}/api/download?token=${partial_token}" || partial_exit=$?
if [[ "${partial_exit}" -eq 0 ]]; then
  fail "an interrupted download" "it was not interrupted: curl exited 0"
fi
wait_for_value \
  "SELECT state FROM fh_download_reservations WHERE resource_id='${partial_id}' ORDER BY created_at DESC LIMIT 1" \
  "released"
expect "an interrupted download still consumes its token" "1" \
  "$(sql "SELECT used FROM fh_download_tokens WHERE token='${partial_token}'")"
expect "an interrupted download does not count" "0" \
  "$(sql "SELECT downloads FROM fh_files WHERE id='${partial_id}'")"
curl --fail --silent --show-error --continue-at - --output "${work_dir}/partial.bin" \
  "${FILEHOST_CANONICAL_URL}/api/download?token=${partial_token}"
cmp "${large_payload}" "${work_dir}/partial.bin" \
  || fail "finishing a one-time download" "the downloaded bytes differ from the upload"
wait_for_value "SELECT downloads FROM fh_files WHERE id='${partial_id}'" "1"
expect "a one-time link does not start over" "403" \
  "$(curl --silent --output /dev/null --write-out '%{http_code}' \
    "${FILEHOST_CANONICAL_URL}/api/download?token=${partial_token}")"

# The same rule applies to an interrupted Range. Two complete halves are one download.
upload_file "${large_payload}" 'ci-range.bin'
range_id="${UPLOADED_ID}"
get_download_token "${range_id}"
range_partial_token="${DOWNLOAD_TOKEN}"
range_exit=0
curl --silent --show-error --max-time 1 --range 0-262143 \
  --output "${work_dir}/range-partial.bin" \
  "${FILEHOST_CANONICAL_URL}/api/download?token=${range_partial_token}" || range_exit=$?
if [[ "${range_exit}" -eq 0 ]]; then
  fail "an interrupted Range download" "it was not interrupted: curl exited 0"
fi
wait_for_value \
  "SELECT state FROM fh_download_reservations WHERE resource_id='${range_id}' ORDER BY created_at DESC LIMIT 1" \
  "released"
expect "an interrupted Range does not count" "0" \
  "$(sql "SELECT downloads FROM fh_files WHERE id='${range_id}'")"

# Close a real uvicorn socket while the reservation is committed but before the first response
# body is offered to ASGI. The test-only delay is enabled only in this isolated CI container.
# The helper is streamed in on stdin: the image deliberately ships without tests/.
upload_file "${large_payload}" 'ci-prebody.bin'
prebody_id="${UPLOADED_ID}"
sql "UPDATE fh_files SET one_time=1 WHERE id='${prebody_id}'"
get_download_token "${prebody_id}"
prebody_token="${DOWNLOAD_TOKEN}"
sql "UPDATE fh_download_tokens SET ip_address='127.0.0.1' WHERE token='${prebody_token}'"
prebody_metric_before="$(download_metric)"
docker compose exec --no-TTY app /app/venv/bin/python - \
  "http://127.0.0.1:8001/download?token=${prebody_token}" 1.5 \
  < "${smoke_dir}/abort-before-body.py" &
prebody_client_pid=$!
wait_for_value \
  "SELECT state FROM fh_download_reservations WHERE resource_id='${prebody_id}' ORDER BY created_at DESC LIMIT 1" \
  "reserved"
wait "${prebody_client_pid}"
wait_for_value \
  "SELECT state FROM fh_download_reservations WHERE resource_id='${prebody_id}' ORDER BY created_at DESC LIMIT 1" \
  "released"
expect "a pre-body abort leaves the token unused" "0" \
  "$(sql "SELECT used FROM fh_download_tokens WHERE token='${prebody_token}'")"
expect "a pre-body abort does not count" "0" \
  "$(sql "SELECT downloads FROM fh_files WHERE id='${prebody_id}'")"
expect "a pre-body abort releases the one-time claim" "1" \
  "$(sql "SELECT consumed_at IS NULL AND consume_reservation_id IS NULL FROM fh_files WHERE id='${prebody_id}'")"
expect "a pre-body abort leaves no active row" "0" \
  "$(sql "SELECT COUNT(*) FROM fh_active_downloads WHERE file_id='${prebody_id}'")"
expect "a pre-body abort does not move the metric" "${prebody_metric_before}" "$(download_metric)"

get_download_token "${range_id}"
range_complete_token="${DOWNLOAD_TOKEN}"
range_complete_status="$(curl --silent --show-error --range 0-262143 \
  --output "${work_dir}/range-complete.bin" --write-out '%{http_code}' \
  "${FILEHOST_CANONICAL_URL}/api/download?token=${range_complete_token}")"
expect "a complete Range request" "206" "${range_complete_status}"
expect "the Range payload size" "262144" "$(wc -c <"${work_dir}/range-complete.bin" | tr -d ' ')"
wait_for_value \
  "SELECT state FROM fh_download_reservations WHERE resource_id='${range_id}' ORDER BY created_at DESC LIMIT 1" \
  "completed"
expect "half of a file does not count" "0" "$(sql "SELECT downloads FROM fh_files WHERE id='${range_id}'")"
curl --fail --silent --show-error --range 262144- "${FILEHOST_CANONICAL_URL}/api/download?token=${range_complete_token}" \
  >>"${work_dir}/range-complete.bin"
cmp "${large_payload}" "${work_dir}/range-complete.bin" \
  || fail "a download in two parts" "the downloaded bytes differ from the upload"
wait_for_value "SELECT downloads FROM fh_files WHERE id='${range_id}'" "1"

upload_file "${large_payload}" 'ci-film.mp4'
film_answer="$(curl --silent --show-error --location --range 1000-1099 --output "${work_dir}/film.piece" \
  --write-out '%{http_code} %{url_effective}' "${FILEHOST_CANONICAL_URL}/api.php?action=preview&id=${UPLOADED_ID}")"
if [[ "${film_answer}" != "206 ${FILEHOST_CANONICAL_URL}/api/preview?"* ]]; then
  fail "a piece of a film" "expected 206 from /api/preview, got: ${film_answer}"
fi
cmp <(tail --bytes +1001 "${large_payload}" | head --bytes 100) "${work_dir}/film.piece" \
  || fail "a piece of a film" "its bytes differ from the upload"

large_size="$(stat --format %s "${large_payload}")"
fresh_upload_token "${LINENO}"
http_call --request POST --header 'X-Filename: ci-parts.bin' --header "X-Upload-Size: ${large_size}" \
  --header "X-Upload-Token: ${upload_token}" "${FILEHOST_CANONICAL_URL}/api/upload/start"
require_status "the start of an upload in parts" 200 "${LINENO}"
uploads_on_token=$((uploads_on_token + 1))
parts_key="$(printf '%s' "${HTTP_BODY}" | json_field key)"
curl --silent --output /dev/null --limit-rate 128k --max-time 2 \
  --header "X-Upload-Key: ${parts_key}" --header 'X-Upload-Offset: 0' \
  --data-binary "@${large_payload}" "${FILEHOST_CANONICAL_URL}/api/upload/part" || true
http_call --header "X-Upload-Key: ${parts_key}" "${FILEHOST_CANONICAL_URL}/api/upload/part"
require_status "what has arrived of an upload in parts" 200 "${LINENO}"
arrived="$(printf '%s' "${HTTP_BODY}" | json_field received)"
if (( arrived <= 0 || arrived >= large_size )); then
  fail "a broken part of an upload" "expected some of ${large_size} bytes, the server has ${arrived}"
fi
tail --bytes "+$((arrived + 1))" "${large_payload}" >"${work_dir}/parts.rest"
http_call --header "X-Upload-Key: ${parts_key}" --header "X-Upload-Offset: ${arrived}" \
  --data-binary "@${work_dir}/parts.rest" "${FILEHOST_CANONICAL_URL}/api/upload/part"
require_status "the rest of an upload in parts" 200 "${LINENO}"
http_call --request POST --header "X-Upload-Key: ${parts_key}" "${FILEHOST_CANONICAL_URL}/api/upload/finish"
require_status "the end of an upload in parts" 200 "${LINENO}"
expect "an upload in parts is the whole file" "$(sha256sum "${large_payload}" | cut -d ' ' -f 1)" \
  "$(sql "SELECT sha256 FROM fh_files WHERE id='${HTTP_BODY%%:*}'")"

# Kill the uvicorn process after its first body bytes. No finally block can run; after the
# short test lease expires, startup reaping must release the active row idempotently while
# retaining the already-consumed token and one-time claim.
upload_file "${large_payload}" 'ci-crash.bin'
crash_id="${UPLOADED_ID}"
sql "UPDATE fh_files SET one_time=1 WHERE id='${crash_id}'"
get_download_token "${crash_id}"
crash_token="${DOWNLOAD_TOKEN}"
curl --silent --show-error --output "${work_dir}/crash.bin" \
  "${FILEHOST_CANONICAL_URL}/api/download?token=${crash_token}" &
crash_curl_pid=$!
wait_for_value \
  "SELECT COUNT(*) FROM fh_download_reservations WHERE resource_id='${crash_id}' AND state='started'" \
  "1"
# supervisord is started with -c on the file below, which is also where its control socket is
# declared; supervisorctl's default config search would look for Debian's socket instead.
worker_pid="$(docker compose exec --no-TTY app \
  supervisorctl -c /etc/supervisor/conf.d/filehost.conf pid upload | tr -d '\r')"
if [[ ! "${worker_pid}" =~ ^[0-9]+$ ]] || (( worker_pid <= 1 )); then
  fail "supervisorctl pid upload" "no upload worker pid: '${worker_pid}'"
fi
# The shell builtin, so the image does not need procps for a `kill` binary.
docker compose exec --no-TTY --user root app sh -c 'kill -9 "$1"' sh "${worker_pid}"
wait "${crash_curl_pid}" || true

sleep 7
docker compose restart app
wait_ready
wait_for_value \
  "SELECT state FROM fh_download_reservations WHERE resource_id='${crash_id}' ORDER BY created_at DESC LIMIT 1" \
  "released"
expect "a crashed transfer keeps its token consumed" "1" \
  "$(sql "SELECT used FROM fh_download_tokens WHERE token='${crash_token}'")"
expect "a crashed transfer does not count" "0" \
  "$(sql "SELECT downloads FROM fh_files WHERE id='${crash_id}'")"
expect "startup reaping clears the active row" "0" \
  "$(sql "SELECT COUNT(*) FROM fh_active_downloads WHERE file_id='${crash_id}'")"
expect "a crashed transfer keeps the one-time claim" "1" \
  "$(sql "SELECT consumed_at IS NOT NULL FROM fh_files WHERE id='${crash_id}'")"

before_reap="$(sql "SELECT CONCAT(state,':',bytes_sent) FROM fh_download_reservations
  WHERE resource_id='${crash_id}' ORDER BY created_at DESC LIMIT 1")"
docker compose restart app
wait_ready
after_reap="$(sql "SELECT CONCAT(state,':',bytes_sent) FROM fh_download_reservations
  WHERE resource_id='${crash_id}' ORDER BY created_at DESC LIMIT 1")"
expect "reaping is idempotent across restarts" "${before_reap}" "${after_reap}"

echo "Docker transfer and interrupted-download smoke passed."
