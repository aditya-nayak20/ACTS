#!/usr/bin/env bash
# Run during account_smoke.sh after its login fixtures are established,
# before its final permission-revocation test. No new accounts are created.
set -euo pipefail
base="${1:?base URL required}/api/v1"
cookie_a="${2:?first user session cookie file required}"
cookie_b="${3:?second user session cookie file required}"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
get() {
  local url="$1" cookie="${2:-}" expected="$3"
  local -a opts=()
  [[ -z "$cookie" ]] || opts=(--cookie "$cookie")
  local code
  code="$(curl --silent --show-error --output "$work/data" --dump-header "$work/headers" --write-out '%{http_code}' "${opts[@]}" "$base/$url")"
  [[ "$code" == "$expected" ]]
  grep -Eiq '^Content-Type: application/json' "$work/headers"
}
assert_json() {
  php -r '$j=json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR);
  if (($j["version"]??null)!==1 || ($j["mode"]??null)!=="paper" || ($j["live"]??null)!==false || !array_key_exists("data",$j) || !array_key_exists("error",$j)) exit(1);
  if ($argv[2]!=="ok") { if ($j["ok"]!==false || $j["data"]!==null || $j["error"]["code"]!==$argv[2]) exit(1); }
  else if ($j["ok"]!==true || $j["error"]!==null || !is_array($j["data"])) exit(1);' "$work/data" "$1"
}
get 'status.php' '' 401; assert_json SIGN_IN_REQUIRED
get 'status.php' "$cookie_a" 200; assert_json ok
get 'dashboard.php' "$cookie_a" 200; assert_json ok
get 'daily.php?date=2001-01-01' "$cookie_a" 200; assert_json ok
get 'history.php?from=2001-01-01&to=2001-01-01&limit=2&page=1' "$cookie_a" 200; assert_json ok
php -r '$j=json_decode(file_get_contents($argv[1]),true)["data"]; if ($j["items"]!==[] || $j["pagination"]!==["page"=>1,"limit"=>2,"total"=>0,"next_page"=>null]) exit(1);' "$work/data"
get 'history.php?type=decisions&limit=3' "$cookie_b" 200; assert_json ok
get 'history.php?user=2' "$cookie_a" 422; assert_json INVALID_QUERY
get 'history.php?limit=101' "$cookie_a" 422; assert_json INVALID_QUERY
get 'history.php?page%5B%5D=1' "$cookie_a" 422; assert_json INVALID_QUERY
get 'daily.php?date=not-a-date' "$cookie_a" 422; assert_json INVALID_QUERY
code="$(curl --silent --output "$work/data" --write-out '%{http_code}' --cookie "$cookie_a" --data action=trade "$base/status.php")"
[[ "$code" == 405 ]]; assert_json METHOD_NOT_ALLOWED
# Deterministic rate-window boundaries independently of wall-clock rollover.
php -r 'require "private/services/paper_api.php"; $s=[]; for ($i=0;$i<60;$i++) { if (acts_api_rate_limit($s,120)!==0) exit(1); } if (acts_api_rate_limit($s,121)!==59 || acts_api_rate_limit($s,180)!==0) exit(1);'
# Verify HTTP quota enforcement. Two full windows of requests allow for one rollover.
limited=false
for _ in {1..125}; do
  code="$(curl --silent --show-error --output "$work/data" --dump-header "$work/headers" --write-out '%{http_code}' --cookie "$cookie_a" "$base/status.php")"
  if [[ "$code" == 429 ]]; then
    assert_json RATE_LIMITED
    grep -Eiq '^Retry-After: [0-9]+' "$work/headers"
    limited=true; break
  fi
  [[ "$code" == 200 ]]
done
[[ "$limited" == true ]]
get 'status.php' "$cookie_b" 200; assert_json ok
echo 'PASS: v1 paper JSON API, bounded history, owner session/allowlist, method guard, independent rate limit.'
