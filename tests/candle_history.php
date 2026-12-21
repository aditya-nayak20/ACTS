<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='test'||getenv('ACTS_DB_NAME')!=='acts_test') { exit(1); }
require __DIR__.'/../private/config/db.php';
require __DIR__.'/../private/services/candle_history.php';
function history_expect(bool $ok,string $message): void { if (!$ok) { throw new RuntimeException($message); } }
$db=acts_app_db();
$pair='I-HISTORY_INR'; $now=1800000000000;
$catalog=[['pair'=>$pair,'status'=>'active','target_currency_short_name'=>'HISTORY','base_currency_short_name'=>'INR']];
$base=['open'=>'10.123456789012345678','high'=>'12.00','low'=>'9.0','close'=>'11.25','volume'=>'0.000000000000000001'];
$fetch=static fn(array $bars):callable=>static fn(string $kind,array $q):array=>$kind==='markets'?$catalog:$bars;
$one=$base+['time'=>$now-60000]; $two=$base+['time'=>$now-120000]; $forming=$base+['time'=>$now];
$first=acts_history_ingest($db,$pair,'1m',10,$fetch([$one,$two,$forming]),$now);
history_expect($first===['state'=>'stored','inserted'=>2,'unchanged'=>0,'execution_allowed'=>false],'Closed bars not saved.');
$rows=CandleHistories($db,['pair'=>$pair,'interval'=>'1m','limit'=>10]);
history_expect(count($rows)===2 && $rows[0]['open_price']==='10.123456789012345678' &&
    $rows[0]['volume']==='0.000000000000000001' && $rows[0]['source']==='CoinDCX public' &&
    (int)$rows[0]['open_time_ms']===$now-60000,'Decimals, source or ordering incorrect.');
history_expect(acts_history_ingest($db,$pair,'1m',10,$fetch([$two,$one]),$now)['unchanged']===2,'Retry not idempotent.');
$bad=array_replace($one,['high'=>'8']);
history_expect(acts_history_ingest($db,$pair,'1m',10,$fetch([$bad]),$now)['state']==='invalid_candle','Malformed OHLC accepted.');
$changed=array_replace($two,['close'=>'10.99']);
$new=$base+['time'=>$now-180000];
history_expect(acts_history_ingest($db,$pair,'1m',10,$fetch([$new,$changed]),$now)['state']==='conflict' &&
    count(CandleHistories($db,['pair'=>$pair,'interval'=>'1m','limit'=>10]))===2,'Conflicting history changed data.');
foreach (['15m'=>900000,'1h'=>3600000,'1d'=>86400000] as $interval=>$step) {
    $bar=$base+['time'=>$now-$step];
    history_expect(acts_history_ingest($db,$pair,$interval,10,$fetch([$bar]),$now)['inserted']===1 &&
        count(CandleHistories($db,['pair'=>$pair,'interval'=>$interval,'limit'=>10]))===1,'Timeframe history missing.');
}
history_expect(acts_history_ingest($db,$pair,'1m',10,$fetch([$one,$one]),$now)['state']==='unavailable','Duplicate timestamp accepted.');
history_expect(acts_history_ingest($db,$pair,'1m',10)['state']==='disabled','Test attempted actual network.');
history_expect(acts_history_decimal('1e-8')===null&&acts_history_decimal('1.0000000000000000001')===null,'Unsupported precision accepted.');
mysqli_close($db);
echo "PASS: stored exact OHLCV, all four intervals, retries and conflict rejection; no real orders.\n";
