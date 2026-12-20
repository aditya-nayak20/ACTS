<?php
declare(strict_types=1);

function StrategyEvent($db,int $id): ?array
{
    if ($id<1) { return null; }
    $r=mysqli_execute_query($db,'SELECT id,strategy_id,action,from_status,to_status,created,`by`
        FROM app_strategy_event WHERE id=? AND user=0 AND status=4',[$id]);
    return mysqli_fetch_assoc($r) ?: null;
}

function StrategyEvents($db,array $filters): array
{
    $id=$filters['strategy_id']??null;
    $where=$id===null ? '' : ' AND e.strategy_id=?';
    $r=mysqli_execute_query($db,"SELECT e.id,e.strategy_id,e.action,e.from_status,e.to_status,e.created,e.`by`,
        s.title,s.strategy_key,s.version,s.quote_currency
        FROM app_strategy_event e JOIN app_strategy s ON s.id=e.strategy_id AND s.user=0
        WHERE e.user=0 AND e.status=4$where ORDER BY e.id DESC LIMIT 100",$id===null ? [] : [$id]);
    return mysqli_fetch_all($r,MYSQLI_ASSOC);
}

function StrategyEventNew($db,array $f): bool
{
    mysqli_execute_query($db,'INSERT INTO app_strategy_event
        (user,status,created,created_at,modified,modified_at,`by`,strategy_id,action,from_status,to_status)
        VALUES (0,4,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),?,?,?,?,?)',
        [$f['actor'],$f['strategy_id'],$f['action'],$f['before'],$f['after']]);
    return mysqli_affected_rows($db)===1;
}

function StrategyEventUpdate($db,array $f): bool { return false; }
function StrategyEventStat($db,int $id,int $status): bool { return false; }
