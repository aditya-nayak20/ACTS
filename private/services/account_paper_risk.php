<?php
declare(strict_types=1);
require_once __DIR__ . '/market_data.php';
require_once __DIR__ . '/priced_funding_identity.php';
require_once __DIR__ . '/paper_reconcile.php';
require_once __DIR__ . '/paper_risk_rules.php';
require_once __DIR__ . '/../models/priced_order.php';

function acts_paper_quote_policy(string $quote): ?array
{
    return match ($quote) {
        'INR'=>['quote'=>'INR','strategy'=>'DEMO_PAPER','opening'=>1000000],
        'USDT'=>['quote'=>'USDT','strategy'=>'DEMO_PRICED_USDT','opening'=>100000],
        default=>null,
    };
}

function acts_paper_period_bounds(string $today): array
{
    $day=DateTimeImmutable::createFromFormat('!Y-m-d',$today,new DateTimeZone('UTC'));
    if ($day===false || $day->format('Y-m-d')!==$today) { throw new InvalidArgumentException('Invalid UTC date.'); }
    return ['day'=>$today,'week'=>$day->modify('monday this week')->format('Y-m-d'),
        'month'=>$day->modify('first day of this month')->format('Y-m-d'),
        'end'=>$day->modify('+1 day')->format('Y-m-d')];
}

/* Read-only snapshot. Execution callers hold the existing per-user lock until settlement. */
function acts_account_paper_risk($db,int $owner,string $quote): ?array
{
    $policy=acts_paper_quote_policy($quote);
    if ($owner<1 || $policy===null || ($rules=acts_paper_rule_current($db,$owner,$quote))===null) { return null; }
    $dates=acts_paper_period_bounds((string)(mysqli_fetch_row(mysqli_query($db,'SELECT UTC_DATE()'))[0]??''));
    $active=ACTS_PAPER_ORDER_ACTIVE;
    $r=mysqli_execute_query($db,"WITH pairs AS (
        SELECT pair FROM app_priced_wallet WHERE user=? AND status=1 AND SUBSTRING_INDEX(pair,'_',-1)=?
        UNION SELECT pair FROM app_priced_fill WHERE user=? AND status=4 AND SUBSTRING_INDEX(pair,'_',-1)=?
        UNION SELECT pair FROM app_priced_order WHERE user=? AND $active AND SUBSTRING_INDEX(pair,'_',-1)=?
      ), fills AS (
        SELECT pair,
            SUM(IF(side='buy',-CAST(notional_minor AS SIGNED)-CAST(fee_minor AS SIGNED),
                CAST(notional_minor AS SIGNED)-CAST(fee_minor AS SIGNED))) cash_delta,
            SUM(IF(side='buy',CAST(lots AS SIGNED),-CAST(lots AS SIGNED))) net_lots,
            SUM(IF(side='buy',CAST(notional_minor AS SIGNED)+CAST(fee_minor AS SIGNED),
                -CAST(released_cost_minor AS SIGNED))) position_cost,
            SUM(CASE WHEN created>=? AND created<? THEN IF(side='buy',fee_minor,GREATEST(0,CAST(released_cost_minor AS SIGNED)+
                    CAST(fee_minor AS SIGNED)-CAST(notional_minor AS SIGNED))) ELSE 0 END) day_loss,
            SUM(CASE WHEN created>=? AND created<? THEN IF(side='buy',fee_minor,GREATEST(0,CAST(released_cost_minor AS SIGNED)+
                    CAST(fee_minor AS SIGNED)-CAST(notional_minor AS SIGNED))) ELSE 0 END) week_loss,
            SUM(CASE WHEN created>=? AND created<? THEN IF(side='buy',fee_minor,GREATEST(0,CAST(released_cost_minor AS SIGNED)+
                    CAST(fee_minor AS SIGNED)-CAST(notional_minor AS SIGNED))) ELSE 0 END) month_loss
        FROM app_priced_fill WHERE user=? AND status=4 AND SUBSTRING_INDEX(pair,'_',-1)=? GROUP BY pair
      ), holds AS (
        SELECT pair,SUM(IF(side='buy',remaining_lots*hold_per_lot,0)) cash_held,
            SUM(IF(side='sell',remaining_lots,0)) lots_held
        FROM app_priced_order WHERE user=? AND $active AND SUBSTRING_INDEX(pair,'_',-1)=? GROUP BY pair
      )
      SELECT w.id wallet_id,w.user,p.pair,w.created_at wallet_created_at,w.cash_minor,w.lots,
        r.wallet_id receipt_wallet_id,r.user receipt_user,r.status receipt_status,r.pair receipt_pair,r.quote receipt_quote,
        r.opening_minor,r.wallet_created_at receipt_created_at,r.receipt_sha256,COALESCE(f.cash_delta,0) cash_delta,COALESCE(f.net_lots,0) net_lots,
        COALESCE(f.position_cost,0) position_cost,COALESCE(f.day_loss,0) day_loss,
        COALESCE(f.week_loss,0) week_loss,COALESCE(f.month_loss,0) month_loss,
        COALESCE(h.cash_held,0) cash_held,COALESCE(h.lots_held,0) lots_held
      FROM pairs p LEFT JOIN app_priced_wallet w ON w.user=? AND w.status=1 AND w.pair=p.pair
      LEFT JOIN app_priced_wallet_funding r ON r.wallet_id=w.id
      LEFT JOIN fills f ON f.pair=p.pair LEFT JOIN holds h ON h.pair=p.pair LIMIT 101",
      [$owner,$quote,$owner,$quote,$owner,$quote,$dates['day'],$dates['end'],$dates['week'],$dates['end'],$dates['month'],$dates['end'],$owner,$quote,$owner,$quote,$owner]);
    $rows=mysqli_fetch_all($r,MYSQLI_ASSOC);
    if (count($rows)>100) { return null; }
    $exposure=0; $loss=0; $weekLoss=0; $monthLoss=0;
    foreach ($rows as $row) {
        $lots=(int)$row['lots']; $cost=(int)$row['position_cost']; $held=(int)$row['cash_held'];
        $day=(int)$row['day_loss']; $week=(int)$row['week_loss']; $month=(int)$row['month_loss'];
        if (!acts_market_pair_valid($row['pair']) || $row['cash_minor']===null ||
            ($principal=acts_priced_wallet_opening($row))===null || (int)$row['cash_minor']!==$principal+(int)$row['cash_delta'] ||
            $lots!==(int)$row['net_lots'] || $cost<0 || $cost>4294967295 ||
            ($lots===0 && $cost!==0) || $held<0 || $held>(int)$row['cash_minor'] ||
            (int)$row['lots_held']>$lots || $day<0 || $day>4294967295 || $week<$day || $week>4294967295 || $month<$day || $month>4294967295) { return null; }
        $exposure+=$cost+$held;
        $loss+=$day; $weekLoss+=$week; $monthLoss+=$month;
    }
    if ($quote==='INR') {
        // Fixed demo units never vary in price. Their only losses are the recorded fees.
        $fixed=PaperWallet($db,$owner);
        if ($fixed!==null) {
            if (!acts_paper_reconcile($db,$owner,$fixed)['matched'] ||
                (int)$fixed['demo_units']>10000000 || (int)$fixed['daily_fees_minor']>4294967295) { return null; }
            $exposure+=(int)$fixed['demo_units']*1000;
            $fixedFees=mysqli_fetch_assoc(mysqli_execute_query($db,"SELECT
                COALESCE(SUM(CASE WHEN created>=? AND created<? THEN fee_minor ELSE 0 END),0) day_loss,
                COALESCE(SUM(CASE WHEN created>=? AND created<? THEN fee_minor ELSE 0 END),0) week_loss,
                COALESCE(SUM(CASE WHEN created>=? AND created<? THEN fee_minor ELSE 0 END),0) month_loss
                FROM app_paper_order WHERE user=? AND status=4",
                [$dates['day'],$dates['end'],$dates['week'],$dates['end'],$dates['month'],$dates['end'],$owner]));
            $fd=(int)$fixedFees['day_loss']; $fw=(int)$fixedFees['week_loss']; $fm=(int)$fixedFees['month_loss'];
            if ($fd<0 || $fw<$fd || $fm<$fd || max($fd,$fw,$fm)>4294967295 ||
                $fd!==($fixed['fee_day']===$dates['day']?(int)$fixed['daily_fees_minor']:0)) { return null; }
            $loss+=$fd; $weekLoss+=$fw; $monthLoss+=$fm;
        } else {
            $orphan=mysqli_fetch_row(mysqli_execute_query($db,'SELECT COUNT(*) FROM app_paper_order WHERE user=?',[$owner]));
            if ((int)$orphan[0]!==0) { return null; }
        }
    }
    return ['exposure'=>$exposure,'daily_loss'=>$loss,'weekly_loss'=>$weekLoss,'monthly_loss'=>$monthLoss,
        'exposure_cap'=>$rules['account_exposure_minor'],'daily_cap'=>$rules['account_daily_loss_minor'],
        'weekly_cap'=>$rules['account_weekly_loss_minor'],'monthly_cap'=>$rules['account_monthly_loss_minor']];
}

