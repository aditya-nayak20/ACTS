<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/auto_paper.php';

$id=filter_var($argv[1]??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
if ($argc!==2 || $id===false) {
    fwrite(STDERR,"Usage: php scripts/paper-auto.php PLAN_ID\n");
    exit(64);
}
if (getenv('ACTS_ENABLE_PAPER_AUTOMATION')!=='1') {
    echo "Paper automation disabled. No orders.\n";
    exit(0);
}
try {
    $db=acts_app_db();
    $result=acts_auto_paper_tick($db,$id);
    mysqli_close($db);
    echo gmdate('c').' '.json_encode($result,JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR,"Auto paper check failed. Inspect the local simulator and plan state.\n");
    exit(1);
}
