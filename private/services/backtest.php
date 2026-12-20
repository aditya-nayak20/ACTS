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

/* Shared rounding rules for the strategy and its buy-and-hold comparison. */
function acts_backtest_fill_terms(int $open, bool $buy, int $feeBps, int $slipBps): array
{
    $slip=intdiv($open*$slipBps+9999,10000);
    $price=$buy ? $open+$slip : max(1,$open-$slip);
    return [$price,intdiv($price*$feeBps+9999,10000)];
}

/* Exact floor ratio without multiplying large accumulated balances by 10,000. */
function acts_backtest_drawdown_bps(int $peak,int $equity): int
{
    if ($equity>=$peak) { return 0; }
    $difference=$peak-$equity;
    if ($difference<=intdiv(PHP_INT_MAX,10000)) { return intdiv($difference*10000,$peak); }
    $q=intdiv($peak,10000); $rem=$peak%10000;
    $lo=0; $hi=10000;
    while ($lo<$hi) {
        $mid=intdiv($lo+$hi+1,2);
        $threshold=$q*$mid+intdiv($rem*$mid+9999,10000);
        if ($difference>=$threshold) { $lo=$mid; } else { $hi=$mid-1; }
    }
    return $lo;
}

/* Signal at close uses only earlier closes and that close. Fill uses next bar open. */
function acts_backtest_replay(array $bars, int $lookback, int $capital, int $feeBps, int $slipBps, ?int $signalStartIndex = null): array
{
    acts_backtest_validate($bars,$lookback);
    if ($capital<1 || $capital>99999999999 ||
        $feeBps<0 || $feeBps>1000 || $slipBps<0 || $slipBps>1000) {
        throw new InvalidArgumentException('Invalid fictional capital, fee or slippage.');
    }
    $signalStartIndex ??= $lookback;
    if ($signalStartIndex<$lookback || $signalStartIndex>=count($bars)-1) {
        throw new InvalidArgumentException('Comparison window needs a signal candle and a later fill candle.');
    }
    $cash=$capital; $held=0; $peak=$capital; $maxDrawdownBps=0; $fees=0; $skips=0;
    $sum=0; $pending=null; $fills=[]; $equity=$capital;
    foreach ($bars as $i=>$bar) {
        if ($pending !== null) {
            $buy = $pending['side']==='buy';
            [$fill,$fee]=acts_backtest_fill_terms($bar['open'],$buy,$feeBps,$slipBps);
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
            if ($i >= $signalStartIndex && $comparison > 0 && $held===0) {
                $pending=['side'=>'buy','signal_time_ms'=>$bar['time']];
            } elseif ($i >= $signalStartIndex && $comparison < 0 && $held===1) {
                $pending=['side'=>'sell','signal_time_ms'=>$bar['time']];
            }
            $sum -= $bars[$i-$lookback]['close'];
        }
        $sum += $bar['close'];
        $equity = $cash + $held*$bar['close'];
        $peak = max($peak,$equity);
        $maxDrawdownBps = max($maxDrawdownBps,acts_backtest_drawdown_bps($peak,$equity));
    }
    return ['mode'=>'offline_backtest','execution_allowed'=>false,'rows'=>count($bars),'lookback'=>$lookback,
        'capital_minor'=>$capital,'ending_cash_minor'=>$cash,'ending_equity_minor'=>$equity,
        'net_pnl_minor'=>$equity-$capital,'max_close_to_close_drawdown_bps'=>$maxDrawdownBps,
        'fees_paid_minor'=>$fees,'open_units'=>$held,'fills_count'=>count($fills),'cash_rejections'=>$skips,
        'last_signal_not_filled'=>$pending,'fills'=>$fills];
}

/* Compare settings for the same demo rule, not dissimilar market periods or shared wallets. */
function acts_backtest_compare(array $bars, array $lookbacks, int $capital, int $feeBps, int $slipBps): array
{
    if (!array_is_list($lookbacks) || count($lookbacks)<2 || count($lookbacks)>8) {
        throw new InvalidArgumentException('Provide two to eight different lookbacks.');
    }
    $seen=[];
    foreach ($lookbacks as $lookback) {
        if (!is_int($lookback) || $lookback<2 || $lookback>200 || isset($seen[$lookback])) {
            throw new InvalidArgumentException('Each lookback must be a different integer from 2 to 200.');
        }
        $seen[$lookback]=true;
    }
    $start=max($lookbacks);
    $last=count($bars)-1;
    $results=[];
    foreach ($lookbacks as $lookback) {
        $report=acts_backtest_replay($bars,$lookback,$capital,$feeBps,$slipBps,$start);
        $results[]=[
            'lookback'=>$lookback,
            'ending_equity_minor'=>$report['ending_equity_minor'],
            'net_pnl_minor'=>$report['net_pnl_minor'],
            'fees_paid_minor'=>$report['fees_paid_minor'],
            'max_close_to_close_drawdown_bps'=>$report['max_close_to_close_drawdown_bps'],
            'fills_count'=>$report['fills_count'],
            'open_units'=>$report['open_units'],
            'cash_rejections'=>$report['cash_rejections'],
        ];
    }
    return [
        'mode'=>'offline_backtest_comparison','execution_allowed'=>false,'capital_minor'=>$capital,
        'fee_bps'=>$feeBps,'slippage_bps'=>$slipBps,'warmup_rows'=>$start,'evaluation_rows'=>$last-$start+1,
        'first_signal_candle_open_ms'=>$bars[$start]['time'],'last_candle_open_ms'=>$bars[$last]['time'],
        'results'=>$results,
    ];
}

