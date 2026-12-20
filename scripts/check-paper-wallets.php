<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/paper_wallet_health.php';

$id=$argc===2 ? filter_var($argv[1],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) : false;
if ($id===false || !in_array(getenv('ACTS_ENV'),['local','test'],true)) {
    fwrite(STDERR,"Usage (local or test ACTS only): php scripts/check-paper-wallets.php OWNER_ID\n");
    exit(64);
}
try {
    $db=acts_app_db();
    $report=acts_paper_wallet_health($db,$id);
    mysqli_close($db);
    echo json_encode($report,JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL;
    exit(match($report['state']) { 'MATCHED'=>0,'REVIEW_REQUIRED'=>2,default=>3 });
} catch (InvalidArgumentException $e) { fwrite(STDERR,$e->getMessage().PHP_EOL); exit(64); }
catch (Throwable $e) { fwrite(STDERR,"Wallet check unavailable. Check local database and migrations.\n"); exit(1); }
