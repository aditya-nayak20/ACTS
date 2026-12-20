<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/priced_paper.php';

if ($argc!==1 || !in_array(getenv('ACTS_ENV'),['local','test'],true)) {
    fwrite(STDERR,"Use the paper expiry check only against a local or test ACTS database.\n");
    exit(64);
}
try {
    $db=acts_app_db();
    $result=acts_priced_order_sweep($db);
    mysqli_close($db);
    echo gmdate('c').' '.json_encode($result,JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR,"Paper expiry cleanup failed. Check the local database and migrations.\n");
    exit(1);
}
