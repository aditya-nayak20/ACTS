<?php
declare(strict_types=1);
require_once __DIR__ . '/risk.php';

/* Read-only historical replay. This module has no DB or exchange write path. */
function acts_backtest_read_csv(string $path): array
{
    $file = realpath($path);
    if ($file === false || !is_file($file) || !is_readable($file) ||
        ($size=filesize($file)) === false || $size < 1 || $size > 3*1024*1024) {
        throw new InvalidArgumentException('A readable local CSV of at most 3 MiB is required.');
    }
    $in = fopen($file,'rb');
    if ($in === false) { throw new RuntimeException('Cannot read candle CSV.'); }
    try {
        if (fgetcsv($in,1024,',','"','') !== ['open_time_ms','open','high','low','close']) {
            throw new InvalidArgumentException('CSV header must be open_time_ms,open,high,low,close.');
        }
        $bars = [];
        while (($row = fgetcsv($in,1024,',','"','')) !== false) {
            if (count($row)!==5 || count($bars)>=20000 || !is_string($row[0]) ||
                !preg_match('/\A[1-9][0-9]{12}\z/',$row[0])) {
                throw new InvalidArgumentException('Invalid candle row or row limit exceeded.');
            }
            $p = array_map('acts_risk_minor', array_slice($row,1));
            if (in_array(null,$p,true) || min($p) < 1) { throw new InvalidArgumentException('Invalid price.'); }
            $bars[] = ['time'=>(int)$row[0],'open'=>$p[0],'high'=>$p[1],'low'=>$p[2],'close'=>$p[3]];
        }
        return $bars;
    } finally {
        fclose($in);
    }
}

function acts_backtest_validate(array $bars, int $lookback): void
{
    if (PHP_INT_SIZE < 8 || !array_is_list($bars) || $lookback<2 || $lookback>200 ||
        count($bars)<$lookback+2 || count($bars)>20000) {
        throw new InvalidArgumentException('Insufficient candles or unsupported lookback.');
    }
    $previous = null;
    $interval = null;
    foreach ($bars as $bar) {
        if (!is_array($bar)) { throw new InvalidArgumentException('Invalid candle.'); }
        foreach (['open','high','low','close'] as $key) {
            if (!is_int($bar[$key] ?? null) || $bar[$key]<1 || $bar[$key]>99999999999) {
                throw new InvalidArgumentException('Expected positive integer minor-unit prices.');
            }
        }
        if (!is_int($bar['time'] ?? null) || $bar['time']<1000000000000 || $bar['time']>9999999999999 ||
            $bar['low']>min($bar['open'],$bar['close']) || $bar['high']<max($bar['open'],$bar['close'])) {
            throw new InvalidArgumentException('Invalid candle bounds or time.');
        }
        if ($previous !== null) {
            $span = $bar['time'] - $previous;
            $interval ??= $span;
            if ($span<1000 || $span!==$interval) {
                throw new InvalidArgumentException('Duplicate, out-of-order or missing candle.');
            }
        }
        $previous = $bar['time'];
    }
}

/* Signal at close uses only earlier closes and that close. Fill uses next bar open. */
function acts_backtest_replay(array $bars, int $lookback, int $capital, int $feeBps, int $slipBps): array
{
    acts_backtest_validate($bars,$lookback);
    if ($capital<1 || $capital>99999999999 ||
        $feeBps<0 || $feeBps>1000 || $slipBps<0 || $slipBps>1000) {
        throw new InvalidArgumentException('Invalid fictional capital, fee or slippage.');
    }
    $cash=$capital; $held=0; $peak=$capital; $maxDrawdownBps=0; $fees=0; $skips=0;
    $sum=0; $pending=null; $fills=[]; $equity=$capital;
    foreach ($bars as $i=>$bar) {
        if ($pending !== null) {
            $buy = $pending['side']==='buy';
            $slip = intdiv($bar['open']*$slipBps+9999,10000);
            $fill = $buy ? $bar['open']+$slip : max(1,$bar['open']-$slip);
            $fee = intdiv($fill*$feeBps+9999,10000);
            if (!$buy || $cash >= $fill+$fee) {
                $cash += $buy ? -$fill-$fee : $fill-$fee;
                $held = $buy ? 1 : 0;
                $fees += $fee;
                $fills[] = $pending + ['fill_time_ms'=>$bar['time'],'price_minor'=>$fill,'fee_minor'=>$fee,
                    'slippage_minor'=>abs($fill-$bar['open'])];
            } else {
                $skips++;
            }
            $pending = null;
        }
        if ($i >= $lookback) {
            $comparison = $bar['close'] * $lookback <=> $sum;
            if ($comparison > 0 && $held===0) {
                $pending=['side'=>'buy','signal_time_ms'=>$bar['time']];
            } elseif ($comparison < 0 && $held===1) {
                $pending=['side'=>'sell','signal_time_ms'=>$bar['time']];
            }
            $sum -= $bars[$i-$lookback]['close'];
        }
        $sum += $bar['close'];
        $equity = $cash + $held*$bar['close'];
        $peak = max($peak,$equity);
        $maxDrawdownBps = max($maxDrawdownBps,intdiv(($peak-$equity)*10000,$peak));
    }
    return ['mode'=>'offline_backtest','execution_allowed'=>false,'rows'=>count($bars),'lookback'=>$lookback,
        'capital_minor'=>$capital,'ending_cash_minor'=>$cash,'ending_equity_minor'=>$equity,
        'net_pnl_minor'=>$equity-$capital,'max_close_to_close_drawdown_bps'=>$maxDrawdownBps,
        'fees_paid_minor'=>$fees,'open_units'=>$held,'fills_count'=>count($fills),'cash_rejections'=>$skips,
        'last_signal_not_filled'=>$pending,'fills'=>$fills];
}
