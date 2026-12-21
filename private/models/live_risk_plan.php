<?php
declare(strict_types=1);
function LiveRiskPlan($db,int $owner,string $quote):?array
{
    return mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT * FROM app_live_risk_plan WHERE user=? AND quote=?',[$owner,$quote]))?:null;
}
function LiveRiskPlans($db,int $owner):array
{
    return mysqli_fetch_all(mysqli_execute_query($db,'SELECT * FROM app_live_risk_plan WHERE user=? ORDER BY quote',[$owner]),MYSQLI_ASSOC);
}
function LiveRiskPlanNew($db,int $owner,string $quote,array $r):bool
{
    mysqli_execute_query($db,"INSERT INTO app_live_risk_plan
        (user,status,created,created_at,modified,modified_at,`by`,quote,max_order_minor,max_exposure_minor,max_daily_loss_minor,max_fee_minor,stop_loss_bps,take_profit_bps)
        VALUES (?,0,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),?,?,?,?,?,?,?,?)",
        [$owner,$owner,$quote,$r['max_order_minor'],$r['max_exposure_minor'],$r['max_daily_loss_minor'],$r['max_fee_minor'],$r['stop_loss_bps'],$r['take_profit_bps']]);
    return mysqli_affected_rows($db)===1;
}
function LiveRiskPlanUpdate($db,int $owner,string $quote,array $r):bool
{
    mysqli_execute_query($db,"UPDATE app_live_risk_plan SET max_order_minor=?,max_exposure_minor=?,max_daily_loss_minor=?,max_fee_minor=?,
        stop_loss_bps=?,take_profit_bps=?,modified=UTC_TIMESTAMP(),modified_at=UNIX_TIMESTAMP(),`by`=? WHERE user=? AND quote=? AND status=0",
        [$r['max_order_minor'],$r['max_exposure_minor'],$r['max_daily_loss_minor'],$r['max_fee_minor'],$r['stop_loss_bps'],$r['take_profit_bps'],$owner,$owner,$quote]);
    return true;
}
function LiveRiskPlanStat($db,int $owner,string $quote,int $status):bool
{
    // This table contains OFF drafts only. No change can authorize execution.
    return false;
}
