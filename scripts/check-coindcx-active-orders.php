<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){exit(64);}
require __DIR__.'/../private/adapters/coindcx_active_orders_probe.php';
if($argc!==3||$argv[1]!=='--check-market'||getenv('ACTS_ENV')!=='local'||!acts_coindcx_active_market($argv[2])){
    fwrite(STDERR,"Usage: php scripts/check-coindcx-active-orders.php --check-market MARKET (local read-only).\n");exit(64);
}
try{
    $result=acts_coindcx_active_orders_probe($argv[2]);
    echo json_encode($result,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT).PHP_EOL;
    // Even a zero count requires review; never use exit 0 as clearance.
    exit(2);
}catch(Throwable $e){fwrite(STDERR,"Active-order count unavailable. No order action taken.\n");exit(1);}
