<?php
declare(strict_types=1);
require_once __DIR__ . '/rbac.php';
require_once __DIR__ . '/market_data.php';
require_once __DIR__ . '/../models/auto_feed_gate.php';
require_once __DIR__ . '/../models/market_worker.php';

function acts_auto_feed_reason($db,string $pair,int $now,bool $lock=false,bool $ignorePause=false): ?string
{
    if (!acts_market_pair_valid($pair)) { return 'AUTO_FEED_UNVERIFIED'; }
    // Lock the latest feed snapshot before the latch, in the same order as the market worker.
    $snap=MarketSnapshot($db,$pair,$lock);
    $gate=AutoFeedGate($db,$pair,$lock);
    if (!$ignorePause && $gate!==null && (int)$gate['status']===0) { return 'AUTO_FEED_PAUSED'; }
    $worker=WorkerStatus($db,'market_sync',$lock);
    if ($snap===null || $worker===null || $snap['error_code']!==null ||
        (int)$snap['failure_streak']!==0 || $snap['success_ms']===null || $snap['candle_open_ms']===null ||
        $worker['phase']==='failed') {
        return 'AUTO_FEED_UNVERIFIED';
    }
    $pairs=json_decode($worker['pair_set']??'null',true,8);
    $success=(int)$snap['success_ms'];
    $heartbeat=(int)$worker['heartbeat_ms'];
    $closed=(int)$snap['candle_open_ms']+60000;
    if (!is_array($pairs) || !in_array($pair,$pairs,true) ||
        $success>$now || $heartbeat>$now || $closed>$now ||
        $now-$success>180000 || $now-$heartbeat>180000 || $now-$closed>120000) {
        return 'AUTO_FEED_UNVERIFIED';
    }
    return null;
}

function acts_auto_feed_resume($db,array $session,string $pair,string $confirmation,?int $fixtureNow=null): bool
{
    if ($confirmation!=='RESUME AUTO PAPER' || !acts_market_pair_valid($pair) ||
        ($fixtureNow!==null && (PHP_SAPI!=='cli' || getenv('ACTS_ENV')!=='test')) ||
        !acts_can($db,$session,'risk.control')) { return false; }
    $id=$session['acts_user_id'];
    $now=$fixtureNow??(int)floor(microtime(true)*1000);
    mysqli_begin_transaction($db);
    try {
        $actor=mysqli_fetch_assoc(mysqli_execute_query($db,"SELECT id FROM app_user
            WHERE id=? AND user=id AND role='admin' AND status=1 FOR UPDATE",[$id]));
        if ($actor===null || !acts_can($db,$session,'risk.control') ||
            acts_auto_feed_reason($db,$pair,$now,true,true)!==null ||
            !AutoFeedGateStat($db,$pair,1,$id,$now)) {
            mysqli_rollback($db); return false;
        }
        mysqli_commit($db);
        return true;
    } catch (Throwable $e) { mysqli_rollback($db); return false; }
}
