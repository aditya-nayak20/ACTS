<?php
declare(strict_types=1);

function WorkerStatus($db,string $key): ?array
{
    $r=mysqli_execute_query($db,'SELECT worker_key,phase,started_ms,heartbeat_ms,finished_ms,pair_count,failed_count
        FROM app_worker_status WHERE user=0 AND worker_key=? AND status=1',[$key]);
    return mysqli_fetch_assoc($r) ?: null;
}

function WorkerStatuses($db,array $filters): array
{
    return mysqli_fetch_all(mysqli_execute_query($db,'SELECT worker_key,phase,heartbeat_ms,failed_count
        FROM app_worker_status WHERE user=0 AND status=1 ORDER BY id LIMIT 20'),MYSQLI_ASSOC);
}

function WorkerStatusNew($db,array $f): bool
{
    mysqli_execute_query($db,"INSERT INTO app_worker_status
        (user,status,created,created_at,modified,modified_at,`by`,worker_key,phase,started_ms,heartbeat_ms,pair_count,failed_count)
        VALUES (0,1,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),0,?,'running',?,?,?,0)
        ON DUPLICATE KEY UPDATE phase='running',started_ms=?,heartbeat_ms=?,pair_count=?,failed_count=0,
            finished_ms=NULL,modified=UTC_TIMESTAMP(),modified_at=UNIX_TIMESTAMP()",
        [$f['key'],$f['now'],$f['now'],$f['pairs'],$f['now'],$f['now'],$f['pairs']]);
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

function MarketSnapshot($db,string $pair): ?array
{
    $r=mysqli_execute_query($db,'SELECT pair,checked_ms,success_ms,candle_open_ms,last_close,error_code
        FROM app_market_snapshot WHERE user=0 AND pair=? AND status=1',[$pair]);
    return mysqli_fetch_assoc($r) ?: null;
}

function MarketSnapshots($db,array $filters): array
{
    $r=mysqli_execute_query($db,'SELECT pair,checked_ms,success_ms,candle_open_ms,last_close,error_code
        FROM app_market_snapshot WHERE user=0 AND status=1 AND checked_ms>=? ORDER BY pair LIMIT 12',
        [(int)($filters['since']??0)]);
    return mysqli_fetch_all($r,MYSQLI_ASSOC);
}

function MarketSnapshotNew($db,array $f): bool
{
    mysqli_execute_query($db,"INSERT INTO app_market_snapshot
        (user,status,created,created_at,modified,modified_at,`by`,pair,checked_ms,success_ms,candle_open_ms,last_close,error_code)
        VALUES (0,1,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),0,?,?,?,?,?,?)",
        [$f['pair'],$f['now'],$f['success'],$f['candle'],$f['close'],$f['error']]);
    return true;
}

function MarketSnapshotUpdate($db,array $f): bool
{
    mysqli_execute_query($db,"UPDATE app_market_snapshot SET checked_ms=?,error_code=?,
        success_ms=COALESCE(?,success_ms),candle_open_ms=COALESCE(?,candle_open_ms),last_close=COALESCE(?,last_close),
        modified=UTC_TIMESTAMP(),modified_at=UNIX_TIMESTAMP() WHERE user=0 AND pair=? AND status=1",
        [$f['now'],$f['error'],$f['success'],$f['candle'],$f['close'],$f['pair']]);
    return true;
}

function MarketSnapshotStat($db,int $id,int $status): bool { return false; }
