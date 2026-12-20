<?php
declare(strict_types=1);
require_once __DIR__ . '/priced_paper.php';
require_once __DIR__ . '/paper_reconcile.php';
require_once __DIR__ . '/../models/user.php';
require_once __DIR__ . '/rbac.php';

/* CLI may choose an owner; a web check can only use the authorized session owner. */
function acts_paper_wallet_health($db,int $owner,?array $session=null): array
{
    if ($session===null && PHP_SAPI!=='cli') { throw new InvalidArgumentException('Access denied.'); }
    mysqli_query($db,'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    mysqli_begin_transaction($db,MYSQLI_TRANS_START_READ_ONLY | MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
    try {
        if ($session!==null &&
            (($session['acts_user_id']??null)!==$owner || !acts_can($db,$session,'strategy.enable'))) {
            throw new InvalidArgumentException('Access denied.');
        }
        if (User($db,$owner)===null) {
            throw new InvalidArgumentException('No active demo account for that ID.');
        }
        $fixedWallet=PaperWallet($db,$owner);
        $fixedHistory=mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT
            EXISTS(SELECT 1 FROM app_paper_ledger WHERE user=?) OR
            EXISTS(SELECT 1 FROM app_paper_order WHERE user=?) AS found',[$owner,$owner]));
        $fixed=$fixedWallet!==null ? acts_paper_reconcile($db,$owner,$fixedWallet)
            : ['matched'=>null,'issues'=>(int)$fixedHistory['found']===1 ? ['MISSING_WALLET'] : []];
        $orphan=mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT EXISTS(
            SELECT 1 FROM app_priced_fill f WHERE f.user=? AND f.status=4 AND NOT EXISTS(
                SELECT 1 FROM app_priced_wallet w WHERE w.user=f.user AND w.pair=f.pair AND w.status=1)
            UNION ALL
            SELECT 1 FROM app_priced_order o WHERE o.user=? AND o.status<>100 AND NOT EXISTS(
                SELECT 1 FROM app_priced_wallet w WHERE w.user=o.user AND w.pair=o.pair AND w.status=1)
            ) AS found',[$owner,$owner]));
        $rows=PricedWallets($db,['owner'=>$owner,'summary'=>true]);
        $issues=[];
        if (count($rows)>50) { $issues[]='CHECK_LIMIT_EXCEEDED'; }
        if ((int)$orphan['found']===1) { $issues[]='PRICED_HISTORY_WITHOUT_WALLET'; }
        $review=$issues!==[] || $fixed['issues']!==[];
        $priced=[];
        foreach (array_slice($rows,0,50) as $wallet) {
            $policy=acts_priced_market_policy($wallet['pair']);
            $problems=$policy===null ? ['UNSUPPORTED_PAIR'] : acts_priced_wallet_snapshot_issues($wallet,$policy);
            if ($problems!==[]) { $review=true; }
            $priced[]=['pair'=>$policy===null ? null : $wallet['pair'],'issues'=>$problems];
        }
        mysqli_commit($db);
        $checked=count($priced)+($fixedWallet===null ? 0 : 1);
        return ['state'=>$review ? 'REVIEW_REQUIRED' : ($checked>0 ? 'MATCHED' : 'NO_WALLETS'),
            'wallets_checked'=>$checked,'fixed'=>$fixed,'priced'=>$priced,'issues'=>$issues,'live'=>false];
    } catch (Throwable $e) {
        mysqli_rollback($db);
        throw $e;
    }
}
