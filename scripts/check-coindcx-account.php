<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { exit(64); }
require __DIR__.'/../private/adapters/coindcx_account_probe.php';
if ($argc!==2 || $argv[1]!=='--probe' || getenv('ACTS_ENV')!=='local') {
    fwrite(STDERR,"Usage: php scripts/check-coindcx-account.php --probe (local only; no order submission).\n");
    exit(64);
}
try {
    $result=acts_coindcx_account_probe();
    echo json_encode($result,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT).PHP_EOL;
    exit($result['state']==='ACCOUNT_CONNECTION_VERIFIED'?0:2);
} catch (Throwable $e) { fwrite(STDERR,"Account probe unavailable. No order was submitted.\n"); exit(1); }
