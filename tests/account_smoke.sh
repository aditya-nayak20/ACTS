#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
work="$(mktemp -d)"
server=
cleanup() {
  if [[ -n "$server" ]]; then kill "$server" 2>/dev/null || true; fi
  rm -rf "$work"
}
trap cleanup EXIT
trap 'printf "HTTP smoke failed at line %s\n" "$LINENO" >&2; if [[ -f "$work/server.log" ]]; then tail -n 20 "$work/server.log" >&2; fi' ERR
a="$(openssl rand -hex 16)"
b="$(openssl rand -hex 16)"
c="$(openssl rand -hex 16)"
printf '%s\n' "$a" | php scripts/create-demo-user.php a@example.invalid 'Demo Alpha'
printf '%s\n' "$b" | php scripts/create-demo-user.php b@example.invalid 'Demo Beta'
printf '%s\n' "$c" | php scripts/create-demo-user.php c@example.invalid 'Demo Admin' admin
ACTS_MARKET_PAIRS=I-BTC_INR,B-BTC_USDT php -S 127.0.0.1:8092 -t httpdocs >"$work/server.log" 2>&1 &
server=$!
url=http://127.0.0.1:8092/account.php
for _ in {1..20}; do
  if curl --fail --silent "$url" >/dev/null; then break; fi
  sleep 1
done
login() {
  local key="$1" pass="$2" token code
  curl --fail --silent --cookie-jar "$work/$key" "$url" >"$work/$key.html"
  token="$(sed -n 's/.*name="csrf" value="\([a-f0-9]*\)".*/\1/p' "$work/$key.html" | head -1)"
  [[ ${#token} -eq 64 ]]
  printf '%s' "$pass" >"$work/$key.input"
  code="$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/$key" \
     --cookie-jar "$work/$key" --data-urlencode action=login --data-urlencode "csrf=$token" \
     --data-urlencode "email=$key@example.invalid" --data-urlencode "password@$work/$key.input" "$url")"
  [[ "$code" == 303 ]]
}
login a "$a"
login b "$b"
login c "$c"
curl --fail --silent --cookie "$work/a" "$url?user=2&id=2" > "$work/a.result"
curl --fail --silent --cookie "$work/b" "$url?user=1&id=1" > "$work/b.result"
grep -Fq 'a@example.invalid' "$work/a.result"
if grep -Fq 'b@example.invalid' "$work/a.result"; then echo 'User isolation failed' >&2; exit 1; fi
grep -Fq 'b@example.invalid' "$work/b.result"
if grep -Fq 'a@example.invalid' "$work/b.result"; then echo 'User isolation failed' >&2; exit 1; fi
code="$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/a" --data action=logout "$url")"
[[ "$code" == 403 ]]
curl --fail --silent "$url?user=1&id=1" > "$work/anon.result"
if grep -Fq 'a@example.invalid' "$work/anon.result"; then echo 'User isolation failed' >&2; exit 1; fi
echo 'PASS: two separate sessions, self-only account view, anonymous isolation, CSRF rejection.'

admin=http://127.0.0.1:8092/admin.php
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' "$admin")" == 401 ]]
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/a" "$admin?role=admin")" == 403 ]]
curl --fail --silent --cookie "$work/c" "$admin" >"$work/admin.result"
grep -Fq 'Admin status' "$work/admin.result"
grep -Fq 'Market sync worker' "$work/admin.result"
grep -Fq 'Not started' "$work/admin.result"
grep -Fq 'Market Feed Health' "$work/admin.result"
grep -Fq 'I-BTC_INR' "$work/admin.result"
grep -Fq 'B-BTC_USDT' "$work/admin.result"
[[ "$(grep -Fc 'Missing data' "$work/admin.result")" == 2 ]]
grep -Fq 'Automatic feed not verified' "$work/admin.result"
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/c" --data action=resume "$admin")" == 405 ]]
echo 'PASS: admin-only feed health lists expected missing pairs before the first worker run and refuses writes.'
strategies=http://127.0.0.1:8092/strategies.php
  curl --fail --silent --cookie "$work/a" "$strategies" >"$work/strategies.user"
  curl --fail --silent --cookie "$work/c" "$strategies" >"$work/strategies.admin"
  grep -Fq 'Strategy Builder' "$work/strategies.admin"
  grep -Fq 'Approval history' "$work/strategies.admin"
  if grep -Eq 'Strategy Builder|Approval history' "$work/strategies.user"; then
    echo 'Reviewer UI exposed to a user' >&2
    exit 1
  fi
  [[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/c" --data action=create "$strategies")" == 403 ]]
  echo 'PASS: reviewer-only Strategy Builder and history UI; strategy POST rejects missing CSRF.'
