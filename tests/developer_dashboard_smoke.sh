#!/usr/bin/env bash
set -euo pipefail
# Called by account_smoke.sh with its active server and cookie directory.
work="${1:?account smoke fixture directory required}"
phase="${2:-before}"
endpoint=http://127.0.0.1:8092/developer-dashboard.php
if [[ "$phase" == after ]]; then
  [[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/c" "$endpoint")" == 403 ]]
  echo 'PASS: Developer Dashboard honors immediate admin permission revocation.'
  exit 0
fi
[[ "$phase" == before ]]
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' "$endpoint")" == 401 ]]
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/a" "$endpoint?role=admin")" == 403 ]]
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/c" --data action=apply "$endpoint")" == 405 ]]
curl --fail --silent --cookie "$work/c" -D "$work/developer.headers" "$endpoint" >"$work/developer"
grep -Fqi 'Cache-Control: private, no-store' "$work/developer.headers"
grep -Fq 'Developer Dashboard' "$work/developer"
grep -Fq 'Live trading: disabled.' "$work/developer"
grep -Fq 'Recorded checksums match this checkout' "$work/developer"
grep -Fq '20261220_001_create_market.sql' "$work/developer"
grep -Fq 'Verified applied' "$work/developer"
if grep -Eq 'example.invalid|Demo Alpha|Demo Beta|ACTS_DB_PASSWORD|OPENROUTER_API_KEY|\$2y\$' "$work/developer"; then
  echo 'Sensitive data exposed in developer dashboard' >&2; exit 1
fi
echo 'PASS: admin-only Developer Dashboard is read-only and exposes only engineering metadata.'