function acts_account_paper_gate($db,int $owner,string $quote,int $delta,int $addedLoss,bool $buy): ?string
{
    $state=acts_account_paper_risk($db,$owner,$quote);
    return acts_paper_period_gate($state,$delta,$addedLoss,$buy);
}

function acts_paper_period_gate(?array $state,int $delta,int $addedLoss,bool $buy): ?string
{
    if ($state===null || $addedLoss<0) { return 'ACCOUNT_RISK_UNVERIFIED'; }
    foreach (['exposure','daily_loss','weekly_loss','monthly_loss','exposure_cap','daily_cap','weekly_cap','monthly_cap'] as $key) {
        if (!is_int($state[$key]??null) || $state[$key]<0) { return 'ACCOUNT_RISK_UNVERIFIED'; }
    }
    if ($state['daily_cap']<1 || $state['weekly_cap']<$state['daily_cap'] || $state['monthly_cap']<$state['weekly_cap'] ||
        $state['exposure_cap']<1 || $state['weekly_loss']<$state['daily_loss'] || $state['monthly_loss']<$state['daily_loss'] ||
        $state['exposure']+$delta<0) { return 'ACCOUNT_RISK_UNVERIFIED'; }
    if ($delta>0 && $state['exposure']+$delta>$state['exposure_cap']) { return 'ACCOUNT_EXPOSURE_LIMIT'; }
    if ($state['daily_loss']+$addedLoss>=$state['daily_cap']) { return 'ACCOUNT_DAILY_LOSS_LIMIT'; }
    // The explicit side is required: a reserved buy fill may reduce committed exposure.
    // New period caps never add a sell/exit block; pre-existing checks still apply.
    if ($buy && $state['weekly_loss']+$addedLoss>=$state['weekly_cap']) { return 'ACCOUNT_WEEKLY_LOSS_LIMIT'; }
    if ($buy && $state['monthly_loss']+$addedLoss>=$state['monthly_cap']) { return 'ACCOUNT_MONTHLY_LOSS_LIMIT'; }
    return null;
}
