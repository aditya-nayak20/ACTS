<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/market_worker.php';

if ($argc!==1 || !in_array(getenv('ACTS_ENV'),['local','test'],true)) {
    fwrite(STDERR,"Configure ACTS_MARKET_PAIRS with up to four distinct active INR/USDT pair IDs.\n");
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
    $result=acts_market_worker_tick($db,$pairs);
    mysqli_close($db);
    echo gmdate('c').' '.json_encode($result,JSON_THROW_ON_ERROR).PHP_EOL;
    exit(in_array($result['state'],['healthy','already_running'],true) ? 0 : 1);
} catch (Throwable $e) {
    fwrite(STDERR,"Market sync worker could not start. Check the local database and migrations.\n");
    exit(1);
}
