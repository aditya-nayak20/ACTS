<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { exit(64); }
require __DIR__.'/../private/adapters/coindcx_account_probe.php';
$quote=null;
if ($argc===3&&$argv[1]==='--verify-quote'&&in_array($argv[2],['INR','USDT'],true)) { $quote=$argv[2]; }
if (!(($argc===2&&$argv[1]==='--probe')||$quote!==null)||getenv('ACTS_ENV')!=='local') {
    fwrite(STDERR,"Usage: php scripts/check-coindcx-account.php --probe | --verify-quote INR|USDT (local only; no order submission).\n");
    exit(64);
}
try {
    $result=acts_coindcx_account_probe(null,null,$quote);
    echo json_encode($result,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT).PHP_EOL;
    exit(in_array($result['state'],['ACCOUNT_CONNECTION_VERIFIED','QUOTE_BALANCE_ROW_VERIFIED'],true)?0:2);
} catch (Throwable $e) { fwrite(STDERR,"Account probe unavailable. No order was submitted.\n"); exit(1); }
