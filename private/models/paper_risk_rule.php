<?php
declare(strict_types=1);

function PaperRiskRule($db,int $owner,string $quote): ?array
{
    return mysqli_fetch_assoc(mysqli_execute_query($db,
        'SELECT * FROM app_paper_risk_rule WHERE user=? AND quote=?',[$owner,$quote]))?:null;
}
function PaperRiskRules($db,int $owner): array
{
    return mysqli_fetch_all(mysqli_execute_query($db,
        'SELECT * FROM app_paper_risk_rule WHERE user=? ORDER BY quote',[$owner]),MYSQLI_ASSOC);
}
function PaperRiskRuleNew($db,int $owner,string $quote,array $v): bool
{
    if ($owner<1) { return false; }
    mysqli_execute_query($db,"INSERT INTO app_paper_risk_rule
        (user,status,created,created_at,modified,modified_at,`by`,quote,pair_exposure_minor,pair_daily_loss_minor,
        account_exposure_minor,account_daily_loss_minor,stop_loss_bps,take_profit_bps,account_weekly_loss_minor,account_monthly_loss_minor,trade_risk_budget_minor,min_reward_risk_hundredths,max_drawdown_bps)
        VALUES (?,1,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),?,?,?,?,?,?,?,?,?,?,?,?,?)",
        [$owner,$owner,$quote,$v['pair_exposure_minor'],$v['pair_daily_loss_minor'],$v['account_exposure_minor'],
            $v['account_daily_loss_minor'],$v['stop_loss_bps'],$v['take_profit_bps'],$v['account_weekly_loss_minor'],$v['account_monthly_loss_minor'],$v['trade_risk_budget_minor'],$v['min_reward_risk_hundredths'],$v['max_drawdown_bps']]);
    return mysqli_affected_rows($db)===1;
}
function PaperRiskRuleUpdate($db,int $owner,string $quote,array $v): bool
{
    if ($owner<1) { return false; }
    mysqli_execute_query($db,"UPDATE app_paper_risk_rule SET pair_exposure_minor=?,pair_daily_loss_minor=?,
        account_exposure_minor=?,account_daily_loss_minor=?,stop_loss_bps=?,take_profit_bps=?,
        account_weekly_loss_minor=?,account_monthly_loss_minor=?,trade_risk_budget_minor=?,min_reward_risk_hundredths=?,max_drawdown_bps=?,
        modified=UTC_TIMESTAMP(),modified_at=UNIX_TIMESTAMP(),`by`=? WHERE user=? AND quote=? AND status=1",
        [$v['pair_exposure_minor'],$v['pair_daily_loss_minor'],$v['account_exposure_minor'],
            $v['account_daily_loss_minor'],$v['stop_loss_bps'],$v['take_profit_bps'],$v['account_weekly_loss_minor'],$v['account_monthly_loss_minor'],$v['trade_risk_budget_minor'],$v['min_reward_risk_hundredths'],$v['max_drawdown_bps'],$owner,$owner,$quote]);
    return true;
}
function PaperRiskRuleStat($db,int $owner,string $quote,int $status): bool
{
    // Do not disable/delete a rule and silently bypass a previously tightened cap.
    return false;
}
