<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/paper_readiness.php';

function acts_local_check_error(string $message): never
{
    fwrite(STDERR,$message.PHP_EOL);
    exit(1);
}

$flag=$argv[1]??'';
if ($argc>2 || !in_array($flag,['','--php-only','--connection-only','--require-worker'],true)) {
    acts_local_check_error('Usage: php scripts/verify-local.php [--php-only|--connection-only|--require-worker]');
}
if (PHP_VERSION_ID<80300 || PHP_INT_SIZE!==8 || !extension_loaded('mysqli') || !extension_loaded('curl')) {
    acts_local_check_error('Use 64-bit PHP 8.3 or newer with mysqli and curl enabled in the CLI php.ini.');
}
echo 'PHP '.PHP_VERSION.': 64-bit, mysqli and curl available.'.PHP_EOL;
if ($flag==='--php-only') {
    echo 'PHP only: database, scheduler and market worker were not checked.'.PHP_EOL;
    exit(0);
}

$name=getenv('ACTS_DB_NAME'); $host=getenv('ACTS_DB_HOST');
if (getenv('ACTS_ENV')!=='local' || !is_string($name) || strlen($name)>64 ||
    !preg_match('/\Aacts_dev(?:_[a-z0-9_]+)?\z/',$name) ||
    ($host!==false && !in_array($host,['127.0.0.1','localhost'],true))) {
    acts_local_check_error('Set ACTS_ENV=local and use only a loopback acts_dev demo database.');
}
if (strtolower((string)getenv('ACTS_DB_USER'))==='root') {
    acts_local_check_error('Use a dedicated ACTS demo database account, not database root.');
}

try {
    $db=acts_app_db();
    $identity=acts_db_connection_identity($db);
    echo 'Loopback MySQL '.$identity['version'].' connection verified. No changes made by this checker.'.PHP_EOL;
    echo 'Port: '.$identity['port'].'; schema: '.$identity['db_name'].'; data directory: '.$identity['data_directory'].PHP_EOL;
    if (str_starts_with($identity['version'],'8.0.')) { echo 'Legacy MySQL 8.0: end of life; prefer 8.4 LTS for new ACTS installations.'.PHP_EOL; }
    if ($flag==='--connection-only') { mysqli_close($db); exit(0); }
    $history=acts_setup_migration_history($db);
    if ($history['state']!=='verified') {
        mysqli_close($db);
        acts_local_check_error($history['state']==='pending'
            ? 'Migrations pending in this checkout. Run the migration runner explicitly on the demo DB.'
            : 'Migration checksums or status could not be verified. Inspect; do not edit or replay history manually.');
    }
    $control=mysqli_fetch_row(mysqli_query($db,"SELECT status FROM app_risk_control
        WHERE user=0 AND control_key='paper_entries'"));
    if (!$control || !in_array((int)$control[0],[0,1],true)) {
        mysqli_close($db);
        acts_local_check_error('Paper risk controls are not in a verified state.');
    }
    $health=acts_market_worker_health($db);
    mysqli_close($db);
    echo 'Migration history verified; paper entries '.((int)$control[0]===0 ? 'paused.' : 'open for demo only.').PHP_EOL;
    echo 'Market worker: '.$health['state'].PHP_EOL;
    if ($flag==='--require-worker' && $health['state']!=='healthy') {
        acts_local_check_error('No healthy heartbeat and fresh snapshots yet. Check Task Scheduler and ACTS Admin Status.');
    }
    echo 'This checker does not place orders, start jobs or register a scheduled task.'.PHP_EOL;
} catch (Throwable $e) {
    acts_local_check_error('Local verification failed. Check the Oracle MySQL 8.4 LTS service, exact loopback port, dedicated ACTS credentials and migration state; no changes made.');
}
