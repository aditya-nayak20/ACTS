<?php
declare(strict_types=1);
require_once __DIR__ . '/priced_paper.php';
require_once __DIR__ . '/rbac.php';

/* A local operator's read-only inventory. No signal computation or order/journal write. */
function acts_auto_paper_dry_run($db,?int $now=null): array
{
    if (PHP_SAPI!=='cli' || !in_array(getenv('ACTS_ENV'),['local','test'],true) ||
        ($now!==null && getenv('ACTS_ENV')!=='test')) {
        throw new InvalidArgumentException('Dry run is only available in the local or test CLI.');
    }
    $now??=(int)floor(microtime(true)*1000);
    mysqli_query($db,'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    mysqli_begin_transaction($db,MYSQLI_TRANS_START_READ_ONLY | MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
    try {
        $rows=AutoPaperPlans($db,['operator_active'=>true]);
        $global=[];
        if (getenv('ACTS_ENABLE_PAPER_AUTOMATION')!=='1') { $global[]='AUTO_DISABLED'; }
        if ((int)(RiskControl($db,'paper_entries')['status']??0)!==1) { $global[]='PAPER_PAUSED'; }
        $limited=count($rows)>100;
        $eligible=0;
        $checked=[];
        foreach (array_slice($rows,0,100) as $row) {
            $owner=(int)$row['user']; $strategy=(int)$row['strategy_id']; $pair=$row['pair'];
            $policy=acts_priced_market_policy($pair);
            $blocks=$global;
            if (!acts_can($db,['acts_user_id'=>$owner],'strategy.enable')) { $blocks[]='AUTO_NOT_AUTHORIZED'; }
            if ($policy===null) { $blocks[]='AUTO_PAIR_INVALID'; }
            else {
                $match=mysqli_fetch_assoc(mysqli_execute_query($db,
                    "SELECT s.id FROM app_strategy s JOIN app_user_strategy us
                    ON us.strategy_id=s.id AND us.user=? AND us.status=1
                    WHERE s.id=? AND s.user=0 AND s.status=11 AND s.auto_paper_allowed=1
                    AND s.strategy_key=? AND s.quote_currency=? LIMIT 1",
                    [$owner,$strategy,$policy['strategy'],$policy['quote']]));
                if ($match===null) { $blocks[]='STRATEGY_UNAPPROVED_OR_DISABLED'; }
                $feed=acts_auto_feed_reason($db,$pair,$now);
                if ($feed!==null) { $blocks[]=$feed; }
            }
            if ($blocks===[]) { $eligible++; }
            $checked[]=['plan_id'=>(int)$row['id'],'pair'=>$policy===null ? null : $pair,
                'state'=>$blocks===[] ? 'ELIGIBLE_FOR_EVALUATION' : 'BLOCKED','blockers'=>$blocks];
        }
        mysqli_commit($db);
        $state=$rows===[] ? 'NO_ACTIVE_PLANS'
            : ($limited || $eligible!==count($checked) ? 'REVIEW_REQUIRED' : 'ELIGIBLE_FOR_EVALUATION');
        return ['mode'=>'dry_run','state'=>$state,'execution_allowed'=>false,'scan_truncated'=>$limited,
            'global_blockers'=>$global,'plans_checked'=>count($checked),'eligible_for_evaluation'=>$eligible,
            'plans'=>$checked,'live'=>false];
    } catch (Throwable $e) {
        mysqli_rollback($db);
        throw $e;
    }
}
