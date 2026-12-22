<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){exit(64);}
require __DIR__.'/../private/adapters/coindcx_order_status_probe.php';
if($argc!==5||$argv[1]!=='--check-existing'||getenv('ACTS_ENV')!=='local'||
    !acts_coindcx_status_identity($argv[2],$argv[3],$argv[4])){
    fwrite(STDERR,"Usage: php scripts/check-coindcx-order-status.php --check-existing NUMERIC_ID MARKET buy|sell (local read-only).\n");exit(64);
}
try{
    $result=acts_coindcx_order_status_probe($argv[2],$argv[3],$argv[4]);
    echo json_encode($result,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT).PHP_EOL;
    exit($result['state']==='STATUS_REPORTED_REVIEW_REQUIRED'?0:2);
}catch(Throwable $e){fwrite(STDERR,"Order status unavailable. No order action taken.\n");exit(1);}
