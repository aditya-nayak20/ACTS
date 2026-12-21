<?php
declare(strict_types=1);
require_once __DIR__.'/market_data.php';
require_once __DIR__.'/../models/candle_history.php';

function acts_history_interval(string $interval): ?int
{
    return ['1m'=>60000,'15m'=>900000,'1h'=>3600000,'1d'=>86400000][$interval]??null;
}
function acts_history_decimal(mixed $value,bool $zero=false): ?string
{
    if (is_int($value)) { $value=(string)$value; }
    if (!is_string($value)||!preg_match('/\A(0|[1-9][0-9]{0,29})(?:\.([0-9]{1,18}))?\z/',$value,$m)) { return null; }
    $fraction=str_pad($m[2]??'',18,'0');
    if (!$zero && $m[1]==='0' && $fraction===str_repeat('0',18)) { return null; }
    return $m[1].'.'.$fraction;
}
function acts_history_compare(string $a,string $b): int
{
    return strcmp(str_pad($a,49,'0',STR_PAD_LEFT),str_pad($b,49,'0',STR_PAD_LEFT));
}
function acts_history_bar(string $pair,string $interval,array $bar,int $fetched): ?array
{
    $step=acts_history_interval($interval); $stamp=$bar['open_time_ms']??null;
    if (!acts_market_pair_valid($pair)||$step===null||!is_int($stamp)||$stamp<1000000000000||
        $stamp>$fetched-$step) { return null; }
    $row=['pair'=>$pair,'interval'=>$interval,'open_time_ms'=>$stamp,'fetched_ms'=>$fetched];
    foreach (['open','high','low','close','volume'] as $key) {
        $row[$key]=acts_history_decimal($bar[$key]??null,$key==='volume');
        if ($row[$key]===null) { return null; }
    }
    foreach (['open','close','low'] as $key) {
        if (acts_history_compare($row['high'],$row[$key])<0||acts_history_compare($row['low'],$row[$key])>0) { return null; }
    }
    return $row;
}
// Caller owns the database transaction and shared market-worker advisory lock.
function acts_history_store($db,array $row): string
{
    $prior=CandleHistory($db,$row['pair'],$row['interval'],$row['open_time_ms'],true);
    if ($prior===null) { return CandleHistoryNew($db,$row)?'inserted':'conflict'; }
    foreach (['open'=>'open_price','high'=>'high_price','low'=>'low_price','close'=>'close_price','volume'=>'volume'] as $key=>$col) {
        if (acts_history_decimal($prior[$col],$key==='volume')!==$row[$key]) { return 'conflict'; }
    }
    return 'unchanged';
}
function acts_history_ingest($db,string $pair,string $interval,int $limit,?callable $fixture=null,?int $time=null): array
{
    $result=static fn(string $state,int $inserted=0,int $unchanged=0):array=>[
        'state'=>$state,'inserted'=>$inserted,'unchanged'=>$unchanged,'execution_allowed'=>false];
    if (PHP_SAPI!=='cli'||!in_array(getenv('ACTS_ENV'),['local','test'],true)||
        (($fixture!==null||$time!==null)&&getenv('ACTS_ENV')!=='test')||
        (getenv('ACTS_ENV')==='test'&&$fixture===null)) { return $result('disabled'); }
    if (!acts_market_pair_valid($pair)||acts_history_interval($interval)===null||$limit<1||$limit>100) { return $result('invalid'); }
    $name=(string)mysqli_fetch_row(mysqli_query($db,'SELECT DATABASE()'))[0];
    $lock='acts_market_sync_'.substr(hash('sha256',$name),0,40);
    if ((int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT GET_LOCK(?,0)',[$lock]))[0]!==1) { return $result('busy'); }
    try {
        $market=acts_market_candles($pair,$interval,$limit,$fixture,$time);
        $rows=[];
        foreach ($market['closed_candles'] as $bar) {
            $row=acts_history_bar($pair,$interval,$bar,$market['fetched_at_ms']);
            if ($row===null) { return $result('invalid_candle'); }
            $rows[]=$row;
        }
        if (!$rows) { return $result('missing'); }
        mysqli_begin_transaction($db);
        $inserted=0; $unchanged=0;
        foreach ($rows as $row) {
            $state=acts_history_store($db,$row);
            if ($state==='conflict') { mysqli_rollback($db); return $result('conflict'); }
            if ($state==='inserted') { $inserted++; } else { $unchanged++; }
        }
        mysqli_commit($db);
        return $result('stored',$inserted,$unchanged);
    } catch (Throwable $e) {
        try { mysqli_rollback($db); } catch (Throwable $ignored) {}
        return $result('unavailable');
    } finally {
        try { mysqli_execute_query($db,'SELECT RELEASE_LOCK(?)',[$lock]); } catch (Throwable $ignored) {}
    }
}
