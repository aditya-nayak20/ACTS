<?php
declare(strict_types=1);
require_once __DIR__ . '/../models/paper.php';

/* Read-only invariant checks. Caller authorizes owner and supplies its wallet snapshot.
 * For writes run this under the same transaction and wallet lock as the simulated fill. */
function acts_paper_reconcile($db, int $owner, ?array $wallet): array
{
    if ($owner<1 || $wallet===null) {
        return ['matched'=>false,'issues'=>['WALLET_UNAVAILABLE']];
    }
    $totals=mysqli_fetch_assoc(mysqli_execute_query($db,"SELECT COUNT(*) ledger_count,
        COALESCE(SUM(cash_delta_minor),0) cash_sum,COALESCE(SUM(units_delta),0) units_sum,
        COALESCE(SUM(order_id IS NULL),0) funding_count,
        COALESCE(SUM(order_id IS NULL AND entry_key='demo_funding'
            AND cash_delta_minor=1000000 AND units_delta=0 AND status=4),0) valid_funding_count,
        COALESCE(SUM(status<>4),0) inactive_count
        FROM app_paper_ledger WHERE user=?",[$owner]));
    $orders=mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT COUNT(*) order_count,
        COALESCE(SUM(CASE WHEN created>=DATE(?) AND created<DATE(?) + INTERVAL 1 DAY
            THEN fee_minor ELSE 0 END),0) day_fee
        FROM app_paper_order WHERE user=?',[$wallet['fee_day'],$wallet['fee_day'],$owner]));
    $invalid=mysqli_fetch_assoc(mysqli_execute_query($db,"SELECT COUNT(*) invalid_count
        FROM app_paper_order o WHERE o.user=? AND
        (o.status<>4 OR o.side NOT IN ('buy','sell') OR o.units<1 OR o.units>100
          OR o.price_minor<>1000 OR o.fee_minor<>10 OR 1<>(
            SELECT COUNT(*) FROM app_paper_ledger e
            WHERE e.user=o.user AND e.order_id=o.id AND e.status=4 AND e.entry_key=o.request_key
              AND e.units_delta=CASE WHEN o.side='buy' THEN CAST(o.units AS SIGNED) ELSE -CAST(o.units AS SIGNED) END
              AND e.cash_delta_minor=CASE WHEN o.side='buy'
                THEN -(CAST(o.price_minor AS SIGNED)*CAST(o.units AS SIGNED)+CAST(o.fee_minor AS SIGNED))
                ELSE CAST(o.price_minor AS SIGNED)*CAST(o.units AS SIGNED)-CAST(o.fee_minor AS SIGNED) END
          ))",[$owner]));
    $issues=[];
    if ((int)$totals['funding_count']!==1 || (int)$totals['valid_funding_count']!==1) { $issues[]='FUNDING_MISMATCH'; }
    if ((int)$totals['inactive_count']!==0 ||
        (int)$totals['ledger_count']!==(int)$orders['order_count']+1 || (int)$invalid['invalid_count']!==0) {
        $issues[]='ORDER_LEDGER_MISMATCH';
    }
    if ((string)$totals['cash_sum']!==(string)$wallet['cash_minor']) { $issues[]='CASH_MISMATCH'; }
    if ((string)$totals['units_sum']!==(string)$wallet['demo_units']) { $issues[]='HOLDINGS_MISMATCH'; }
    if ((string)$orders['day_fee']!==(string)$wallet['daily_fees_minor']) { $issues[]='FEE_MISMATCH'; }
    return ['matched'=>$issues===[],'issues'=>$issues,'orders_checked'=>(int)$orders['order_count']];
}
