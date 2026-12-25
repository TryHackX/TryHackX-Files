#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/../smoke"

check() {
  if [[ "$2" != "$3" ]]; then
    printf 'not ok - %s\n  expected: %s\n  got:      %s\n' "$1" "$3" "$2" >&2
    exit 1
  fi
  printf 'ok   - %s\n' "$1"
}

annotate() { GITHUB_ACTIONS=1 bash gh-annotate.sh error "$@"; }

check "a short message passes unchanged" "$(annotate 'Title: one' $'first\n100%')" \
  '::error title=Title%3A one::first%0A100%25'

long="$(for number in {1..60}; do printf 'line %02d %s\n' "${number}" "$(printf 'x%.0s' {1..140})"; done; printf 'ERROR: failed to solve')"
answer="$(annotate 'Build' "${long}")"
[[ "${answer}" == *'ERROR: failed to solve' ]] || check "a long message keeps its end" "${answer: -60}" 'ERROR: failed to solve'
check "a long message keeps its end" "${answer: -22}" 'ERROR: failed to solve'
[[ "${answer}" != *'line 01'* ]] || check "a long message loses its beginning" "line 01 is there" "gone"
(( ${#answer} < 4000 )) || check "a long message is cut" "${#answer}" "under 4000"

check "outside GitHub nothing is printed" "$(env -u GITHUB_ACTIONS bash gh-annotate.sh error 'Title' 'text')" ''
echo "all checks passed"
