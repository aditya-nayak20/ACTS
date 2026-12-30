<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/paper_cycle.php';

$ids=[]; $valid=$argc===1 || ($argc===2 && $argv[1]==='--sync-only');
if ($argc>=3 && $argc<=6 && $argv[1]==='--run-paper') {
    foreach (array_slice($argv,2) as $v) {
        $id=preg_match('/\A[1-9][0-9]{0,18}\z/',$v) ? filter_var($v,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) : false;
        if ($id===false) { $ids=[]; break; }
        $ids[]=$id;
    }
    $valid=acts_auto_paper_batch_ids($ids);
}
if (!$valid || !in_array(getenv('ACTS_ENV'),['local','test'],true)) {
    fwrite(STDERR,"Usage: php scripts/paper-cycle.php [--sync-only | --run-paper PLAN_ID ...] (max 4 IDs)\n");
    exit(64);
}
try {
    $db=acts_app_db();
    $pairs=acts_market_worker_config($db,getenv('ACTS_MARKET_PAIRS'));
    if ($pairs===null || $pairs===[]) {
        mysqli_close($db);
        fwrite(STDERR,$pairs===null ? "Invalid or more than four monitored pairs; review configuration.\n" : "No saved active markets; configure a paper plan or explicit monitored pairs.\n");
        exit(64);
    }
    $report=acts_paper_cycle($db,$pairs,$ids);
    mysqli_close($db);
    echo json_encode($report,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;
    exit(match($report['state']) {
        'SYNC_ONLY'=>$report['feed']['state']==='FEED_READY'?0:2,
        'PAPER_CHECK_COMPLETE'=>0,'CHECK_FAILED'=>1,default=>2
    });
} catch (Throwable $e) { fwrite(STDERR,"Paper cycle unavailable. Review local settings and decision history.\n"); exit(1); }
