<?php
declare(strict_types=1);

/* Called only with validated, contiguous closed bars from the master market preview.
 * Display-only indicators, never used for order decisions. */
function acts_technical_ema_series(array $values,int $period): array
{
    if (count($values)<$period || $period<2) { return []; }
    $seed=array_sum(array_slice($values,0,$period))/$period;
    $out=[$period-1=>$seed]; $factor=2/($period+1);
    for ($i=$period;$i<count($values);$i++) {
        $seed+=($values[$i]-$seed)*$factor; $out[$i]=$seed;
    }
    return $out;
}
function acts_master_technical_indicators(array $verified,int $period): array
{
    $window=array_slice($verified,-$period);
    $closes=array_column($window,'close');
    $mean=array_sum($closes)/$period;
    $variance=0.0; $weighted=0.0; $volume=0.0;
    foreach ($window as $bar) {
        $variance+=($bar['close']-$mean)**2;
        $weighted+=(($bar['high']+$bar['low']+$bar['close'])/3)*$bar['volume'];
        $volume+=$bar['volume'];
    }
    $sd=sqrt($variance/$period);
    $all=array_column($verified,'close');
    $fast=acts_technical_ema_series($all,12);$slow=acts_technical_ema_series($all,26);
    $macd=[];
    foreach ($slow as $i=>$value) { $macd[]=$fast[$i]-$value; }
    $signal=acts_technical_ema_series($macd,9);
    $lastMacd=$signal===[]?null:end($macd);$lastSignal=$signal===[]?null:end($signal);
    return [
        'bollinger_middle'=>$mean,'bollinger_upper'=>$mean+2*$sd,'bollinger_lower'=>$mean-2*$sd,
        'rolling_candle_vwap'=>$volume>0.0?$weighted/$volume:null,
        'macd_12_26'=>$lastMacd,'macd_signal_9'=>$lastSignal,
        'macd_histogram'=>$lastMacd===null?null:$lastMacd-$lastSignal,
    ];
}
