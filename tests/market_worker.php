<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || getenv('ACTS_ENV')!=='test' || getenv('ACTS_DB_NAME')!=='acts_test') { exit(1); }
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/market_feed_health.php';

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
$empty=acts_market_feed_report($db,$pairs,$now);
verify_worker($empty['worker_issues']===['NOT_STARTED'] && array_column($empty['pairs'],'data')===['MISSING','MISSING'],
    'Feed check did not list unsynced configured pairs.');
$first=acts_market_worker_tick($db,$pairs,$fetch,$clock);
verify_worker($first===['state'=>'healthy','synced'=>2,'failed'=>0] && $calls===['markets'=>1,'candles'=>2] &&
    acts_market_worker_health($db,$now)['state']==='healthy','Initial market sync or catalog deduplication failed.');
$ready=acts_market_feed_report($db,array_reverse($pairs),$now);
verify_worker($ready['state']==='FEED_READY' && array_column($ready['pairs'],'data')===['FRESH','FRESH'],
    'Feed check rejected fresh pairs in a different configured order.');
$wrong=acts_market_feed_report($db,[$pair,'I-LTC_INR'],$now);
verify_worker($wrong['state']==='CHECK_REQUIRED' && $wrong['worker_issues']===['PAIR_CONFIGURATION_MISMATCH'] &&
    $wrong['pairs'][1]['data']==='MISSING','Feed check did not detect configuration drift.');
$aged=acts_market_feed_report($db,$pairs,$now+181000);
verify_worker($aged['worker_issues']===['HEARTBEAT_OUTDATED'] &&
    array_column($aged['pairs'],'data')===['OUTDATED','OUTDATED'],'Feed check missed stale saved data.');
$last=MarketSnapshot($db,$pair);
verify_worker($last['last_close']==='40000' && (int)$last['candle_open_ms']===$stamp,'Snapshot was not exact.');
$bar=CandleHistory($db,$pair,'1m',$stamp);
verify_worker($bar!==null && $bar['close_price']==='40000.000000000000000000' && $bar['source']==='CoinDCX public','Worker did not archive exact OHLCV.');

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
$warn=MarketSnapshot($db,$pair); $quiet=MarketSnapshot($db,$usdt);
verify_worker((int)$warn['failure_streak']===3 && (int)$warn['warning_since_ms']===$now &&
    (int)$quiet['failure_streak']===1 && $quiet['warning_since_ms']===null,'Failure threshold was not per-pair.');
$warningTime=$now;
$now+=500;
verify_worker(acts_market_worker_tick($db,$pairs,$fetch,$clock)['state']==='failed' &&
    (int)MarketSnapshot($db,$pair)['failure_streak']===4 &&
    (int)MarketSnapshot($db,$pair)['warning_since_ms']===$warningTime,'Repeated errors rewrote the warning timestamp.');

$interrupted=acts_app_db();
$busy=mysqli_execute_query($interrupted,'SELECT GET_LOCK(?,0)',[acts_market_worker_lock($interrupted)]);
verify_worker((int)mysqli_fetch_row($busy)[0]===1,'Could not begin interrupted worker fixture.');
$now+=500;
WorkerStatusNew($interrupted,['key'=>'market_sync','now'=>$now,'pairs'=>$pairs]);
$working=acts_market_worker_health($db,$now);
verify_worker($working['state']==='running' && (int)$working['worker']['recovery_count']===0 &&
    (int)(array_column($working['pairs'],null,'pair')[$pair]['warning_since_ms']??0)===$warningTime,
    'Running worker lost an active warning or had a false recovery.');
mysqli_close($interrupted); // The lock is released on connection loss; no worker finish is recorded.
$mode='fresh'; $now+=60000; $stamp+=60000;
verify_worker(acts_market_worker_tick($db,$pairs,$fetch,$clock)['state']==='healthy' &&
    acts_market_worker_health($db,$now+130000)['state']==='quotes_outdated' &&
    acts_market_worker_health($db,$now+181000)['state']==='heartbeat_missing' && $business()===$before,
    'Recovery or age checks failed, or the worker changed paper orders/wallets.');
$pause=acts_market_feed_report($db,$pairs,$now);
verify_worker($pause['state']==='CHECK_REQUIRED' && $pause['pairs'][0]['data']==='FRESH' &&
    $pause['pairs'][0]['automatic_feed_block']==='AUTO_FEED_PAUSED' &&
    $pause['pairs'][1]['automatic_feed_block']===null && $business()===$before,
    'Fresh data masked a latched pause, or feed check changed business records.');
$recovered=WorkerStatus($db,'market_sync');
verify_worker((int)$recovered['recovery_count']===1 && (int)$recovered['last_recovery_ms']===$now &&
    (int)MarketSnapshot($db,$pair)['failure_streak']===0 && MarketSnapshot($db,$pair)['warning_since_ms']===null,
    'Interrupted run was not tracked or fresh data did not clear the warning.');
$now+=500;
verify_worker(acts_market_worker_tick($db,[$pair],$fetch,$clock)['state']==='healthy' &&
    count(acts_market_worker_health($db,$now)['pairs'])===1 &&
    (int)WorkerStatus($db,'market_sync')['recovery_count']===1 && $business()===$before,
    'Normal repeat changed the recovery count, listed retired pairs or mutated the simulator.');
mysqli_close($db);
echo "PASS: read-only worker, restart/concurrency guard, exact snapshots, stale data, outage recovery and heartbeat.\n";
echo "PASS: interrupted worker recovery, durable per-pair failure streak at three, and warning clears on success.\n";
echo "PASS: market feed health checks expected pairs, staleness and latched pauses without changing orders.\n";
