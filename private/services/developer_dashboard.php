<?php
declare(strict_types=1);
require_once __DIR__ . '/paper_readiness.php';

/* The migration helper verifies a contiguous prefix of immutable recorded files. */
function acts_developer_migration_rows(array $names,array $history): array
{
    $applied=(int)($history['applied']??0);
    $state=$history['state']??'unavailable';
    if ($applied<0 || $applied>count($names) || (int)($history['expected']??-1)!==count($names)) {
        throw new RuntimeException('Invalid migration inventory.');
    }
    $rows=[];
    foreach ($names as $i=>$name) {
        if (!is_string($name) || !preg_match('/\A\d{8}_\d{3}_[a-z0-9_]+\.sql\z/',$name)) {
            throw new RuntimeException('Invalid migration name.');
        }
        $status=$i<$applied ? 'Verified applied' : match($state) {
            'pending'=>'Pending', 'mismatch'=>'Review required', default=>'Not verified',
        };
        $rows[]=['name'=>$name,'state'=>$status];
    }
    return $rows;
}

function acts_developer_dashboard($db,array $session): ?array
{
    mysqli_query($db,'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    mysqli_begin_transaction($db,MYSQLI_TRANS_START_READ_ONLY | MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
    try {
        if (!acts_can($db,$session,'admin.status.view') ||
            mysqli_fetch_assoc(mysqli_execute_query($db,"SELECT id FROM app_user
                WHERE id=? AND id=user AND role='admin' AND status=1",[$session['acts_user_id']]))===null) {
            mysqli_rollback($db); return null;
        }
        $files=glob(__DIR__.'/../../sql/migrations/*.sql')?:[];
        sort($files,SORT_STRING);
        $names=array_map('basename',$files);
        $history=acts_setup_migration_history($db);
        $mysql=acts_setup_mysql_supported(mysqli_fetch_row(mysqli_query($db,'SELECT VERSION()'))[0]??null);
        $rows=acts_developer_migration_rows($names,$history);
        $checksums=[];
        foreach ($files as $i=>$file) {
            $checksum=hash_file('sha256',$file);
            if ($checksum===false) { throw new RuntimeException('Unavailable migration checksum.'); }
            $checksums[]=$names[$i].':'.$checksum;
        }
        $report=[
            'history'=>$history,'rows'=>$rows,
            'migration_set'=>hash('sha256',implode("\n",$checksums)),
            'php_supported'=>PHP_VERSION_ID>=80300 && PHP_INT_SIZE===8 && extension_loaded('mysqli') && extension_loaded('curl'),
            'mysql_supported'=>$mysql,'live'=>false,
        ];
        mysqli_commit($db);
        return $report;
    } catch (Throwable $e) { mysqli_rollback($db); throw $e; }
}
