<?php
declare(strict_types=1);
require_once __DIR__ . '/market_data.php';
require_once __DIR__ . '/paper_reconcile.php';
require_once __DIR__ . '/../models/priced_order.php';

function acts_paper_quote_policy(string $quote): ?array
{
    return match ($quote) {
        'INR'=>['quote'=>'INR','strategy'=>'DEMO_PAPER','opening'=>1000000,'exposure'=>'5000.00',
            'daily_loss'=>'100.00','account_exposure'=>750000,'account_loss'=>15000],
        'USDT'=>['quote'=>'USDT','strategy'=>'DEMO_PRICED_USDT','opening'=>100000,'exposure'=>'500.00',
            'daily_loss'=>'20.00','account_exposure'=>75000,'account_loss'=>3000],
        default=>null,
    };
}

/* Read-only snapshot. Execution callers hold the existing per-user lock until settlement. */
function acts_account_paper_risk($db,int $owner,string $quote): ?array
{
    $policy=acts_paper_quote_policy($quote);
    if ($owner<1 || $policy===null) { return null; }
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
            SUM(CASE WHEN created>=UTC_DATE() AND created<UTC_DATE()+INTERVAL 1 DAY
                THEN IF(side='buy',fee_minor,GREATEST(0,CAST(released_cost_minor AS SIGNED)+
                    CAST(fee_minor AS SIGNED)-CAST(notional_minor AS SIGNED))) ELSE 0 END) day_loss
        FROM app_priced_fill WHERE user=? AND status=4 AND SUBSTRING_INDEX(pair,'_',-1)=? GROUP BY pair
      ), holds AS (
        SELECT pair,SUM(IF(side='buy',remaining_lots*hold_per_lot,0)) cash_held,
            SUM(IF(side='sell',remaining_lots,0)) lots_held
        FROM app_priced_order WHERE user=? AND $active AND SUBSTRING_INDEX(pair,'_',-1)=? GROUP BY pair
      )
      SELECT p.pair,w.cash_minor,w.lots,COALESCE(f.cash_delta,0) cash_delta,COALESCE(f.net_lots,0) net_lots,
        COALESCE(f.position_cost,0) position_cost,COALESCE(f.day_loss,0) day_loss,
        COALESCE(h.cash_held,0) cash_held,COALESCE(h.lots_held,0) lots_held
      FROM pairs p LEFT JOIN app_priced_wallet w ON w.user=? AND w.status=1 AND w.pair=p.pair
      LEFT JOIN fills f ON f.pair=p.pair LEFT JOIN holds h ON h.pair=p.pair LIMIT 101",
      [$owner,$quote,$owner,$quote,$owner,$quote,$owner,$quote,$owner,$quote,$owner]);
    $rows=mysqli_fetch_all($r,MYSQLI_ASSOC);
    if (count($rows)>100) { return null; }
    $exposure=0; $loss=0;
    foreach ($rows as $row) {
        $lots=(int)$row['lots']; $cost=(int)$row['position_cost']; $held=(int)$row['cash_held'];
        $day=(int)$row['day_loss'];
        if (!acts_market_pair_valid($row['pair']) || $row['cash_minor']===null ||
            (int)$row['cash_minor']!==$policy['opening']+(int)$row['cash_delta'] ||
            $lots!==(int)$row['net_lots'] || $cost<0 || $cost>4294967295 ||
            ($lots===0 && $cost!==0) || $held<0 || $held>(int)$row['cash_minor'] ||
            (int)$row['lots_held']>$lots || $day<0 || $day>4294967295) { return null; }
        $exposure+=$cost+$held;
        $loss+=$day;
    }
    if ($quote==='INR') {
        // Fixed demo units never vary in price. Their only losses are the recorded fees.
        $fixed=PaperWallet($db,$owner);
        if ($fixed!==null) {
            if (!acts_paper_reconcile($db,$owner,$fixed)['matched'] ||
                (int)$fixed['demo_units']>10000000 || (int)$fixed['daily_fees_minor']>4294967295) { return null; }
            $exposure+=(int)$fixed['demo_units']*1000;
            if ($fixed['fee_day']===gmdate('Y-m-d')) { $loss+=(int)$fixed['daily_fees_minor']; }
        } else {
            $orphan=mysqli_fetch_row(mysqli_execute_query($db,'SELECT COUNT(*) FROM app_paper_order WHERE user=?',[$owner]));
            if ((int)$orphan[0]!==0) { return null; }
        }
    }
    return ['exposure'=>$exposure,'daily_loss'=>$loss,'exposure_cap'=>$policy['account_exposure'],'daily_cap'=>$policy['account_loss']];
}

function acts_account_paper_gate($db,int $owner,string $quote,int $delta,int $addedLoss): ?string
{
    $state=acts_account_paper_risk($db,$owner,$quote);
    if ($state===null || $addedLoss<0 || $state['exposure']+$delta<0) { return 'ACCOUNT_RISK_UNVERIFIED'; }
    if ($delta>0 && $state['exposure']+$delta>$state['exposure_cap']) { return 'ACCOUNT_EXPOSURE_LIMIT'; }
    if ($state['daily_loss']+$addedLoss>=$state['daily_cap']) { return 'ACCOUNT_DAILY_LOSS_LIMIT'; }
    return null;
}