dashboard=http://127.0.0.1:8092/paper-dashboard.php
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' "$dashboard")" == 401 ]]
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/a" --data action=simulate "$dashboard")" == 405 ]]
curl --fail --silent --cookie "$work/a" "$dashboard?user=2" >"$work/dashboard"
grep -Fq 'Paper trading dashboard' "$work/dashboard"
grep -Fq 'INR account risk alerts' "$work/dashboard"
grep -Fq 'USDT account risk alerts' "$work/dashboard"
grep -Fq 'Below warning level' "$work/dashboard"
grep -Fq 'No INR wallets yet.' "$work/dashboard"
grep -Fq 'No USDT wallets yet.' "$work/dashboard"
echo 'PASS: read-only paper dashboard renders for its signed-in owner and rejects anonymous access and POST.'
chart=http://127.0.0.1:8092/market-chart.php
chart_data=http://127.0.0.1:8092/chart-data.php
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' "$chart")" == 401 ]]
curl --fail --silent --cookie "$work/a" --dump-header "$work/chart.headers" "$chart" >"$work/chart"
grep -Fq 'CoinDCX candlestick chart' "$work/chart"
grep -Fq 'market-chart.js' "$work/chart"
grep -Fq 'id="chart-pair" name="pair" value=""' "$work/chart"
grep -Fq 'Start live feed' "$work/chart"
grep -Fq 'OFF · no live connection' "$work/chart"
grep -Fq 'market-stream.js' "$work/chart"
grep -Fiq "script-src 'self'" "$work/chart.headers"
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/a" --data action=trade "$chart")" == 405 ]]
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' "$chart_data?pair=I-BTC_INR&interval=1m")" == 401 ]]
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/a" "$chart_data?pair=I-BTC_INR&interval=2m")" == 400 ]]
curl --fail --silent --cookie "$work/a" "$chart_data?pair=I-BTC_INR&interval=1m" >"$work/chart.json"
php -r '$r=json_decode(file_get_contents($argv[1]),true,32,JSON_THROW_ON_ERROR); exit($r["state"]==="missing" && $r["candles"]===[] && $r["live"]===false && $r["execution_allowed"]===false?0:1);' "$work/chart.json"
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/a" --data action=trade "$chart_data")" == 405 ]]
echo 'PASS: authenticated read-only chart HTML and JSON, valid interval, missing history and no orders.'
auto=http://127.0.0.1:8092/paper-auto.php
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' "$auto")" == 401 ]]
curl --fail --silent --cookie "$work/a" "$auto?user=2" >"$work/auto"
grep -Fq 'Decision history' "$work/auto"
grep -Fq 'No decisions recorded yet.' "$work/auto"
feed=http://127.0.0.1:8092/auto-feed.php
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/a" "$feed")" == 403 ]]
curl --fail --silent --cookie "$work/c" "$feed" >"$work/feed"
grep -Fq 'Feed safety controls' "$work/feed"
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/c" --data 'pair=I-BTC_INR&confirmation=RESUME+AUTO+PAPER' "$feed")" == 403 ]]
export_url=http://127.0.0.1:8092/paper-export.php
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' "$export_url")" == 401 ]]
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/a" "$export_url?from=oops")" == 400 ]]
curl --fail --silent --cookie "$work/a" --dump-header "$work/csv.headers" "$export_url?type=fills&quote=INR&user=2" >"$work/export.csv"
grep -Fiq 'Content-Type: text/csv' "$work/csv.headers"
grep -Fiq 'Content-Disposition: attachment; filename="acts-demo-fills-INR-' "$work/csv.headers"
grep -Fiq 'Cache-Control: private, no-store' "$work/csv.headers"
grep -Fq 'fill_id,settled_utc,pair,quote_currency' "$work/export.csv"
echo 'PASS: read-only CSV endpoint requires login and returns a private CSV attachment.'
compare=http://127.0.0.1:8092/strategy-comparison.php
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' "$compare")" == 401 ]]
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/a" --data quote=INR "$compare")" == 405 ]]
curl --fail --silent --cookie "$work/a" "$compare?quote=INR&user=2" >"$work/compare"
grep -Fq 'Paper strategy comparison' "$work/compare"
grep -Fq 'No priced fills in this range.' "$work/compare"
check=http://127.0.0.1:8092/setup-check.php
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' "$check")" == 401 ]]
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/a" "$check")" == 403 ]]
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/c" --data action=verify "$check")" == 405 ]]
curl --fail --silent --cookie "$work/c" "$check" >"$work/setup"
grep -Fq 'ACTS setup check' "$work/setup"
grep -Fq 'Recorded checksums match this checkout' "$work/setup"
grep -Fq 'Not needed for normal paper trading.' "$work/setup"
probe=http://127.0.0.1:8092/openrouter-check.php
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' "$probe")" == 401 ]]
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/a" "$probe")" == 403 ]]
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/c" --data action=probe "$probe")" == 403 ]]
curl --fail --silent --cookie "$work/c" "$probe" >"$work/probe"
grep -Fq 'No connection test in this session yet.' "$work/probe"
probe_token=$(sed -n 's/.*name="csrf" value="\([a-f0-9]*\)".*/\1/p' "$work/probe" | head -1)
[[ ${#probe_token} -eq 64 ]]
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/c" --data "action=probe&csrf=$probe_token" "$probe")" == 303 ]]
curl --fail --silent --cookie "$work/c" "$probe" >"$work/probe"
grep -Fq 'OpenRouter is off. No request was sent.' "$work/probe"
echo 'PASS: admin-only probe, CSRF checks and no request when the provider is off.'
walk=http://127.0.0.1:8092/walk-forward.php
grep -Fq 'href="walk-forward.php"' "$work/dashboard"
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' "$walk")" == 401 ]]
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/a" --data action=run "$walk")" == 403 ]]
curl --fail --silent --cookie "$work/a" "$walk" >"$work/walk"
walk_token="$(sed -n 's/.*name="csrf" value="\([a-f0-9]*\)".*/\1/p' "$work/walk" | head -1)"
[[ ${#walk_token} -eq 64 ]]
walk_fields=(-F "csrf=$walk_token" -F lookbacks=2,3 -F capital=100.00 -F fee=100 -F slip=100 -F calibration=5 -F test=2)
curl --fail --silent --cookie "$work/a" "${walk_fields[@]}" \
     -F 'candles=@tests/fixtures/walk_forward_demo.csv' "$walk" >"$work/walk.result"
grep -Fq 'Test windows: 2' "$work/walk.result"
grep -Fq 'Test window 2' "$work/walk.result"
grep -Fq 'Buy-and-hold net P&amp;L' "$work/walk.result"
curl --fail --silent --cookie "$work/b" "$walk" >"$work/walk.other"
if grep -Fq 'Test windows: 2' "$work/walk.other"; then echo 'Backtest results exposed to another session.' >&2; exit 1; fi
printf 'not a candle CSV\n' >"$work/bad.csv"
[[ "$(curl --silent --output "$work/walk.bad" --write-out '%{http_code}' --cookie "$work/a" "${walk_fields[@]}" -F "candles=@$work/bad.csv" "$walk")" == 422 ]]
grep -Fq 'CSV header must be' "$work/walk.bad"
echo 'PASS: signed-in walk-forward upload, private transient results, CSRF and malformed CSV rejection.'
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/a" --data action=download "$walk")" == 403 ]]
curl --fail --silent --cookie "$work/a" "${walk_fields[@]}" -F action=download \
     -F 'candles=@tests/fixtures/walk_forward_demo.csv;filename=private-candles.csv' \
     -D "$work/walk.csv.headers" "$walk" >"$work/walk.csv"
grep -Fiq 'Content-Type: text/csv' "$work/walk.csv.headers"
grep -Fiq 'filename="acts-walk-forward.csv"' "$work/walk.csv.headers"
if grep -Fq 'private-candles.csv' "$work/walk.csv"; then echo 'Input filename leaked into export.' >&2; exit 1; fi
php -r '$f=fopen($argv[1],"rb"); $h=fgetcsv($f,0,",","\"",""); $a=fgetcsv($f,0,",","\"",""); $b=fgetcsv($f,0,",","\"",""); exit($h[9]==="net_pnl" && $h[11]==="drawdown_percent" && $a[0]==="1" && $a[7]==="100" && $b[0]==="2" && $b[9]==="-0.23" && $h[14]==="buy_hold_net_pnl" && $a[14]==="3.89" && $b[15]==="0.00" && fgetcsv($f,0,",","\"","")===false ? 0 : 1);' "$work/walk.csv"
echo 'PASS: signed-in CSV download, one computed row per window, fixed filename and export CSRF.'
health=http://127.0.0.1:8092/wallet-health.php
grep -Fq 'href="wallet-health.php"' "$work/dashboard"
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' "$health")" == 401 ]]
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/a" --data action=repair "$health")" == 405 ]]
curl --fail --silent --cookie "$work/a" -D "$work/health.headers" "$health" >"$work/health"
curl --fail --silent --cookie "$work/a" "$health?user=2&owner=3" >"$work/health.other"
grep -Fqi 'Cache-Control: private, no-store' "$work/health.headers"
grep -Fq 'No demo wallets yet' "$work/health"
cmp "$work/health" "$work/health.other"
echo 'PASS: signed-in Wallet Health is read-only, not cacheable and ignores requested owner IDs.'
daily=http://127.0.0.1:8092/paper-daily.php
grep -Fq 'href="paper-daily.php"' "$work/dashboard"
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' "$daily")" == 401 ]]
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/a" --data action=run "$daily")" == 405 ]]
curl --fail --silent --cookie "$work/a" "$daily?date=2001-01-01&user=2" >"$work/daily"
grep -Fq 'Daily Paper Activity' "$work/daily"
grep -Fq 'Recorded NO TRADE' "$work/daily"
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/a" "$daily?date=bad")" == 422 ]]
echo 'PASS: private read-only daily activity screen and invalid date rejection.'
access=http://127.0.0.1:8092/admin-access.php
grep -Fq 'href="admin-access.php"' "$work/admin.result"
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' "$access")" == 401 ]]
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/a" "$access")" == 403 ]]
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/c" --data role=admin "$access")" == 405 ]]
curl --fail --silent --cookie "$work/c" "$access" >"$work/access"
grep -Fq 'Admin Access Overview' "$work/access"
grep -Fq '<dt>Active accounts</dt><dd>2</dd>' "$work/access"
grep -Fq '<dt>Active accounts</dt><dd>1</dd>' "$work/access"
grep -Fq '<dt>Review strategies</dt><dd>Granted</dd>' "$work/access"
if grep -Eq 'example.invalid|Demo Alpha|Demo Beta|password_hash' "$work/access"; then echo 'Private user data exposed.' >&2; exit 1; fi
bash tests/api_smoke.sh http://127.0.0.1:8092 "$work/a" "$work/b"
bash tests/developer_dashboard_smoke.sh "$work" before
plan=http://127.0.0.1:8092/paper-position-plan.php
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' "$plan")" == 401 ]]
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/a" --data order=1 "$plan")" == 405 ]]
curl --fail --silent --cookie "$work/a" -D "$work/plan.headers" "$plan?calculate=1&quote=INR&entry=10000&funds=100.10" > "$work/plan"
grep -Fqi 'Cache-Control: private, no-store' "$work/plan.headers"
grep -Fq 'Risk-to-Reward and Position Size Preview' "$work/plan"
grep -Fq 'No execution is allowed by this preview.' "$work/plan"
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/a" "$plan?calculate=1&quote=BAD&entry=1&funds=1")" == 400 ]]
echo 'PASS: authenticated planning preview and invalid/write request refusal.'
dd=http://127.0.0.1:8092/paper-drawdown.php
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' "$dd")" == 401 ]]
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/a" --data 'action=capture&quote=INR' "$dd")" == 403 ]]
curl --fail --silent --cookie "$work/a" -D "$work/dd.headers" "$dd" > "$work/dd"
grep -Fqi 'Cache-Control: private, no-store' "$work/dd.headers"
grep -Fq 'Sampled Paper Equity and Drawdown' "$work/dd"
grep -Fq 'INSUFFICIENT_EVIDENCE' "$work/dd"
echo 'PASS: private drawdown evidence page and CSRF capture guard.'


