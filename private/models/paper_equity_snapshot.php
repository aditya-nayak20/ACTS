<?php
declare(strict_types=1);
function PaperEquitySnapshot($db,int $owner,string $quote,int $bucket): ?array
{
    return mysqli_fetch_assoc(mysqli_execute_query($db,"SELECT bucket_ms,wallet_set,wallet_count,equity_minor
        FROM app_paper_equity_snapshot WHERE user=? AND quote=? AND bucket_ms=? AND status=1",[$owner,$quote,$bucket]))?:null;
}
function PaperEquitySnapshots($db,int $owner,string $quote): array
{
    return mysqli_fetch_all(mysqli_execute_query($db,"SELECT bucket_ms,wallet_set,wallet_count,equity_minor
        FROM app_paper_equity_snapshot WHERE user=? AND quote=? AND status=1 ORDER BY bucket_ms DESC LIMIT 1001",
        [$owner,$quote]),MYSQLI_ASSOC);
}
function PaperEquitySnapshotNew($db,int $owner,string $quote,array $v): bool
{
    mysqli_execute_query($db,"INSERT INTO app_paper_equity_snapshot
        (user,status,created,created_at,modified,modified_at,`by`,quote,bucket_ms,wallet_set,wallet_count,equity_minor)
        VALUES (?,1,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),?,?,?,?,?,?)",
        [$owner,$owner,$quote,$v['bucket_ms'],$v['wallet_set'],$v['wallet_count'],$v['equity_minor']]);
    return mysqli_affected_rows($db)===1;
}
function PaperEquitySnapshotUpdate($db,array $f): bool { return false; }
function PaperEquitySnapshotStat($db,int $id,int $status): bool { return false; }
