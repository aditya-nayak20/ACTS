<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/auto_paper_dry_run.php';

if ($argc!==1 || !in_array(getenv('ACTS_ENV'),['local','test'],true)) {
    fwrite(STDERR,"Usage (dry run, local/test only): php scripts/check-paper-plans.php\n");
    exit(64);
}
try {
    $db=acts_app_db();
    $report=acts_auto_paper_dry_run($db);
    mysqli_close($db);
    echo json_encode($report,JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
    exit(match($report['state']) { 'ELIGIBLE_FOR_EVALUATION'=>0,'REVIEW_REQUIRED'=>2,default=>3 });
} catch (Throwable $e) {
    fwrite(STDERR,"Plan dry run unavailable. Check the local database and migrations.\n");
    exit(1);
}
