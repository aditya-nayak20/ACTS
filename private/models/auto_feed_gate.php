<?php
declare(strict_types=1);

function AutoFeedGate($db,string $pair,bool $lock=false): ?array
{
    $r=mysqli_execute_query($db,"SELECT pair,status,paused_ms,resumed_ms,`by`
        FROM app_auto_feed_gate WHERE user=0 AND pair=?".($lock?' FOR UPDATE':''),[$pair]);
    return mysqli_fetch_assoc($r) ?: null;
}

function AutoFeedGates($db,array $f): array
{
    $r=mysqli_execute_query($db,"SELECT pair,status,paused_ms,resumed_ms,`by`
        FROM app_auto_feed_gate WHERE user=0 ORDER BY status,paused_ms DESC LIMIT 100");
    return mysqli_fetch_all($r,MYSQLI_ASSOC);
}

function AutoFeedGateNew($db,array $f): void
{
    mysqli_execute_query($db,"INSERT INTO app_auto_feed_gate
        (user,status,created,created_at,modified,modified_at,`by`,pair,paused_ms)
        VALUES (0,0,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),0,?,?)
        ON DUPLICATE KEY UPDATE paused_ms=IF(status=0,paused_ms,?),resumed_ms=NULL,
            modified=UTC_TIMESTAMP(),modified_at=UNIX_TIMESTAMP(),`by`=0,status=0",
        [$f['pair'],$f['now'],$f['now']]);
}

function AutoFeedGateUpdate($db,array $f): bool { return false; }

function AutoFeedGateStat($db,string $pair,int $status,int $admin,int $now): bool
{
    if ($status!==1 || $admin<1) { return false; }
    mysqli_execute_query($db,"UPDATE app_auto_feed_gate
        SET status=1,resumed_ms=?,modified=UTC_TIMESTAMP(),modified_at=UNIX_TIMESTAMP(),`by`=?
        WHERE user=0 AND pair=? AND status=0",[$now,$admin,$pair]);
    return mysqli_affected_rows($db)===1;
}
