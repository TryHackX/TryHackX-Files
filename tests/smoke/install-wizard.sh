#!/usr/bin/env bash
set -Eeuo pipefail
shopt -s inherit_errexit

smoke_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=tests/smoke/gh-annotate.sh
. "${smoke_dir}/gh-annotate.sh"

: "${FILEHOST_CANONICAL_URL:?FILEHOST_CANONICAL_URL is required}"
: "${FILEHOST_INSTALL_TOKEN:?FILEHOST_INSTALL_TOKEN is required}"
: "${MYSQL_DATABASE:?MYSQL_DATABASE is required}"
: "${MYSQL_USER:?MYSQL_USER is required}"
: "${MYSQL_PASSWORD:?MYSQL_PASSWORD is required}"

work_dir="$(mktemp -d)"
trap 'rm -rf -- "${work_dir}"' EXIT
page="${FILEHOST_CANONICAL_URL}/install.php"
jar="${work_dir}/cookies.txt"
csrf=""

fail() {
  echo "$1: $2" >&2
  gh_annotate_error "Installer: $1" "$2" "tests/smoke/install-wizard.sh" "${BASH_LINENO[0]}"
  gh_annotate_compose_logs "Installer: container log tail" app
  exit 1
}

request() {
  curl --silent --show-error --max-time 300 --cookie "${jar}" --cookie-jar "${jar}" "$@"
}

read_csrf() {
  local html
  html="$(request "${page}")" || fail "page" "the installer does not answer"
  if [[ "${html}" =~ (filehost-installer-csrf\"\ content|installer_bootstrap_csrf\"\ value)=\"([a-f0-9]{64})\" ]]; then
    csrf="${BASH_REMATCH[2]}"
  else
    fail "page" "no form in the answer: ${html:0:300}"
  fi
}

step() {
  local name="$1" payload="$2" answer
  answer="$(request --header 'Content-Type: application/json' --header "X-Installer-CSRF: ${csrf}" \
    --data "${payload}" "${page}?api=${name}")" || fail "step ${name}" "no answer"
  echo "${name}: ${answer}"
  jq --exit-status '.success == true' >/dev/null <<<"${answer}" || fail "step ${name}" "${answer}"
}

for _ in {1..60}; do
  [[ "$(curl --silent --output /dev/null --write-out '%{http_code}' "${page}" || true)" == "200" ]] && break
  sleep 1
done

read_csrf
request --output /dev/null --data-urlencode "installer_bootstrap_csrf=${csrf}" \
  --data-urlencode "bootstrap_token=${FILEHOST_INSTALL_TOKEN}" "${page}"
read_csrf

step requirements '{}'
step test_db "$(jq --null-input --arg name "${MYSQL_DATABASE}" --arg user "${MYSQL_USER}" --arg pass "${MYSQL_PASSWORD}" \
  '{host: "db", name: $name, user: $user, pass: $pass, prefix: "fh_"}')"
step db_prepare '{}'
step create_tables '{}'
step default_settings "$(jq --null-input --arg url "${FILEHOST_CANONICAL_URL}" '{app_name: "FileHost CI", canonical_url: $url}')"
step create_admin '{"username": "browser", "email": "browser@example.org", "password": "Browser-walk-1"}'
step write_config '{}'
step finalize '{}'

closed="$(curl --silent --output /dev/null --write-out '%{http_code}' "${page}" || true)"
[[ "${closed}" == "404" ]] || fail "after the last step" "install.php still answers ${closed}"
echo "The installer finished and closed itself."
