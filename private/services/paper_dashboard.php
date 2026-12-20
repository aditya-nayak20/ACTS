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
        $reconciled=$cash===$policy['opening']+(int)$row['cash_delta'] && $lots===(int)$row['filled_lots'] &&
            $heldCash>=0 && $heldCash<=$cash && $heldLots>=0 && $heldLots<=$lots;
        $review=$review || !$reconciled;
        $groups[$policy['quote']][]=[
            'pair'=>$row['pair'],'verified'=>$reconciled,'cash'=>$cash,'lots'=>$lots,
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
