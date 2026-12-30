<?php
declare(strict_types=1);
require_once __DIR__ . '/priced_paper.php';

function acts_paper_dashboard($db,array $session): ?array
{
    mysqli_begin_transaction($db,MYSQLI_TRANS_START_READ_ONLY | MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
    try {
        if (!acts_can($db,$session,'strategy.enable')) { mysqli_rollback($db); return null; }
        $owner=$session['acts_user_id'];
        $wallets=PricedWallets($db,['owner'=>$owner,'summary'=>true]);
        $orders=PricedOrders($db,['owner'=>$owner,'open_only'=>true]);
        $fills=PricedFills($db,['owner'=>$owner]);
        $limits=['INR'=>acts_account_paper_risk($db,$owner,'INR'),
            'USDT'=>acts_account_paper_risk($db,$owner,'USDT')];
        $control=RiskControl($db,'paper_entries');
        mysqli_commit($db);
    } catch (Throwable $e) {
        mysqli_rollback($db);
        throw $e;
    }
    $groups=['INR'=>[],'USDT'=>[]];
    $review=false;
    foreach (array_slice($wallets,0,50) as $row) {
        $policy=acts_priced_market_policy($row['pair']);
        if ($policy===null) { $review=true; continue; }
        $cash=(int)$row['cash_minor']; $lots=(int)$row['lots'];
        $heldCash=(int)$row['cash_held']; $heldLots=(int)$row['lots_held'];
        $reconciled=acts_priced_wallet_snapshot_issues($row,$policy)===[];
        $review=$review || !$reconciled;
        $groups[$policy['quote']][]=[
            'pair'=>$row['pair'],'opening_minor'=>$reconciled&&$row['receipt_wallet_id']!==null?acts_priced_wallet_opening($row):null,
            'funding_state'=>$row['receipt_wallet_id']===null?'LEGACY_UNATTESTED':($reconciled?'RECORDED':'REVIEW_REQUIRED'),'verified'=>$reconciled,'cash'=>$cash,'lots'=>$lots,
            'cash_held'=>$heldCash,'lots_held'=>$heldLots,
            'available_cash'=>$reconciled ? $cash-$heldCash : null,
            'available_lots'=>$reconciled ? $lots-$heldLots : null,
            'fees'=>(int)$row['total_fees'],
            'pnl'=>$reconciled ? (int)$row['realized_pnl'] : null,
            'open_orders'=>(int)$row['open_count'],
        ];
    }
    return [
        'groups'=>$groups,'limits'=>$limits,'orders'=>array_slice($orders,0,50),'fills'=>$fills,
        'wallets_truncated'=>count($wallets)>50,'orders_truncated'=>count($orders)>50,'review'=>$review,
        'paper_open'=>$control!==null && (int)$control['status']===1,'live'=>false,
    ];
}

function acts_paper_risk_indicator(int $used,int $cap): ?array
{
    if ($used<0 || $cap<1 || $cap>intdiv(PHP_INT_MAX,100)) { return null; }
    // At small caps as well, this is ceil(80% of the limit), with no floating-point boundary.
    $warningAt=$cap-intdiv($cap,5);
    $state=$used>=$cap ? 'limit' : ($used>=$warningAt ? 'near' : 'normal');
    $percent=$used>$cap ? '100%+' : intdiv($used*100,$cap).'%';
    return ['state'=>$state,'used'=>$used,'cap'=>$cap,'warning_at'=>$warningAt,
        'available'=>max(0,$cap-$used),'percent'=>$percent];
}

function acts_paper_risk_alerts(?array $scope): ?array
{
    if ($scope===null) { return null; }
    foreach (['exposure','daily_loss','exposure_cap','daily_cap','weekly_loss','weekly_cap','monthly_loss','monthly_cap'] as $key) {
        if (!isset($scope[$key]) || !is_int($scope[$key])) { return null; }
    }
    $exposure=acts_paper_risk_indicator($scope['exposure'],$scope['exposure_cap']);
    $daily=acts_paper_risk_indicator($scope['daily_loss'],$scope['daily_cap']);
    $weekly=acts_paper_risk_indicator($scope['weekly_loss'],$scope['weekly_cap']);
    $monthly=acts_paper_risk_indicator($scope['monthly_loss'],$scope['monthly_cap']);
    return $exposure!==null && $daily!==null && $weekly!==null && $monthly!==null ?
        ['exposure'=>$exposure,'daily'=>$daily,'weekly'=>$weekly,'monthly'=>$monthly] : null;
}
