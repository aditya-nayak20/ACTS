<?php
declare(strict_types=1);

function AutoPaperEvent($db,int $owner,int $id): ?array
{
    if ($owner<1 || $id<1) { return null; }
    $r=mysqli_execute_query($db,"SELECT id,plan_id,strategy_id,pair,bucket_kind,bucket_ms,outcome,reason,side,fill_id,created
        FROM app_auto_paper_event WHERE user=? AND id=? AND status=4",[$owner,$id]);
    return mysqli_fetch_assoc($r) ?: null;
}

function AutoPaperEvents($db,array $f): array
{
    $owner=(int)($f['owner']??0);
    if ($owner<1) { return []; }
    $r=mysqli_execute_query($db,"SELECT id,plan_id,strategy_id,pair,bucket_kind,bucket_ms,outcome,reason,side,fill_id,created
        FROM app_auto_paper_event WHERE user=? AND status=4 ORDER BY id DESC LIMIT 50",[$owner]);
    return mysqli_fetch_all($r,MYSQLI_ASSOC);
}

function AutoPaperEventNew($db,array $f): bool
{
    // Append-only: replays leave the first record and its timestamp untouched.
    mysqli_execute_query($db,"INSERT INTO app_auto_paper_event
        (user,status,created,created_at,modified,modified_at,`by`,plan_id,strategy_id,pair,bucket_kind,bucket_ms,
         outcome,reason,side,fill_id)
        VALUES (?,4,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),0,?,?,?,?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE id=id",
        [$f['owner'],$f['plan'],$f['strategy'],$f['pair'],$f['kind'],$f['bucket'],
            $f['outcome'],$f['reason'],$f['side']??null,$f['fill']??null]);
    return mysqli_affected_rows($db)===1;
}

function AutoPaperEventUpdate($db,array $f): bool { return false; }
function AutoPaperEventStat($db,int $id,int $status): bool { return false; }
