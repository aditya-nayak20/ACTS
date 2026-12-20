<?php
declare(strict_types=1);
require_once __DIR__ . '/market_feed_health.php';
require_once __DIR__ . '/auto_paper_batch.php';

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
    $dbName=(string)mysqli_fetch_row(mysqli_query($db,'SELECT DATABASE()'))[0];
    $lock='acts_paper_cycle_'.substr(hash('sha256',$dbName),0,40);
    $held=mysqli_fetch_row(mysqli_execute_query($db,'SELECT GET_LOCK(?,0)',[$lock]));
    if ((int)($held[0]??0)!==1) { return array_replace($result,['state'=>'CYCLE_ALREADY_RUNNING']); }
    try {
        $result['sync']=acts_market_worker_tick($db,$pairs,$fixture,
            $fixtureNow===null ? null : static fn():int=>$fixtureNow);
        if ($result['sync']['state']!=='healthy') {
            $result['state']='SYNC_BLOCKED'; return $result;
        }
        $result['feed']=acts_market_feed_report($db,$pairs,$fixtureNow);
        if ($ids===[]) {
            $result['state']='SYNC_ONLY'; return $result;
        }
        if ($result['feed']['state']!=='FEED_READY') {
            $result['state']='FEED_BLOCKED'; return $result;
        }
        $result['batch']=acts_auto_paper_batch($db,$ids,$fixture,$fixtureNow);
        $result['state']=$result['batch']['state']==='COMPLETE'?'PAPER_CHECK_COMPLETE':$result['batch']['state'];
        return $result;
    } finally {
        try { mysqli_execute_query($db,'SELECT RELEASE_LOCK(?)',[$lock]); }
        catch (Throwable $ignored) { /* Connection release also clears the lock. */ }
    }
}
