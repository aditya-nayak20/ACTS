<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit;
}

require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/auth.php';

$email = acts_auth_email($argv[1] ?? null);
$name = trim($argv[2] ?? '');
$role = $argv[3] ?? 'user';
/* The password is intentionally read from STDIN, not command-line arguments. */
$line = fgets(STDIN, 256);
$pass = $line === false ? '' : rtrim($line, "\r\n");
if (!in_array($role, ['user','admin'], true) || $email === null || $name === '' || strlen($name) > 100 ||
    strlen($pass) < 12 || strlen($pass) > 72 || str_contains($pass, "\0")) {
    fwrite(STDERR, "Provide a valid email, display name and 12–72 byte demo password on STDIN.\n");
    exit(1);
}

try {
    $db = acts_app_db();
    $id = UserNew($db, ['email'=>$email, 'display_name'=>$name,
        'role'=>$role, 'password_hash'=>password_hash($pass, PASSWORD_BCRYPT)]);
    mysqli_close($db);
    echo "Created demo user $id\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Account not created. Check the local database, migrations and unique email.\n");
    exit(1);
}
