<?php
declare(strict_types=1);

function acts_app_db()
{
    $name = getenv('ACTS_DB_NAME');
    $user = getenv('ACTS_DB_USER');
    $pass = getenv('ACTS_DB_PASSWORD');
    $port = getenv('ACTS_DB_PORT') ?: '3306';
    if (!in_array(getenv('ACTS_ENV'), ['local', 'test'], true) ||
        !is_string($name) || !preg_match('/\Aacts_(?:dev|test)(?:_[a-z0-9_]+)?\z/', $name) ||
        strlen($name) > 64 || !is_string($user) || $user === '' ||
        !is_string($pass) || $pass === '' || !ctype_digit($port) ||
        (int) $port < 1 || (int) $port > 65535 || !extension_loaded('mysqli')) {
        throw new RuntimeException('Local database is not configured.');
    }
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $db = mysqli_connect(getenv('ACTS_DB_HOST') ?: '127.0.0.1', $user, $pass, $name, (int) $port);
    mysqli_set_charset($db, 'utf8mb4');
    return $db;
}
