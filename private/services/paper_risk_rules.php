<?php
declare(strict_types=1);
require_once __DIR__.'/risk.php';
require_once __DIR__.'/../models/paper_risk_rule.php';

function acts_paper_rule_fields(): array {
    return ['pair_exposure_minor','pair_daily_loss_minor','account_exposure_minor','account_daily_loss_minor',
        'stop_loss_bps','take_profit_bps','account_weekly_loss_minor','account_monthly_loss_minor','trade_risk_budget_minor','min_reward_risk_hundredths','max_drawdown_bps'];
}

/* Fixed ceilings cap settings, not the active rule. Active values only come from the DB. */
function acts_paper_rule_validate(array $row,string $quote): ?array
{
    $maximum=match($quote) {
        'INR'=>[500000,10000,750000,15000,10000,10000,45000,120000,10000,1000,1000],
        'USDT'=>[50000,2000,75000,3000,10000,10000,9000,24000,2000,1000,1000],
        default=>null,
    };
    if ($maximum===null) { return null; }
    $v=[];
    foreach (acts_paper_rule_fields() as $i=>$name) {
        $raw=$row[$name]??null;
        if ((!is_int($raw) && !(is_string($raw)&&ctype_digit($raw)&&strlen($raw)<=9)) ||
            (int)$raw<1 || (int)$raw>$maximum[$i]) { return null; }
        $v[$name]=(int)$raw;
    }
    return $v['pair_exposure_minor']<=$v['account_exposure_minor'] &&
        $v['pair_daily_loss_minor']<=$v['account_daily_loss_minor'] &&
        $v['account_daily_loss_minor']<=$v['account_weekly_loss_minor'] &&
        $v['account_weekly_loss_minor']<=$v['account_monthly_loss_minor'] &&
        $v['trade_risk_budget_minor']<=$v['pair_daily_loss_minor'] && $v['min_reward_risk_hundredths']>=100 ? $v : null;
}

function acts_paper_rule_current($db,int $owner,string $quote): ?array
{
    if ($owner<1 || !in_array($quote,['INR','USDT'],true)) { return null; }
    $base=PaperRiskRule($db,0,$quote);
    if ($base===null || (int)$base['status']!==1 || ($limit=acts_paper_rule_validate($base,$quote))===null) { return null; }
    $row=PaperRiskRule($db,$owner,$quote);
    if ($row===null) { return $limit; }
    if ((int)$row['status']!==1 || ($v=acts_paper_rule_validate($row,$quote))===null) { return null; }
    foreach (array_merge(array_slice(acts_paper_rule_fields(),0,4),['account_weekly_loss_minor','account_monthly_loss_minor','trade_risk_budget_minor','max_drawdown_bps']) as $key) {
        if ($v[$key]>$limit[$key]) { return null; }
    }
    return $v['min_reward_risk_hundredths']>=$limit['min_reward_risk_hundredths']?$v:null;
}

/* Account lock matches all paper settlement paths; no caller-supplied user ID. */
function acts_paper_rule_save($db,array $session,string $quote,array $form): bool
{
    $owner=$session['acts_user_id']??null;
    if (!is_int($owner) || $owner<1 || !acts_can($db,$session,'strategy.enable')) { return false; }
    $v=[];
    foreach (acts_paper_rule_fields() as $key) { $v[$key]=acts_risk_minor($form[$key]??null); }
    $v=acts_paper_rule_validate($v,$quote);
    if ($v===null) { return false; }
    mysqli_begin_transaction($db);
    try {
        $control=mysqli_fetch_assoc(mysqli_query($db,"SELECT status FROM app_risk_control WHERE user=0 AND control_key='paper_entries' FOR UPDATE"));
        $identity=mysqli_fetch_assoc(mysqli_execute_query($db,"SELECT id FROM app_user WHERE id=? AND user=id AND status=1 FOR UPDATE",[$owner]));
        $base=PaperRiskRule($db,0,$quote);
        if ($control===null || (int)$control['status']!==0 || $identity===null || !acts_can($db,$session,'strategy.enable') ||
            $base===null || (int)$base['status']!==1 || ($limit=acts_paper_rule_validate($base,$quote))===null) {
            mysqli_rollback($db); return false;
        }
        foreach (array_merge(array_slice(acts_paper_rule_fields(),0,4),['account_weekly_loss_minor','account_monthly_loss_minor','trade_risk_budget_minor','max_drawdown_bps']) as $key) {
            if ($v[$key]>$limit[$key]) { mysqli_rollback($db); return false; }
        }
        if ($v['min_reward_risk_hundredths']<$limit['min_reward_risk_hundredths']) { mysqli_rollback($db); return false; }
        $ok=PaperRiskRule($db,$owner,$quote)===null
            ?PaperRiskRuleNew($db,$owner,$quote,$v):PaperRiskRuleUpdate($db,$owner,$quote,$v);
        if (!$ok) { mysqli_rollback($db); return false; }
        mysqli_commit($db); return true;
    } catch (Throwable $e) { mysqli_rollback($db); return false; }
}

/* Pure read-only preview using net, fee-adjusted current position value.
 * Does not trigger a sale. Integer products bounded below 2^63. */
function acts_paper_exit_preview(array $rules,int $cost,int $netValue): string
{
    if ($cost<1 || $cost>4294967295 || $netValue<0 || $netValue>4294967295 ||
        !is_int($rules['stop_loss_bps']??null) || !is_int($rules['take_profit_bps']??null) ||
        $rules['stop_loss_bps']<1 || $rules['stop_loss_bps']>10000 ||
        $rules['take_profit_bps']<1 || $rules['take_profit_bps']>10000) { return 'REVIEW_REQUIRED'; }
    $delta=($netValue-$cost)*10000;
    if ($delta<=-$cost*$rules['stop_loss_bps']) { return 'STOP_LOSS_THRESHOLD'; }
    if ($delta>=$cost*$rules['take_profit_bps']) { return 'TAKE_PROFIT_THRESHOLD'; }
    return 'HOLD_THRESHOLD_NOT_REACHED';
}
