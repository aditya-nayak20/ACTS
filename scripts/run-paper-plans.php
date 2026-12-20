<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/auto_paper_batch.php';

$ids=[];
if ($argc>=3 && $argc<=6 && $argv[1]==='--run-paper') {
    foreach (array_slice($argv,2) as $value) {
        if (!preg_match('/\A[1-9][0-9]{0,18}\z/',$value)) { $ids=[]; break; }
        $id=filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if ($id===false) { $ids=[]; break; }
        $ids[]=$id;
    }
}
if (!acts_auto_paper_batch_ids($ids) || !in_array(getenv('ACTS_ENV'),['local','test'],true)) {
    fwrite(STDERR,"Usage: php scripts/run-paper-plans.php --run-paper PLAN_ID [PLAN_ID ...] (max 4). Preview: php scripts/check-paper-plans.php\n");
    exit(64);
}
if (getenv('ACTS_ENABLE_PAPER_AUTOMATION')!=='1') {
    fwrite(STDERR,"Paper automation is off. No demo orders checked.\n");
    exit(2);
}
try {
    $db=acts_app_db();
    $report=acts_auto_paper_batch($db,$ids);
    mysqli_close($db);
    echo json_encode($report,JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
    exit(match($report['state']) { 'COMPLETE'=>0,'CHECK_FAILED'=>1,default=>2 });
} catch (Throwable $e) {
    fwrite(STDERR,"Paper batch unavailable. Check the local database and decision history.\n");
    exit(1);
}
