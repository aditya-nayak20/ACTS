<?php
declare(strict_types=1);

function WorkerStatus($db,string $key,bool $lock=false): ?array
{
    $r=mysqli_execute_query($db,'SELECT worker_key,phase,started_ms,heartbeat_ms,finished_ms,pair_count,failed_count,pair_set,recovery_count,last_recovery_ms
        FROM app_worker_status WHERE user=0 AND worker_key=? AND status=1'.($lock?' FOR UPDATE':''),[$key]);
    return mysqli_fetch_assoc($r) ?: null;
}

function WorkerStatuses($db,array $filters): array
{
    return mysqli_fetch_all(mysqli_execute_query($db,'SELECT worker_key,phase,heartbeat_ms,failed_count
        FROM app_worker_status WHERE user=0 AND status=1 ORDER BY id LIMIT 20'),MYSQLI_ASSOC);
}

function WorkerStatusNew($db,array $f): bool
{
    $set=json_encode($f['pairs'],JSON_THROW_ON_ERROR);
    $n=count($f['pairs']);
    mysqli_execute_query($db,"INSERT INTO app_worker_status
        (user,status,created,created_at,modified,modified_at,`by`,worker_key,phase,started_ms,heartbeat_ms,pair_count,
         failed_count,pair_set)
        VALUES (0,1,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),0,?,'running',?,?,?,0,?)
        ON DUPLICATE KEY UPDATE
            recovery_count=IF(phase='running',LEAST(recovery_count+1,4294967295),recovery_count),
            last_recovery_ms=IF(phase='running',?,last_recovery_ms),
            phase='running',started_ms=?,heartbeat_ms=?,pair_count=?,failed_count=0,pair_set=?,
            finished_ms=NULL,modified=UTC_TIMESTAMP(),modified_at=UNIX_TIMESTAMP()",
        [$f['key'],$f['now'],$f['now'],$n,$set,$f['now'],$f['now'],$f['now'],$n,$set]);
    return true;
}

function WorkerStatusUpdate($db,array $f): bool
{
    mysqli_execute_query($db,"UPDATE app_worker_status SET heartbeat_ms=?,phase=?,failed_count=?,finished_ms=?,
        modified=UTC_TIMESTAMP(),modified_at=UNIX_TIMESTAMP() WHERE user=0 AND worker_key=? AND status=1",
        [$f['now'],$f['phase'],$f['failed'],$f['finished'],$f['key']]);
    return true;
}

function WorkerStatusStat($db,int $id,int $status): bool { return false; }

function MarketSnapshot($db,string $pair,bool $lock=false): ?array
{
    $r=mysqli_execute_query($db,'SELECT pair,checked_ms,success_ms,candle_open_ms,last_close,error_code,failure_streak,warning_since_ms
        FROM app_market_snapshot WHERE user=0 AND pair=? AND status=1'.($lock?' FOR UPDATE':''),[$pair]);
    return mysqli_fetch_assoc($r) ?: null;
}

function MarketSnapshots($db,array $filters): array
{
    $pairs=$filters['pairs']??null;
    if ($pairs!==null && (!is_array($pairs) || $pairs===[] || count($pairs)>4)) { return []; }
    $criteria=$pairs===null ? 'checked_ms>=?' : 'pair IN ('.implode(',',array_fill(0,count($pairs),'?')).')';
    $params=$pairs===null ? [(int)($filters['since']??0)] : array_values($pairs);
    $r=mysqli_execute_query($db,"SELECT pair,checked_ms,success_ms,candle_open_ms,last_close,error_code,failure_streak,warning_since_ms
        FROM app_market_snapshot WHERE user=0 AND status=1 AND $criteria ORDER BY pair LIMIT 12",$params);
    return mysqli_fetch_all($r,MYSQLI_ASSOC);
}

function MarketSnapshotNew($db,array $f): bool
{
    mysqli_execute_query($db,"INSERT INTO app_market_snapshot
        (user,status,created,created_at,modified,modified_at,`by`,pair,checked_ms,success_ms,candle_open_ms,last_close,error_code,failure_streak,warning_since_ms)
        VALUES (0,1,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),0,?,?,?,?,?,?,?,?)",
        [$f['pair'],$f['now'],$f['success'],$f['candle'],$f['close'],$f['error'],$f['streak'],$f['warning']]);
    return true;
}

function MarketSnapshotUpdate($db,array $f): bool
{
    mysqli_execute_query($db,"UPDATE app_market_snapshot SET checked_ms=?,error_code=?,failure_streak=?,warning_since_ms=?,
        success_ms=COALESCE(?,success_ms),candle_open_ms=COALESCE(?,candle_open_ms),last_close=COALESCE(?,last_close),
        modified=UTC_TIMESTAMP(),modified_at=UNIX_TIMESTAMP() WHERE user=0 AND pair=? AND status=1",
        [$f['now'],$f['error'],$f['streak'],$f['warning'],$f['success'],$f['candle'],$f['close'],$f['pair']]);
    return true;
}

function MarketSnapshotStat($db,int $id,int $status): bool { return false; }
