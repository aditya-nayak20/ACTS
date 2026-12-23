<?php
declare(strict_types=1);
require_once __DIR__.'/market_chart.php';
require_once __DIR__.'/master_technical_analysis.php';

/* Descriptive research only. Display floats never enter an order, wallet or risk check.
 * Snapshot must come from the authenticated stored-candle reader. */
function acts_master_market_analysis(array $snapshot,int $period,int $trendBps): array
{
    $out=['state'=>'REVIEW_REQUIRED','reason'=>'INVALID_INPUT','execution_allowed'=>false,'live'=>false,'metrics'=>null];
    $step=acts_history_interval(is_string($snapshot['interval']??null)?$snapshot['interval']:'');
    $now=$snapshot['checked_ms']??null;
    $bars=$snapshot['candles']??null;
    if ($step===null || !is_int($now) || $now<1000000000000 ||
        $period<2 || $period>50 || $trendBps<1 || $trendBps>10000 ||
        !is_array($bars) || !array_is_list($bars) || count($bars)>100 ||
        ($snapshot['source']??null)!=='CoinDCX public (stored closed candles)') { return $out; }
    if (($snapshot['state']??null)!=='fresh') { $out['reason']='STALE_OR_MISSING'; return $out; }
    if (($snapshot['gaps']??null)!==0) { $out['reason']='CANDLE_GAP'; return $out; }
    if (count($bars)<$period+1) { $out['reason']='INSUFFICIENT_HISTORY'; return $out; }
    $bars=array_slice($bars,-($period+1));
    $previous=null; $verified=[];
    foreach ($bars as $bar) {
        if (!is_array($bar) || ($checked=acts_history_bar((string)($snapshot['pair']??''),$snapshot['interval'],$bar,$now))===null ||
            ($previous!==null && $checked['open_time_ms']-$previous!==$step)) { return $out; }
        $previous=$checked['open_time_ms'];
        foreach (['open','high','low','close','volume'] as $key) { $checked[$key]=(float)$checked[$key]; }
        $verified[]=$checked;
    }
    $age=$now-$previous-$step;
    if ($age<0 || $age>2*$step) { $out['reason']='STALE_OR_MISSING'; return $out; }
    $first=$verified[0]; $last=$verified[$period];
    $movement=10000*($last['close']-$first['close'])/$first['close'];
    $trSum=0.0;
    for ($i=1;$i<=$period;$i++) {
        $current=$verified[$i]; $prev=$verified[$i-1]['close'];
        $trSum+=max($current['high']-$current['low'],abs($current['high']-$prev),abs($current['low']-$prev));
    }
    // Prior range excludes the last bar; it is not a predicted support/resistance level.
    $prior=array_slice($verified,0,$period);
    $atr=$trSum/$period;
    $out['state']='ANALYSIS_ONLY'; $out['reason']='NOT_A_TRADE_SIGNAL';
    $out['metrics']=[
        'period'=>$period,'trend_threshold_bps'=>$trendBps,
        'trend'=>$movement>=$trendBps?'UPTREND':($movement<=-$trendBps?'DOWNTREND':'SIDEWAYS'),
        'close_movement_pct'=>$movement/100,'prior_range_low'=>min(array_column($prior,'low')),
        'prior_range_high'=>max(array_column($prior,'high')),
        'simple_atr'=>$atr,'atr_pct'=>100*$atr/$last['close'],
        'last_candle'=>$last['close']>$last['open']?'UP_BODY':($last['close']<$last['open']?'DOWN_BODY':'FLAT_BODY'),
        'latest_closed_ms'=>$last['open_time_ms'],
    ]+acts_master_technical_indicators($verified,$period);
    return $out;
}
