<?php
declare(strict_types=1);

function AutoPaperPlan($db,int $id,?int $owner=null,bool $lock=false): ?array
{
    if ($id<1 || ($owner!==null && $owner<1)) { return null; }
    $where=$owner===null ? '' : ' AND user=?';
    $r=mysqli_execute_query($db,"SELECT id,user,status,pair,strategy_id,last_reason,last_candle_ms,exit_enabled
        FROM app_auto_paper_plan WHERE id=?$where".($lock?' FOR UPDATE':''),
        $owner===null ? [$id] : [$id,$owner]);
    return mysqli_fetch_assoc($r) ?: null;
}

function AutoPaperPlans($db,array $f): array
{
    if (($f['operator_active']??false)===true) {
        if (PHP_SAPI!=='cli' || !in_array(getenv('ACTS_ENV'),['local','test'],true)) { return []; }
        return mysqli_fetch_all(mysqli_query($db,'SELECT id,user,pair,strategy_id,exit_enabled
            FROM app_auto_paper_plan WHERE status=1 ORDER BY id LIMIT 101'),MYSQLI_ASSOC);
    }
    $owner=(int)($f['owner']??0);
    if ($owner<1) { return []; }
    $r=mysqli_execute_query($db,'SELECT id,status,pair,strategy_id,last_reason,last_candle_ms,exit_enabled
        FROM app_auto_paper_plan WHERE user=? ORDER BY status DESC,id DESC LIMIT 100',[$owner]);
    return mysqli_fetch_all($r,MYSQLI_ASSOC);
}

function AutoPaperPlanNew($db,array $f): bool
{
    mysqli_execute_query($db,"INSERT INTO app_auto_paper_plan
        (user,status,created,created_at,modified,modified_at,`by`,pair,strategy_id,exit_enabled)
        VALUES (?,1,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),?,?,?,?)
        ON DUPLICATE KEY UPDATE status=1,strategy_id=?,exit_enabled=?,last_reason='WAITING_FOR_SIGNAL',last_candle_ms=NULL,
        modified=UTC_TIMESTAMP(),modified_at=UNIX_TIMESTAMP(),`by`=?",
        [$f['owner'],$f['owner'],$f['pair'],$f['strategy'],(int)($f['exit_enabled']??0),$f['strategy'],(int)($f['exit_enabled']??0),$f['owner']]);
    return true;
}

function AutoPaperPlanUpdate($db,array $f): bool
{
    mysqli_execute_query($db,'UPDATE app_auto_paper_plan SET last_reason=?,last_candle_ms=?
        WHERE id=? AND user=? AND status=1 AND strategy_id=?',
        [$f['reason'],$f['candle'],$f['id'],$f['owner'],$f['strategy']]);
    return mysqli_affected_rows($db)===1;
}

function AutoPaperPlanStat($db,int $id,int $status,int $owner): bool
{
    if ($id<1 || $status!==0 || $owner<1) { return false; }
    mysqli_execute_query($db,"UPDATE app_auto_paper_plan SET status=0,exit_enabled=0,modified=UTC_TIMESTAMP(),
        modified_at=UNIX_TIMESTAMP(),`by`=?,last_reason='USER_DISABLED' WHERE id=? AND user=? AND status=1",
        [$owner,$id,$owner]);
    return mysqli_affected_rows($db)===1;
}
