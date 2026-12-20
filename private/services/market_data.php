<?php
declare(strict_types=1);
require_once __DIR__ . '/../adapters/coindcx_public.php';

function acts_market_pair_valid(string $pair): bool
{
    return preg_match('/\A[A-Z0-9]{1,12}-[A-Z0-9]{1,24}_(?:INR|USDT)\z/', $pair) === 1;
}

function acts_market_catalog(?callable $fetch = null): array
{
    $fetch ??= 'acts_coindcx_public_get';
    $rows = $fetch('markets', []);
    $out = [];
    foreach ($rows as $row) {
        if (!is_array($row) || ($row['status'] ?? null) !== 'active') {
            continue;
        }
        $quote = $row['base_currency_short_name'] ?? null;
        $asset = $row['target_currency_short_name'] ?? null;
        $pair = $row['pair'] ?? null;
        if (!in_array($quote, ['INR','USDT'], true) || !is_string($asset) ||
            !is_string($pair) || !acts_market_pair_valid($pair) ||
            !str_ends_with($pair, '-' . $asset . '_' . $quote)) {
            continue;
        }
        if (isset($out[$pair])) {
            throw new RuntimeException('Duplicate market identifier.');
        }
        $out[$pair] = ['pair'=>$pair,'asset'=>$asset,'quote'=>$quote];
    }
    if (!$out) {
        throw new RuntimeException('No supported INR/USDT markets returned.');
    }
    ksort($out, SORT_STRING);
    return $out;
}

function acts_candle_number(mixed $v, bool $allowZero): bool
{
    if ((!is_int($v) && !is_float($v) && !is_string($v)) || !is_numeric($v)) {
        return false;
    }
    $n = (float) $v; /* Display validation only; never used for money or execution. */
    return is_finite($n) && ($allowZero ? $n >= 0.0 : $n > 0.0);
}

function acts_market_candles(string $pair, string $interval, int $limit, ?callable $fetch = null, ?int $nowMs = null): array
{
    $intervals = ['1m'=>60000,'15m'=>900000,'1h'=>3600000,'1d'=>86400000];
    if (!acts_market_pair_valid($pair) || !isset($intervals[$interval]) || $limit < 1 || $limit > 100) {
        throw new InvalidArgumentException('Invalid market, interval or limit.');
    }
    $fetch ??= 'acts_coindcx_public_get';
    if (!isset(acts_market_catalog($fetch)[$pair])) {
        throw new RuntimeException('Pair not listed as active.');
    }
    $step = $intervals[$interval];
    $nowMs ??= (int) floor(microtime(true) * 1000);
    $rows = $fetch('candles', ['pair'=>$pair,'interval'=>$interval,'limit'=>$limit + 1]);
    $closed = [];
    $seen = [];
    foreach ($rows as $row) {
        $time = is_array($row) ? ($row['time'] ?? null) : null;
        if (is_string($time) && preg_match('/\A[0-9]{13}\z/', $time)) { $time=(int)$time; }
        if (!is_int($time) || $time < 1000000000000 || $time > $nowMs || isset($seen[$time])) {
            throw new RuntimeException('Invalid or duplicate candle timestamp.');
        }
        $seen[$time] = true;
        $entry = ['open_time_ms'=>$time];
        foreach (['open','high','low','close','volume'] as $key) {
            if (!acts_candle_number($row[$key] ?? null, $key === 'volume')) {
                throw new RuntimeException('Malformed candle values.');
            }
            $entry[$key] = $row[$key];
        }
        if ($time + $step <= $nowMs) {
            $closed[$time] = $entry;
        }
    }
    krsort($closed, SORT_NUMERIC);
    $latest = array_key_first($closed);
    /* Development telemetry threshold only. Never an execution permission. */
    $state = $latest === null ? 'missing' : ($nowMs - ($latest + $step) > 2 * $step ? 'stale' : 'fresh');
    return ['source'=>'CoinDCX public','pair'=>$pair,'interval'=>$interval,
        'fetched_at_ms'=>$nowMs,'data_state'=>$state,'execution_allowed'=>false,
        'closed_candles'=>array_slice(array_values($closed), 0, $limit)];
}
