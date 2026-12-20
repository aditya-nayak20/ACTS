<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/market_feed_health.php';

$pairs=acts_market_worker_pairs(getenv('ACTS_MARKET_PAIRS'));
if ($argc!==1 || $pairs===null || !in_array(getenv('ACTS_ENV'),['local','test'],true)) {
    fwrite(STDERR,"Configure ACTS_MARKET_PAIRS as for the local or test market worker.\n");
    exit(64);
}
try {
    $db=acts_app_db();
    $report=acts_market_feed_report($db,$pairs);
    mysqli_close($db);
    echo json_encode($report,JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL;
    exit($report['state']==='FEED_READY' ? 0 : 2);
} catch (Throwable $e) {
    fwrite(STDERR,"Market feed check unavailable. Check the local database and migrations.\n");
    exit(1);
}
