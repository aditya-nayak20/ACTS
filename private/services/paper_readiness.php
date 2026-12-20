<?php
declare(strict_types=1);
require_once __DIR__ . '/rbac.php';
require_once __DIR__ . '/market_worker.php';
require_once __DIR__ . '/../models/risk_control.php';
require_once __DIR__ . '/../models/auto_feed_gate.php';
require_once __DIR__ . '/../adapters/openrouter_advisor.php';

function acts_setup_mysql_supported(mixed $version): bool
{
    return is_string($version) && preg_match('/\A8\.0\.\d+(?:[-+ ].*)?\z/',$version)===1 &&
        stripos($version,'mariadb')===false;
}

function acts_setup_migration_history($db): array
{
    $files=glob(__DIR__.'/../../sql/migrations/*.sql')?:[];
    sort($files,SORT_STRING);
    $expected=count($files);
    if ($expected===0) { return ['state'=>'unavailable','applied'=>0,'expected'=>0]; }
    $table=mysqli_fetch_row(mysqli_query($db,"SELECT COUNT(*) FROM information_schema.TABLES
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_migration'"));
    if ((int)$table[0]!==1) { return ['state'=>'pending','applied'=>0,'expected'=>$expected]; }
    $limit=$expected+1;
    $rows=mysqli_fetch_all(mysqli_query($db,"SELECT migration_key,checksum,status
        FROM app_migration ORDER BY id LIMIT $limit"),MYSQLI_ASSOC);
    $matched=0;
    foreach ($rows as $i=>$row) {
        if (!isset($files[$i]) || $row['migration_key']!==basename($files[$i]) || (int)$row['status']!==4) {
            return ['state'=>'mismatch','applied'=>$matched,'expected'=>$expected];
        }
        $sum=hash_file('sha256',$files[$i]);
        if ($sum===false || !hash_equals($sum,$row['checksum'])) {
            return ['state'=>'mismatch','applied'=>$matched,'expected'=>$expected];
        }
        $matched++;
    }
    return ['state'=>$matched===$expected ? 'verified' : 'pending','applied'=>$matched,'expected'=>$expected];
}

function acts_paper_setup_readiness($db,array $session): ?array
{
    mysqli_begin_transaction($db,MYSQLI_TRANS_START_READ_ONLY | MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
    try {
        if (!acts_can($db,$session,'admin.status.view')) { mysqli_rollback($db); return null; }
        $mysql=acts_setup_mysql_supported(mysqli_fetch_row(mysqli_query($db,'SELECT VERSION()'))[0]??null);
        $history=acts_setup_migration_history($db);
        $data=[
            'php'=>PHP_VERSION_ID>=80300 && PHP_INT_SIZE===8 && extension_loaded('mysqli') && extension_loaded('curl'),
            'mysql'=>$mysql,'migrations'=>$history,'paper'=>'not_checked','worker'=>'not_checked','paused_pairs'=>null,
            'auto_flag'=>getenv('ACTS_ENABLE_PAPER_AUTOMATION')==='1',
            'openrouter'=>getenv('ACTS_ENABLE_OPENROUTER')!=='1' ? 'off' :
                (acts_openrouter_key()===null ? 'key_missing' : 'configured_unverified'),
            'live'=>false,
        ];
        if ($mysql && $history['state']==='verified') {
            try {
                $row=RiskControl($db,'paper_entries');
                $data['paper']=match ($row===null ? -1 : (int)$row['status']) {
                    0=>'paused',1=>'open',default=>'unknown',
                };
            } catch (Throwable $e) { $data['paper']='unknown'; }
            try { $data['worker']=acts_market_worker_health($db)['state']; }
            catch (Throwable $e) { $data['worker']='unavailable'; }
            try {
                $paused=mysqli_fetch_row(mysqli_query($db,'SELECT COUNT(*) FROM app_auto_feed_gate WHERE user=0 AND status=0'));
                $data['paused_pairs']=(int)$paused[0];
            } catch (Throwable $e) { /* Paused pairs stay unknown. */ }
        }
        mysqli_commit($db);
        return $data;
    } catch (Throwable $e) {
        mysqli_rollback($db);
        throw $e;
    }
}
