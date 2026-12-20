<?php
declare(strict_types=1);
require __DIR__ . '/../private/services/market_data.php';

function verify_market(bool $ok, string $reason): void
{
    if (!$ok) {
        fwrite(STDERR, $reason . "\n");
        exit(1);
    }
}

$now = 1800000000000;
$markets = [
    ['pair'=>'I-BTC_INR','target_currency_short_name'=>'BTC','base_currency_short_name'=>'INR','status'=>'active'],
    ['pair'=>'B-BTC_USDT','target_currency_short_name'=>'BTC','base_currency_short_name'=>'USDT','status'=>'active'],
    ['pair'=>'X-ETH_USDT','target_currency_short_name'=>'ETH','base_currency_short_name'=>'USDT','status'=>'inactive'],
    ['pair'=>'B-ETH_BTC','target_currency_short_name'=>'ETH','base_currency_short_name'=>'BTC','status'=>'active'],
];
$bar = ['time'=>$now-60000,'open'=>100,'high'=>105,'low'=>99,'close'=>103,'volume'=>0];
$forming = array_replace($bar, ['time'=>$now]);
$mock = static fn(string $endpoint, array $query): array => $endpoint === 'markets' ? $markets : [$bar,$forming];
verify_market(array_keys(acts_market_catalog($mock)) === ['B-BTC_USDT','I-BTC_INR'], 'Market filtering failed.');
$fresh = acts_market_candles('I-BTC_INR','1m',10,$mock,$now);
verify_market($fresh['data_state'] === 'fresh' && count($fresh['closed_candles']) === 1 &&
    $fresh['execution_allowed'] === false, 'Bad closed candle gate.');
$old = static fn(string $endpoint, array $query): array => $endpoint === 'markets' ? $markets : [array_replace($bar,['time'=>$now-240000])];
verify_market(acts_market_candles('I-BTC_INR','1m',10,$old,$now)['data_state'] === 'stale', 'Stale check failed.');
$empty = static fn(string $endpoint, array $query): array => $endpoint === 'markets' ? $markets : [];
verify_market(acts_market_candles('I-BTC_INR','1m',10,$empty,$now)['data_state'] === 'missing', 'Missing check failed.');
foreach ([['B-BTC_USDT','2m',$mock], ['X-ETH_USDT','1m',$mock],
    ['I-BTC_INR','1m',static fn(string $endpoint, array $query): array => $endpoint === 'markets' ? $markets : [$bar,$bar]],
    ['I-BTC_INR','1m',static fn(string $endpoint, array $query): array => $endpoint === 'markets' ? $markets : [array_replace($bar,['close'=>'invalid'])]]] as [$pair,$interval,$fetch]) {
    $denied = false;
    try { acts_market_candles($pair,$interval,10,$fetch,$now); }
    catch (InvalidArgumentException|RuntimeException $e) { $denied = true; }
    verify_market($denied, "Invalid market input was accepted.");
}
echo "PASS: market whitelist, supported pairs, closed-bar filtering, freshness and fail-closed input.\n";
