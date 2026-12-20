<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || getenv('ACTS_ENV') !== 'test' ||
    !preg_match('/\Aacts_test(?:_[a-z0-9_]+)?\z/', (string) getenv('ACTS_DB_NAME'))) {
    exit(1);
}

require __DIR__ . '/../private/config/db.php';
$db = acts_app_db();
mysqli_query($db, "UPDATE app_role_permission SET status=0,modified=UTC_TIMESTAMP(),
    modified_at=UNIX_TIMESTAMP(),`by`=0
    WHERE user=0 AND role='admin' AND permission_key='admin.status.view' AND status=1");
if (mysqli_affected_rows($db) !== 1) {
    mysqli_close($db);
    exit(1);
}
mysqli_close($db);