rules=http://127.0.0.1:8092/master-trading-rules.php
grep -Fq 'href="master-trading-rules.php"' "$work/admin.result"
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' "$rules")" == 401 ]]
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/a" "$rules")" == 403 ]]
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/c" --data enable=1 "$rules")" == 405 ]]
curl --fail --silent --cookie "$work/c" -D "$work/rules.headers" "$rules" > "$work/rules"
grep -Fqi 'Cache-Control: private, no-store' "$work/rules.headers"
grep -Fq '150 rules / 13 categories' "$work/rules"
grep -Fq 'LIVE OFF' "$work/rules"
curl --fail --silent --cookie "$work/c" "$rules?analyze=1&pair=I-NOTFOUND_INR&interval=1m&period=14&trend_bps=50" > "$work/rules.analysis"
grep -Fq 'REVIEW_REQUIRED' "$work/rules.analysis"
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/c" "$rules?analyze=1&period=99")" == 400 ]]
echo 'PASS: admin-only master trading rules page, missing data and invalid inputs.'

live=http://127.0.0.1:8092/live-trading.php
grep -Fq 'href="live-trading.php"' "$work/admin.result"
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' "$live")" == 401 ]]
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/a" "$live")" == 403 ]]
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/c" --data action=enable "$live")" == 405 ]]
curl --fail --silent --cookie "$work/c" "$live?mode=live&enable=1" >"$work/live"
grep -Fq 'Live Trading OFF' "$work/live"
grep -Fq '<button type="button" disabled' "$work/live"
grep -Fq 'Locked: this build cannot place real-money orders.' "$work/live"
grep -Fq 'Emergency Stop (paper)' "$work/live"
grep -Fq 'Demo evidence (read only)' "$work/live"
grep -Fq 'fixture only not live evidence' "$work/live"
grep -Fq 'fixture only not live evidence' "$work/live"
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/c" --data action=pause_paper "$live")" == 403 ]]
live_csrf="$(sed -n 's/.*name="csrf" value="\([a-f0-9]*\)".*/\1/p' "$work/live" | head -1)"
[[ ${#live_csrf} -eq 64 ]]
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/c" --data action=pause_paper --data "csrf=$live_csrf" "$live")" == 303 ]]
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/c" --data action=resume --data "csrf=$live_csrf" "$live")" == 405 ]]
pilot=http://127.0.0.1:8092/paper-pilot.php
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' "$pilot")" == 401 ]]
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/a" "$pilot")" == 403 ]]
curl --fail --silent --cookie "$work/c" "$pilot?from=2001-01-01&to=2001-01-02" >"$work/pilot"
grep -Fq 'Paper Pilot Evidence' "$work/pilot"
grep -Fq 'Missing paper minutes</dt><dd>1440' "$work/pilot"
demo_pairs=http://127.0.0.1:8092/demo-pairs.php
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' "$demo_pairs")" == 401 ]]
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/a" "$demo_pairs")" == 403 ]]
curl --fail --silent --cookie "$work/c" "$demo_pairs" >"$work/demo-pairs"
grep -Fq 'Demo pair settings' "$work/demo-pairs"
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/c" --data action=on "$demo_pairs")" == 403 ]]
pair_token="$(sed -n 's/.*name="csrf" value="\([a-f0-9]*\)".*/\1/p' "$work/demo-pairs" | head -1)"
[[ ${#pair_token} -eq 64 ]]
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/c" --data "csrf=$pair_token&action=on&plan_id=999999&confirmation=ENABLE+DEMO+AUTO" "$demo_pairs")" == 409 ]]
demo_chart=http://127.0.0.1:8092/demo-chart.php
demo_chart_data=http://127.0.0.1:8092/demo-chart-data.php
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' "$demo_chart")" == 401 ]]
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/a" "$demo_chart")" == 403 ]]
curl --fail --silent --cookie "$work/c" "$demo_chart" >"$work/demo-chart"
grep -Fq 'Demo exchange candlestick chart' "$work/demo-chart"
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/c" --data action=trade "$demo_chart_data")" == 405 ]]
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/c" "$demo_chart_data?plan_id=999999&interval=1m")" == 403 ]]
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/c" "$demo_chart_data?plan_id=1&interval=2m")" == 400 ]]
live_risk=http://127.0.0.1:8092/live-risk-settings.php
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' "$live_risk")" == 401 ]]
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/a" "$live_risk")" == 403 ]]
curl --fail --silent --cookie "$work/c" "$live_risk" >"$work/live-risk"
grep -Fq 'CONFIGURATION DRAFT ONLY' "$work/live-risk"
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/c" --data action=on "$live_risk")" == 403 ]]
live_preview=http://127.0.0.1:8092/live-order-preview.php
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' "$live_preview")" == 401 ]]
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/a" "$live_preview")" == 403 ]]
curl --fail --silent --cookie "$work/c" "$live_preview" >"$work/live-preview"
grep -Fq 'LIVE OFF · OFFLINE HYPOTHETICAL CHECK' "$work/live-preview"
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/c" --data action=order "$live_preview")" == 403 ]]
preview_token="$(sed -n 's/.*name="csrf" value="\([a-f0-9]*\)".*/\1/p' "$work/live-preview" | head -1)"
curl --fail --silent --cookie "$work/c" --data "csrf=$preview_token&symbol=BTCINR&side=buy" "$live_preview" >"$work/live-preview-result"
grep -Fq 'MISSING_DRAFT' "$work/live-preview-result"
live_market=http://127.0.0.1:8092/live-market-check.php
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' "$live_market")" == 401 ]]
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/a" "$live_market")" == 403 ]]
curl --fail --silent --cookie "$work/c" "$live_market" >"$work/live-market"
grep -Fq 'PUBLIC EXCHANGE FILTERS ONLY' "$work/live-market"
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/c" --data action=order "$live_market")" == 403 ]]
market_token="$(sed -n 's/.*name="csrf" value="\([a-f0-9]*\)".*/\1/p' "$work/live-market" | head -1)"
curl --fail --silent --cookie "$work/c" --data "csrf=$market_token&pair=I-BTC_INR&quantity=0.001&price=1000" "$live_market" >"$work/live-market-result"
grep -Fq 'PUBLIC_FILTERS_UNVERIFIED' "$work/live-market-result"
demo_queue=http://127.0.0.1:8092/demo-exchanges.php
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' "$demo_queue")" == 401 ]]
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/a" "$demo_queue")" == 403 ]]
curl --fail --silent --cookie "$work/c" "$demo_queue" >"$work/demo-queue"
grep -Fq 'Terminal orders awaiting verified fills: 0' "$work/demo-queue"
grep -Fq 'Recorded opening baselines: 0' "$work/demo-queue"
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/c" --data action=order "$demo_queue")" == 405 ]]
demo_ready=http://127.0.0.1:8092/demo-readiness.php
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' "$demo_ready")" == 401 ]]
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/a" "$demo_ready")" == 403 ]]
curl --fail --silent --cookie "$work/c" "$demo_ready" >"$work/demo-ready"
grep -Fq 'Demo Trading Readiness' "$work/demo-ready"
grep -Fq 'LOCAL_CHECKS_PENDING' "$work/demo-ready"
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/c" --data action=trade "$demo_ready")" == 405 ]]
protective=http://127.0.0.1:8092/demo-protection-readiness.php
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' "$protective")" == 401 ]]
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/a" "$protective?user=3")" == 403 ]]
curl --fail --silent --cookie "$work/c" "$protective?user=1" >"$work/protective"
grep -Fq 'Demo Protection Status' "$work/protective"
grep -Fq 'PROTECTION_SUBMISSION_TEST_FIXTURE_ONLY' "$work/protective"
grep -Fq 'IST /' "$work/protective"
grep -Fq 'LIVE OFF' "$work/protective"
grep -Fq 'demo-protection-readiness.php' "$work/demo-ready"
grep -Fq 'demo-protection-readiness.php' "$work/demo-queue"
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/c" --data action=trade "$protective")" == 405 ]]
echo 'PASS: read-only protective demo audit HTTP session ACL, fixture/local blocker, IST-first, no write route.'
preflight=http://127.0.0.1:8092/demo-local-preflight.php
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' "$preflight")" == 401 ]]
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/a" "$preflight?user=3")" == 403 ]]
curl --fail --silent --cookie "$work/c" "$preflight?user=1" >"$work/preflight"
grep -Fq 'Local Demo Preflight' "$work/preflight"
grep -Fq 'NO KEYS READ' "$work/preflight"
grep -Fq 'SIGNED_FEE_AND_BAND' "$work/preflight"
grep -Fq 'IST /' "$work/preflight"
grep -Fq 'demo-local-preflight.php' "$work/demo-ready"
if grep -Fq 'demo-exchange.php submit' "$work/preflight"; then exit 1; fi
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/c" --data action=trade "$preflight")" == 405 ]]
echo 'PASS: HTTP local preflight metadata-only ACL, explicit actual capability blockers, IST-first and no submit route.'
demo_pilot=http://127.0.0.1:8092/demo-pilot.php
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' "$demo_pilot")" == 401 ]]
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/a" "$demo_pilot")" == 403 ]]
curl --fail --silent --cookie "$work/c" "$demo_pilot" >"$work/demo-pilot"
grep -Fq 'Demo Pilot Evidence' "$work/demo-pilot"
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/c" "$demo_pilot?plan=999999")" == 403 ]]
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/c" --data action=trade "$demo_pilot")" == 405 ]]
demo_pnl=http://127.0.0.1:8092/demo-pnl.php
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' "$demo_pnl")" == 401 ]]
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/a" "$demo_pnl")" == 403 ]]
curl --fail --silent --cookie "$work/c" "$demo_pnl" >"$work/demo-pnl"
grep -Fq 'Demo realized profit/loss' "$work/demo-pnl"
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/c" --data action=order "$demo_pnl")" == 405 ]]
php tests/revoke_demo_admin.php
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/c" "$live")" == 403 ]]
echo 'PASS: live status remains OFF, ON control locked, unauthorized and forged enable requests refused.'
bash tests/developer_dashboard_smoke.sh "$work" after
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/c" "$rules")" == 403 ]]

[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/c" "$access")" == 403 ]]
echo 'PASS: admin overview role counts and permission matrix, no user details, and revocation enforced.'
[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --cookie "$work/c" "$admin")" == 403 ]]
echo 'PASS: admin status denies guest/user, permits seeded admin and honors immediate permission revocation.'
