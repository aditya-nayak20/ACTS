<?php
declare(strict_types=1);
require_once __DIR__ . '/auto_paper.php';

function acts_auto_paper_batch_ids(array $ids): bool
{
    if (!array_is_list($ids) || count($ids)<1 || count($ids)>4) { return false; }
    $seen=[];
    foreach ($ids as $id) {
        if (!is_int($id) || $id<1 || isset($seen[$id])) { return false; }
        $seen[$id]=true;
    }
    return true;
}

/* One local, bounded, explicit pass; this does not install a schedule. */
function acts_auto_paper_batch($db,array $ids,?callable $fixture=null,?int $fixtureNow=null): array
{
    $summary=['state'=>'AUTO_DISABLED','requested'=>count($ids),'checked'=>0,'demo_fills'=>0,'plans'=>[],'live'=>false];
    if (PHP_SAPI!=='cli' || !in_array(getenv('ACTS_ENV'),['local','test'],true) ||
        (($fixture!==null || $fixtureNow!==null) && getenv('ACTS_ENV')!=='test')) {
        return $summary;
    }
    if (!acts_auto_paper_batch_ids($ids)) { throw new InvalidArgumentException('Specify one to four distinct plan IDs.'); }
    if (getenv('ACTS_ENABLE_PAPER_AUTOMATION')!=='1') { return $summary; }
    $dbName=(string)mysqli_fetch_row(mysqli_query($db,'SELECT DATABASE()'))[0];
    $lock='acts_auto_batch_'.substr(hash('sha256',$dbName),0,40);
    $row=mysqli_fetch_row(mysqli_execute_query($db,'SELECT GET_LOCK(?,0)',[$lock]));
    if ((int)($row[0]??0)!==1) {
        return array_replace($summary,['state'=>'BATCH_ALREADY_RUNNING']);
    }
    try {
        $summary['state']='COMPLETE';
        foreach ($ids as $id) {
            try {
                if ((int)(RiskControl($db,'paper_entries')['status']??0)!==1) {
                    $summary['state']='PAPER_PAUSED';
                    break;
                }
                // The existing tick rechecks approvals, feed, risk and permissions under its own locks.
                $out=acts_auto_paper_tick($db,$id,$fixture,$fixtureNow);
                // An idempotent replay returns filled=true for its existing fill, not a new one.
                $newFill=$out['filled'] && in_array($out['reason'],['PRICED_PAPER_FILL','PAPER_STOP_LOSS_FILL','PAPER_TAKE_PROFIT_FILL'],true);
                $summary['plans'][]=['plan_id'=>$id,'new_fill'=>$newFill,'reason'=>$out['reason'],
                    'status_warning'=>$out['status_warning']??null];
                $summary['checked']++;
                if ($newFill) { $summary['demo_fills']++; }
                if (in_array($out['reason'],['AUTO_DISABLED','PAPER_PAUSED'],true)) {
                    $summary['state']=$out['reason'];
                    break;
                }
            } catch (Throwable $e) {
                $summary['state']='CHECK_FAILED';
                $summary['uncertain_plan_id']=$id;
                break;
            }
        }
        return $summary;
    } finally {
        try { mysqli_execute_query($db,'SELECT RELEASE_LOCK(?)',[$lock]); }
        catch (Throwable $ignored) { /* Closing the connection releases its lock. */ }
    }
}
