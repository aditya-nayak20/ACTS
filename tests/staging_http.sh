#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
[[ "${ACTS_ENV:-}" == test && "${ACTS_DB_NAME:-}" == acts_test_stage &&
   "${ACTS_DB_HOST:-}" == 127.0.0.1 ]]
umask 077
work="$(mktemp -d)"
server=
cleanup() {
  if [[ -n "$server" ]]; then kill "$server" 2>/dev/null || true; wait "$server" 2>/dev/null || true; fi
  rm -rf "$work"
}
trap cleanup EXIT
base=http://127.0.0.1:8093
php -S 127.0.0.1:8093 -t httpdocs >"$work/php.log" 2>&1 &
server=$!
for attempt in {1..20}; do
  if curl -fsS "$base/account.php" > /dev/null 2>&1; then break; fi
  [[ "$attempt" != 20 ]]
  sleep 1
done

page() { curl -fsS --cookie "$work/$1.cookie" "$base/$2"; }
csrf() { page "$1" "$2" | sed -n 's/.*name="csrf" value="\([a-f0-9]*\)".*/\1/p' | head -1; }
expect() {
  local want="$1" who="$2" path="$3" code
  shift 3
  code=$(curl --silent --show-error --max-time 20 --cookie "$work/$who.cookie" --cookie-jar "$work/$who.cookie" \
    --output "$work/response" --write-out '%{http_code}' "$@" "$base/$path")
  if [[ "$code" != "$want" ]]; then
    printf 'Expected %s from %s as %s, got %s\n' "$want" "$path" "$who" "$code" >&2
    exit 1
  fi
}

for who in alice bob admin; do
  pass=$(openssl rand -hex 20)
  printf '%s' "$pass" > "$work/$who.pass"
  if [[ "$who" == admin ]]; then
    printf '%s\n' "$pass" | php scripts/create-demo-user.php "$who@example.invalid" 'Stage administrator' admin
  else
    printf '%s\n' "$pass" | php scripts/create-demo-user.php "$who@example.invalid" "Stage $who"
  fi
  expect 200 "$who" account.php
  login_token=$(sed -n 's/.*name="csrf" value="\([a-f0-9]*\)".*/\1/p' "$work/response" | head -1)
  [[ ${#login_token} == 64 ]]
  expect 303 "$who" account.php --data-urlencode action=login --data-urlencode "csrf=$login_token" \
    --data-urlencode "email=$who@example.invalid" --data-urlencode "password@$work/$who.pass"
done
at=$(csrf admin strategies.php); ut=$(csrf alice paper.php); bt=$(csrf bob paper.php)
[[ ${#at} == 64 && ${#ut} == 64 && ${#bt} == 64 ]]
expect 403 alice admin.php
expect 404 alice advisor.php
expect 200 alice free-advisor.php
grep -Fq 'Free advisor is disabled' "$work/response"
expect 403 alice risk.php --data-urlencode "csrf=$ut" --data-urlencode action=resume
expect 303 admin strategies.php --data-urlencode "csrf=$at" -d 'action=create&quote=INR&title=Stage+paper+policy&amount=40.00'
page admin strategies.php >"$work/s"
grep -Fq 'Stage paper policy v2' "$work/s"
id=$(sed -n 's/.*name="strategy_id" value="\([0-9]*\)".*/\1/p' "$work/s" | head -1)
[[ "$id" =~ ^[0-9]+$ ]]
expect 409 alice strategies.php -d "csrf=$ut&action=enable&strategy_id=$id&amount=40.00"
expect 303 admin strategies.php -d "csrf=$at&action=approve&strategy_id=$id"
expect 409 alice strategies.php -d "csrf=$ut&action=enable&strategy_id=$id&amount=40.01"
expect 303 alice strategies.php -d "csrf=$ut&action=enable&strategy_id=$id&amount=40.00"
expect 303 alice paper.php -d "csrf=$ut&action=open"
expect 303 bob paper.php -d "csrf=$bt&action=open"
buy_key=$(openssl rand -hex 16)
sell_key=$(openssl rand -hex 16)
buy="csrf=$ut&action=simulate&strategy_id=$id&side=buy&units=3&request_key=$buy_key"
sell="csrf=$ut&action=simulate&strategy_id=$id&side=sell&units=1&request_key=$sell_key"
expect 409 alice paper.php -d "$buy"
grep -Fq 'STOPPED_OR_UNVERIFIED' "$work/response"
expect 303 admin risk.php -d "csrf=$at&action=resume" --data-urlencode 'confirmation=RESUME PAPER'
expect 303 alice paper.php -d "$buy"
expect 303 alice paper.php -d "$buy"
expect 303 alice paper.php -d "$sell"
page alice paper.php >"$work/a"
grep -Fq 'INR 9979.80' "$work/a"
grep -Fq 'Wallet and ledger match (2 fills checked).' "$work/a"
page bob paper.php >"$work/b"
grep -Fq 'INR 10000.00' "$work/b"
grep -Fq 'No fills yet.' "$work/b"
page alice alerts.php >"$work/alerts"
[[ $(grep -Fc 'Simulated fill' "$work/alerts") == 2 ]]
alert=$(sed -n 's/.*name="alert_id" value="\([0-9]*\)".*/\1/p' "$work/alerts" | head -1)
[[ "$alert" =~ ^[0-9]+$ ]]
expect 409 bob alerts.php -d "csrf=$bt&action=read&alert_id=$alert"
expect 303 alice alerts.php -d "csrf=$ut&action=read&alert_id=$alert"
expect 303 admin risk.php -d "csrf=$at&action=pause"
expect 409 alice paper.php -d "csrf=$ut&action=simulate&strategy_id=$id&side=buy&units=1&request_key=$(openssl rand -hex 16)"
grep -Fq 'STOPPED_OR_UNVERIFIED' "$work/response"
echo 'PASS: staging HTTP verified authorization, approval, limits, buy/sell, replay, ledger, private alerts and Emergency Stop.'
