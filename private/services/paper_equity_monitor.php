<?php
declare(strict_types=1);
require_once __DIR__.'/paper_drawdown.php';

/* A local scheduled read/record pass. Never opens a wallet, trades, changes
 * risk settings or queries an exchange. The existing market worker supplies
 * verified closed candles; the snapshot service locks and reconciles wallets. */
function acts_paper_equity_monitor_quotes(array $wallets,bool $fixed): ?array
{
    if (count($wallets)>50) { return null; }
    $quotes=$fixed?['INR'=>true]:[];$seen=[];
    foreach ($wallets as $row) {
        $pair=$row['pair']??null;
        if (!is_string($pair)||isset($seen[$pair])||($policy=acts_priced_market_policy($pair))===null) { return null; }
        $seen[$pair]=true;
        $quotes[$policy['quote']]=true;
    }
    $out=array_keys($quotes);sort($out,SORT_STRING);return $out;
}

function acts_paper_equity_monitor($db,int $owner,?int $fixtureNow=null): array
{
    $report=['state'=>'DENIED','quotes'=>[],'execution_allowed'=>false,'live'=>false];
    if (PHP_SAPI!=='cli'||!in_array(getenv('ACTS_ENV'),['local','test'],true)||$owner<1||
        ($fixtureNow!==null&&getenv('ACTS_ENV')!=='test')) { return $report; }
    $session=['acts_user_id'=>$owner];
    if (!acts_can($db,$session,'strategy.enable')) { return $report; }
    $name=(string)(mysqli_fetch_row(mysqli_query($db,'SELECT DATABASE()'))[0]??'');
    $lock='acts_equity_'.substr(hash('sha256',$name.':'.$owner),0,40);
    if ((int)(mysqli_fetch_row(mysqli_execute_query($db,'SELECT GET_LOCK(?,0)',[$lock]))[0]??0)!==1) {
        return array_replace($report,['state'=>'MONITOR_ALREADY_RUNNING']);
    }
    try {
        // Only explicitly selected local owner; discovery uses that owner's DB wallets.
        $quotes=acts_paper_equity_monitor_quotes(
            PricedWallets($db,['owner'=>$owner,'summary'=>true]),PaperWallet($db,$owner)!==null);
        if ($quotes===null) { return array_replace($report,['state'=>'REVIEW_REQUIRED']); }
        if ($quotes===[]) { return array_replace($report,['state'=>'NO_WALLETS']); }
        $report['state']='RECORDED';
        foreach ($quotes as $quote) {
            $capture=acts_paper_capture_equity($db,$session,$quote,$fixtureNow)['state'];
            $entry=['quote'=>$quote,'capture'=>$capture,'sampled_state'=>'UNAVAILABLE',
                'latest_bucket_ms'=>null,'current_bps'=>null,'limit_reached'=>null];
            if (!in_array($capture,['CAPTURED','ALREADY_CAPTURED'],true)) {
                $report['state']='REVIEW_REQUIRED';$report['quotes'][]=$entry;continue;
            }
            // Report precisely the immutable recorded sample; never label missing evidence zero.
            mysqli_begin_transaction($db,MYSQLI_TRANS_START_READ_ONLY|MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
            try {
                if (!acts_can($db,$session,'strategy.enable')) { mysqli_rollback($db);return array_replace($report,['state'=>'DENIED','quotes'=>[]]); }
                $rows=PaperEquitySnapshots($db,$owner,$quote);
                $rule=acts_paper_rule_current($db,$owner,$quote);
                $r=acts_paper_sampled_drawdown($rows,$rule['max_drawdown_bps']??0);
                mysqli_commit($db);
            } catch (Throwable $e) { mysqli_rollback($db);throw $e; }
            $entry['sampled_state']=$r['state'];
            $entry['latest_bucket_ms']=isset($rows[0]['bucket_ms'])?(int)$rows[0]['bucket_ms']:null;
            $entry['current_bps']=$r['current_bps'];$entry['limit_reached']=$r['limit_reached'];
            if ($rule===null||$entry['latest_bucket_ms']===null||
                $r['state']!=='SAMPLED_PREVIEW'||$r['limit_reached']!==false) { $report['state']='REVIEW_REQUIRED'; }
            $report['quotes'][]=$entry;
        }
        return $report;
    } catch (Throwable $e) {
        return array_replace($report,['state'=>'REVIEW_REQUIRED']);
    } finally {
        try { mysqli_execute_query($db,'SELECT RELEASE_LOCK(?)',[$lock]); } catch (Throwable $ignored) {}
    }
}