function acts_backtest_calibration_choice(array $calibration): int
{
    $ranked=$calibration['results'];
    usort($ranked,static fn(array $a,array $b): int =>
        ($b['net_pnl_minor'] <=> $a['net_pnl_minor'])
        ?: ($a['max_close_to_close_drawdown_bps'] <=> $b['max_close_to_close_drawdown_bps'])
        ?: ($a['lookback'] <=> $b['lookback']));
    return $ranked[0]['lookback'];
}

/* Select on older candles only; the later replay starts flat with independent fictional capital. */
function acts_backtest_holdout(array $bars, array $lookbacks, int $capital, int $feeBps, int $slipBps,
    int $calibrationPercent): array
{
    if ($calibrationPercent<50 || $calibrationPercent>90 || !array_is_list($bars) || count($bars)>20000) {
        throw new InvalidArgumentException('Calibration must use 50 to 90 percent of a valid candle list.');
    }
    $split=intdiv(count($bars)*$calibrationPercent,100);
    $laterRows=count($bars)-$split;
    if ($laterRows<2) {
        throw new InvalidArgumentException('Validation needs at least two candles.');
    }
    $calibration=acts_backtest_compare(array_slice($bars,0,$split),$lookbacks,$capital,$feeBps,$slipBps);
    $selected=acts_backtest_calibration_choice($calibration);
    $validation=acts_backtest_replay(array_slice($bars,$split-$selected),$selected,$capital,$feeBps,$slipBps);
    return [
        'mode'=>'offline_backtest_holdout','execution_allowed'=>false,'calibration_percent'=>$calibrationPercent,
        'selection_rule'=>'calibration_net_pnl_then_lower_drawdown_then_shorter_lookback',
        'selected_lookback'=>$selected,'calibration'=>$calibration,
        'validation_warmup_rows'=>$selected,'validation_rows'=>$laterRows,
        'first_validation_candle_open_ms'=>$bars[$split]['time'],'last_validation_candle_open_ms'=>$bars[count($bars)-1]['time'],
        'validation'=>$validation,
    ];
}

/* Adjacent test windows never overlap. Each window restarts with the same demo balance. */
function acts_backtest_walk_forward(array $bars, array $lookbacks, int $capital, int $feeBps, int $slipBps,
    int $calibrationRows, int $validationRows): array
{
    acts_backtest_validate($bars,2);
    if ($calibrationRows<4 || $calibrationRows>20000 || $validationRows<2 || $validationRows>20000 ||
        count($bars)<$calibrationRows+2*$validationRows) {
        throw new InvalidArgumentException('Provide enough candles for calibration and at least two full test windows.');
    }
    $folds=intdiv(count($bars)-$calibrationRows,$validationRows);
    if ($folds>30) {
        throw new InvalidArgumentException('Use a longer window or a shorter CSV; at most 30 test windows are supported.');
    }
    $windows=[]; $positive=0; $flat=0; $negative=0; $noFills=0; $worstDrawdown=0;
    for ($i=0;$i<$folds;$i++) {
        $from=$i*$validationRows;
        $start=$from+$calibrationRows;
        $calibration=acts_backtest_compare(array_slice($bars,$from,$calibrationRows),$lookbacks,$capital,$feeBps,$slipBps);
        $selected=acts_backtest_calibration_choice($calibration);
        $validation=acts_backtest_replay(array_slice($bars,$start-$selected,$selected+$validationRows),
            $selected,$capital,$feeBps,$slipBps);
        $pnl=$validation['net_pnl_minor'];
        /* The benchmark uses the same first possible fill, one unit, and final closing mark. */
        [$holdPrice,$holdFee]=acts_backtest_fill_terms($bars[$start+1]['open'],true,$feeBps,$slipBps);
        $holdPnl=$capital >= $holdPrice+$holdFee
            ? $bars[$start+$validationRows-1]['close']-$holdPrice-$holdFee : null;
        if ($pnl>0) { $positive++; } elseif ($pnl<0) { $negative++; } else { $flat++; }
        if ($validation['fills_count']===0) { $noFills++; }
        $worstDrawdown=max($worstDrawdown,$validation['max_close_to_close_drawdown_bps']);
        $windows[]=[
            'calibration_first_open_ms'=>$bars[$from]['time'],
            'calibration_last_open_ms'=>$bars[$start-1]['time'],
            'validation_first_open_ms'=>$bars[$start]['time'],
            'validation_last_open_ms'=>$bars[$start+$validationRows-1]['time'],
            'selected_lookback'=>$selected,
            'net_pnl_minor'=>$pnl,
            'buy_hold_pnl_minor'=>$holdPnl,
            'strategy_minus_buy_hold_minor'=>$holdPnl===null ? null : $pnl-$holdPnl,
            'fees_paid_minor'=>$validation['fees_paid_minor'],
            'max_close_to_close_drawdown_bps'=>$validation['max_close_to_close_drawdown_bps'],
            'fills_count'=>$validation['fills_count'],
        ];
    }
    return [
        'mode'=>'offline_walk_forward','execution_allowed'=>false,'capital_per_window_minor'=>$capital,
        'fee_bps'=>$feeBps,'slippage_bps'=>$slipBps,
        'calibration_rows'=>$calibrationRows,'validation_rows_per_window'=>$validationRows,
        'unused_trailing_rows'=>(count($bars)-$calibrationRows)%$validationRows,
        'test_window_count'=>$folds,'positive_windows'=>$positive,'flat_windows'=>$flat,'negative_windows'=>$negative,
        'windows_without_fills'=>$noFills,'worst_window_drawdown_bps'=>$worstDrawdown,
        'windows'=>$windows,
    ];
}
