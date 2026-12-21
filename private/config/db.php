<?php
declare(strict_types=1);
require_once __DIR__.'/db_engine.php';

function acts_app_db()
{
    $env=getenv('ACTS_ENV');
    $name=getenv('ACTS_DB_NAME');
    $user=getenv('ACTS_DB_USER');
    $pass=getenv('ACTS_DB_PASSWORD');
    $host=getenv('ACTS_DB_HOST')?:'127.0.0.1';
    $port=getenv('ACTS_DB_PORT')?:'3306';
    $pattern=$env==='local'?'/\Aacts_dev(?:_[a-z0-9_]+)?\z/':'/\Aacts_test(?:_[a-z0-9_]+)?\z/';
    if (!in_array($env,['local','test'],true)||!in_array($host,['127.0.0.1','localhost'],true)||
        !is_string($name)||!preg_match($pattern,$name)||strlen($name)>64||!is_string($user)||$user===''||
        strtolower($user)==='root'||!is_string($pass)||$pass===''||!ctype_digit($port)||
        (int)$port<1||(int)$port>65535||!extension_loaded('mysqli')) {
        throw new RuntimeException('Local dedicated loopback ACTS database is not configured.');
    }
    mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
    // Always use TCP; localhost must not silently select another service through a socket.
    $db=mysqli_connect('127.0.0.1',$user,$pass,$name,(int)$port);
    try {
        $identity=acts_db_connection_identity($db);
        if ($identity['db_name']!==$name||(int)$identity['port']!==(int)$port) {
            throw new RuntimeException('ACTS connected to an unexpected database or port.');
        }
        $expected=getenv('ACTS_DB_EXPECTED_DATA_DIR');
        if (is_string($expected)&&$expected!=='') {
            $normalize=static fn(string $path):string=>rtrim(str_replace('\\','/',$path),'/');
            $actual=$normalize((string)$identity['data_directory']);$target=$normalize($expected);
            if (PHP_OS_FAMILY==='Windows') { $actual=strtolower($actual);$target=strtolower($target); }
            if ($actual!==$target) { throw new RuntimeException('Unexpected database data directory; no changes made.'); }
        }
        if (getenv('ACTS_DB_REQUIRE_84')==='1'&&!str_starts_with($identity['version'],'8.4.')) {
            throw new RuntimeException('MySQL 8.4 LTS required for this setup operation.');
        }
        mysqli_set_charset($db,'utf8mb4');
        return $db;
    } catch (Throwable $e) { mysqli_close($db);throw $e; }
}
