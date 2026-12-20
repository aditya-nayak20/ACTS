<?php
declare(strict_types=1);
require_once __DIR__ . '/market_feed_health.php';
require_once __DIR__ . '/auto_paper_batch.php';
require_once __DIR__ . '/../models/paper_cycle_run.php';

function acts_paper_cycle_lock($db): string
{
    $dbName=(string)mysqli_fetch_row(mysqli_query($db,'SELECT DATABASE()'))[0];
    return 'acts_paper_cycle_'.substr(hash('sha256',$dbName),0,40);
}

function acts_paper_cycle_acknowledge($db,int $id): bool
{
    if (PHP_SAPI!=='cli' || $id<1 || !in_array(getenv('ACTS_ENV'),['local','test'],true)) { return false; }
    $lock=acts_paper_cycle_lock($db);
    $held=mysqli_fetch_row(mysqli_execute_query($db,'SELECT GET_LOCK(?,0)',[$lock]));
    if ((int)($held[0]??0)!==1) { return false; }
    try {
        if ((int)(RiskControl($db,'paper_entries')['status']??1)!==0) { return false; }
        $run=PaperCycleRun($db,$id);
        if ($run===null || !in_array((int)$run['status'],[0,3],true)) { return false; }
        if ((int)$run['status']===3 &&
            !PaperCycleRunUpdate($db,['id'=>$id,'status'=>0,'outcome'=>'INTERRUPTED'])) { return false; }
        return PaperCycleRunStat($db,$id,6);
    } finally { mysqli_execute_query($db,'SELECT RELEASE_LOCK(?)',[$lock]); }
}

/* A scheduler-friendly single cycle. Empty plan list is market-sync only. */
function acts_paper_cycle($db,array $pairs,array $ids=[],?callable $fixture=null,?int $fixtureNow=null): array
{
    if (PHP_SAPI!=='cli' || !in_array(getenv('ACTS_ENV'),['local','test'],true) ||
        (($fixture!==null || $fixtureNow!==null) && getenv('ACTS_ENV')!=='test') ||
        !array_is_list($pairs) || $pairs===[] || array_filter($pairs,static fn($p)=>!is_string($p))!==[] ||
        acts_market_worker_pairs(implode(',',$pairs))!==$pairs ||
        ($ids!==[] && !acts_auto_paper_batch_ids($ids))) {
        throw new InvalidArgumentException('Invalid local paper cycle settings.');
    }
    $result=['state'=>'NOT_STARTED','sync'=>null,'feed'=>null,'batch'=>null,'live'=>false];
    $lock=acts_paper_cycle_lock($db);
    $held=mysqli_fetch_row(mysqli_execute_query($db,'SELECT GET_LOCK(?,0)',[$lock]));
    if ((int)($held[0]??0)!==1) { return array_replace($result,['state'=>'CYCLE_ALREADY_RUNNING']); }
    try {
        $pending=PaperCycleRuns($db,['unresolved'=>true]);
        if ($pending!==[]) {
            $id=(int)$pending[0]['id'];
            if ((int)$pending[0]['status']===3 &&
                !PaperCycleRunUpdate($db,['id'=>$id,'status'=>0,'outcome'=>'INTERRUPTED'])) {
                throw new RuntimeException('Could not mark interrupted cycle.');
            }
            return array_replace($result,['state'=>'RECOVERY_REQUIRED','recovery_id'=>$id]);
        }
        $runId=PaperCycleRunNew($db,['mode'=>$ids===[]?'sync':'paper']);
        if ($runId<1) { throw new RuntimeException('Could not record cycle start.'); }
        $finish=static function(array $out) use ($db,$runId): array {
            if (!PaperCycleRunUpdate($db,['id'=>$runId,'status'=>$out['state']==='CHECK_FAILED'?0:4,
                    'outcome'=>$out['state']])) { throw new RuntimeException('Cycle outcome could not be recorded.'); }
            return $out+['run_id'=>$runId];
        };
        $result['sync']=acts_market_worker_tick($db,$pairs,$fixture,
            $fixtureNow===null ? null : static fn():int=>$fixtureNow);
        if ($result['sync']['state']!=='healthy') {
            $result['state']='SYNC_BLOCKED'; return $finish($result);
        }
        $result['feed']=acts_market_feed_report($db,$pairs,$fixtureNow);
        if ($ids===[]) {
            $result['state']='SYNC_ONLY'; return $finish($result);
        }
        if ($result['feed']['state']!=='FEED_READY') {
            $result['state']='FEED_BLOCKED'; return $finish($result);
        }
        $result['batch']=acts_auto_paper_batch($db,$ids,$fixture,$fixtureNow);
        $result['state']=$result['batch']['state']==='COMPLETE'?'PAPER_CHECK_COMPLETE':$result['batch']['state'];
        return $finish($result);
    } finally {
        try { mysqli_execute_query($db,'SELECT RELEASE_LOCK(?)',[$lock]); }
        catch (Throwable $ignored) { /* Connection release also clears the lock. */ }
    }
}
