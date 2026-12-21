<?php
declare(strict_types=1);
function DemoAutoPlan($db,int $id): ?array
{
    return mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT * FROM app_demo_auto_plan WHERE id=?',[$id]))?:null;
}
function DemoAutoPlans($db,int $owner): array
{
    return mysqli_fetch_all(mysqli_execute_query($db,'SELECT id,provider,symbol,strategy_id,quantity,max_daily_attempts,status,last_candle_ms,last_reason FROM app_demo_auto_plan WHERE user=? ORDER BY id LIMIT 100',[$owner]),MYSQLI_ASSOC);
}
function DemoAutoPlanNew($db,int $owner,array $f): bool
{
    mysqli_execute_query($db,"INSERT INTO app_demo_auto_plan
        (user,status,created,created_at,modified,modified_at,`by`,provider,symbol,strategy_id,quantity,max_daily_attempts)
        VALUES (?,1,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE status=1,`by`=?,strategy_id=?,quantity=?,max_daily_attempts=?,modified=UTC_TIMESTAMP(),modified_at=UNIX_TIMESTAMP()",
        [$owner,$owner,$f['provider'],$f['symbol'],$f['strategy_id'],$f['quantity'],$f['max_daily_attempts'],
         $owner,$f['strategy_id'],$f['quantity'],$f['max_daily_attempts']]);
    return true;
}
function DemoAutoPlanUpdate($db,int $id,int $owner,int $candle,string $reason): bool
{
    mysqli_execute_query($db,'UPDATE app_demo_auto_plan SET last_candle_ms=?,last_reason=?,modified=UTC_TIMESTAMP(),modified_at=UNIX_TIMESTAMP()
        WHERE id=? AND user=? AND status=1 AND (last_candle_ms IS NULL OR last_candle_ms<?)',[$candle,$reason,$id,$owner,$candle]);
    return mysqli_affected_rows($db)===1;
}
function DemoAutoPlanStat($db,int $id,int $owner,int $status): bool
{
    if ($status!==0) { return false; }
    mysqli_execute_query($db,'UPDATE app_demo_auto_plan SET status=0,modified=UTC_TIMESTAMP(),modified_at=UNIX_TIMESTAMP() WHERE id=? AND user=? AND status=1',[$id,$owner]);
    return mysqli_affected_rows($db)===1;
}
