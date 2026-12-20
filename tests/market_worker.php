<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || getenv('ACTS_ENV')!=='test' || getenv('ACTS_DB_NAME')!=='acts_test') { exit(1); }
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/market_worker.php';

function verify_worker(bool $ok,string $message): void
{
    if (!$ok) { fwrite(STDERR,$message.PHP_EOL); exit(1); }
}

$db=acts_app_db();
$other=acts_app_db();
$pair='I-BTC_INR'; $usdt='B-BTC_USDT'; $pairs=[$pair,$usdt];
$now=1800000000000;
$clock=static function () use (&$now): int { return $now; };
$fixtureCatalog=[
    ['pair'=>$pair,'status'=>'active','target_currency_short_name'=>'BTC','base_currency_short_name'=>'INR'],
    ['pair'=>$usdt,'status'=>'active','target_currency_short_name'=>'BTC','base_currency_short_name'=>'USDT'],
];
$calls=['markets'=>0,'candles'=>0]; $mode='fresh'; $stamp=$now-60000;
$fetch=static function (string $kind,array $q) use ($fixtureCatalog,&$calls,&$mode,&$stamp,$pair): array {
    $calls[$kind]++;
    if ($mode==='offline') { throw new RuntimeException('Synthetic upstream timeout.'); }
    if ($kind==='markets') { return $fixtureCatalog; }
    $time=$mode==='stale' && $q['pair']===$pair ? $stamp-240000 : $stamp;
    $price=$mode==='conflict' && $q['pair']===$pair ? '40001.0' : '40000.000';
    return [['time'=>$time,'open'=>$price,'high'=>$price,'low'=>$price,'close'=>$price,'volume'=>'1']];
};

$business=static function () use ($db): array {
    $rows=[];
    foreach (['app_priced_fill','app_priced_order','app_priced_wallet','app_paper_order','app_paper_wallet',
              'app_paper_ledger','app_risk_control'] as $table) {
        $rows[$table]=mysqli_fetch_all(mysqli_query($db,"SELECT * FROM $table ORDER BY id"),MYSQLI_ASSOC);
    }
    return $rows;
};
$before=$business();
verify_worker(acts_market_worker_pairs(false)===[$pair] &&
    acts_market_worker_pairs("$pair, $usdt")===$pairs && acts_market_worker_pairs("$pair,$pair")===null &&
    acts_market_worker_pairs('')===null && acts_market_worker_health($db,$now)['state']==='not_started','Config or initial heartbeat wrong.');
$first=acts_market_worker_tick($db,$pairs,$fetch,$clock);
verify_worker($first===['state'=>'healthy','synced'=>2,'failed'=>0] && $calls===['markets'=>1,'candles'=>2] &&
    acts_market_worker_health($db,$now)['state']==='healthy','Initial market sync or catalog deduplication failed.');
$last=MarketSnapshot($db,$pair);
verify_worker($last['last_close']==='40000' && (int)$last['candle_open_ms']===$stamp,'Snapshot was not exact.');

$lock=acts_market_worker_lock($other);
$r=mysqli_execute_query($other,'SELECT GET_LOCK(?,0)',[$lock]);
verify_worker((int)mysqli_fetch_row($r)[0]===1,'Could not simulate concurrent worker.');
verify_worker(acts_market_worker_tick($db,$pairs,$fetch,$clock)['state']==='already_running' &&
    $calls===['markets'=>1,'candles'=>2],'A duplicate worker made requests.');
mysqli_execute_query($other,'SELECT RELEASE_LOCK(?)',[$lock]); mysqli_close($other);

$now+=1000;
verify_worker(acts_market_worker_tick($db,$pairs,$fetch,$clock)['state']==='healthy' &&
    count(MarketSnapshots($db,[]))===2 && count(WorkerStatuses($db,[]))===1,'Restart duplicated snapshots or heartbeat.');
$mode='stale'; $now+=500;
verify_worker(acts_market_worker_tick($db,$pairs,$fetch,$clock)===['state'=>'degraded','synced'=>1,'failed'=>1] &&
    MarketSnapshot($db,$pair)['error_code']==='STALE_CANDLE' &&
    (int)MarketSnapshot($db,$pair)['candle_open_ms']===$stamp &&
    acts_market_worker_health($db,$now)['state']==='degraded','Stale market replaced the last good value or went unreported.');
$mode='conflict'; $now+=500;
verify_worker(acts_market_worker_tick($db,$pairs,$fetch,$clock)['state']==='degraded' &&
    MarketSnapshot($db,$pair)['error_code']==='CANDLE_CONFLICT' &&
    MarketSnapshot($db,$pair)['last_close']==='40000','Conflicting close silently overwrote the snapshot.');
$mode='offline'; $now+=500;
$calledBefore=$calls;
verify_worker(acts_market_worker_tick($db,$pairs,$fetch,$clock)['state']==='failed' &&
    $calls['markets']===$calledBefore['markets']+1 && $calls['candles']===$calledBefore['candles'] &&
    acts_market_worker_health($db,$now)['state']==='failed','Outage did not surface or repeated the failed catalog call.');
$mode='fresh'; $now+=60000; $stamp+=60000;
verify_worker(acts_market_worker_tick($db,$pairs,$fetch,$clock)['state']==='healthy' &&
    acts_market_worker_health($db,$now+130000)['state']==='quotes_outdated' &&
    acts_market_worker_health($db,$now+181000)['state']==='heartbeat_missing' && $business()===$before,
    'Recovery or age checks failed, or the worker changed paper orders/wallets.');
mysqli_close($db);
echo "PASS: read-only worker, restart/concurrency guard, exact snapshots, stale data, outage recovery and heartbeat.\n";
