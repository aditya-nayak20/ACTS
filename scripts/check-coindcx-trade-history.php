<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){exit(64);}
require __DIR__.'/../private/adapters/coindcx_trade_history_probe.php';
if($argc!==7||$argv[1]!=='--check-existing'||getenv('ACTS_ENV')!=='local'||
    !acts_coindcx_status_identity($argv[2],$argv[3],$argv[4])||
    preg_match('/\A[1-9][0-9]{12}\z/',$argv[5])!==1||preg_match('/\A[1-9][0-9]{12}\z/',$argv[6])!==1){
    fwrite(STDERR,"Usage: php scripts/check-coindcx-trade-history.php --check-existing NUMERIC_ID MARKET buy|sell FROM_MS TO_MS (local read-only).\n");exit(64);
}
try{
    $result=acts_coindcx_trade_history_probe($argv[2],$argv[3],$argv[4],(int)$argv[5],(int)$argv[6]);
    echo json_encode($result,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT).PHP_EOL;
    // Evidence always needs manual review: no success code interpreted as reconciled.
    exit(2);
}catch(Throwable $e){fwrite(STDERR,"Trade history unavailable. No order action taken.\n");exit(1);}
