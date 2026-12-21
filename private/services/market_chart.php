<?php
declare(strict_types=1);
require_once __DIR__.'/candle_history.php';
require_once __DIR__.'/rbac.php';

function acts_chart_snapshot($db,array $session,string $pair,string $interval,?int $now=null): ?array
{
    if (!acts_can($db,$session,'account.view.self')) { return null; }
    $step=acts_history_interval($interval);
    if (!acts_market_pair_valid($pair)||$step===null) { throw new InvalidArgumentException('Invalid pair or interval.'); }
    $now??=(int)floor(microtime(true)*1000);
    $rows=array_reverse(CandleHistories($db,['pair'=>$pair,'interval'=>$interval,'limit'=>100]));
    $candles=[]; $gaps=0; $previous=null;
    foreach ($rows as $row) {
        $stamp=(int)$row['open_time_ms'];
        if ($stamp<1000000000000||$stamp+$step>$now||$row['source']!=='CoinDCX public') {
            throw new RuntimeException('Unverified history.');
        }
        $bar=['open_time_ms'=>$stamp,'open'=>$row['open_price'],'high'=>$row['high_price'],'low'=>$row['low_price'],
            'close'=>$row['close_price'],'volume'=>$row['volume']];
        if (acts_history_bar($pair,$interval,$bar,$now)===null) { throw new RuntimeException('Invalid stored candle.'); }
        if ($previous!==null&&$stamp-$previous!==$step) { $gaps++; }
        $candles[]=$bar; $previous=$stamp;
    }
    $latest=$candles?end($candles):null;
    $age=$latest===null?null:$now-$latest['open_time_ms']-$step;
    return ['pair'=>$pair,'interval'=>$interval,'checked_ms'=>$now,'source'=>'CoinDCX public (stored closed candles)',
        'state'=>$age===null?'missing':($age>2*$step?'stale':'fresh'),'age_ms'=>$age,'gaps'=>$gaps,
        'candles'=>$candles,'execution_allowed'=>false,'live'=>false];
}
