<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='local') { exit(64); }
require __DIR__.'/../private/config/db.php';
require __DIR__.'/../private/services/candle_history.php';
$action=$argv[1]??''; $pair=$argv[2]??''; $interval=$argv[3]??''; $limit=$argv[4]??'100';
if ($argc!==5||!in_array($action,['sync','list'],true)||!acts_market_pair_valid($pair)||
    acts_history_interval($interval)===null||!preg_match('/\A[1-9][0-9]{0,3}\z/',$limit)||
    (int)$limit>($action==='sync'?100:1000)) {
    fwrite(STDERR,"Usage: php scripts/candle-history.php sync|list COINDCX_PAIR 1m|15m|1h|1d LIMIT\n"); exit(64);
}
try {
    $db=acts_app_db();
    $result=$action==='sync'?acts_history_ingest($db,$pair,$interval,(int)$limit):
        ['state'=>'saved_history','candles'=>array_reverse(CandleHistories($db,['pair'=>$pair,'interval'=>$interval,'limit'=>(int)$limit])),'execution_allowed'=>false];
    mysqli_close($db);
    echo json_encode($result,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT).PHP_EOL;
    exit(in_array($result['state'],['stored','saved_history'],true)?0:2);
} catch (Throwable $e) { fwrite(STDERR,"Candle history unavailable.\n"); exit(1); }
