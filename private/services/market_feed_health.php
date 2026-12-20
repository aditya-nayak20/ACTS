<?php
declare(strict_types=1);
require_once __DIR__ . '/market_worker.php';
require_once __DIR__ . '/auto_feed_gate.php';

/* Read existing snapshots only. This is a feed check, not full paper-trade readiness. */
function acts_market_feed_report($db,array $expected,?int $now=null): array
{
    if (!array_is_list($expected) || $expected===[] ||
        array_filter($expected,static fn($pair): bool => !is_string($pair))!==[] ||
        acts_market_worker_pairs(implode(',',$expected))!==$expected) {
        throw new InvalidArgumentException('Invalid monitored pair list.');
    }
    $now??=acts_market_worker_clock();
    mysqli_query($db,'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    mysqli_begin_transaction($db,MYSQLI_TRANS_START_READ_ONLY | MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
    try {
        $worker=WorkerStatus($db,'market_sync');
        $phase=$worker['phase']??'not_started';
        $actual=json_decode($worker['pair_set']??'null',true,8);
        $setMatches=is_array($actual) && array_is_list($actual) && count($actual)===count($expected) &&
            (int)($worker['pair_count']??0)===count($expected) &&
            array_filter($actual,static fn($pair): bool => !is_string($pair))===[] &&
            count(array_unique($actual))===count($actual) && array_diff($expected,$actual)===[];
        $heartbeat=$worker===null ? null : $now-(int)$worker['heartbeat_ms'];
        $workerIssues=[];
        if ($worker===null) { $workerIssues[]='NOT_STARTED'; }
        else {
            if (!$setMatches) { $workerIssues[]='PAIR_CONFIGURATION_MISMATCH'; }
            if ($heartbeat<0 || $heartbeat>180000) { $workerIssues[]='HEARTBEAT_OUTDATED'; }
            if ($phase!=='healthy') { $workerIssues[]='LAST_RUN_NOT_HEALTHY'; }
        }
        $ready=$workerIssues===[];
        $rows=[];
        foreach ($expected as $pair) {
            $snapshot=MarketSnapshot($db,$pair);
            $candleAge=$snapshot===null || $snapshot['candle_open_ms']===null
                ? null : $now-((int)$snapshot['candle_open_ms']+60000);
            $errors=(int)($snapshot['failure_streak']??0);
            $fetchFailed=($snapshot['error_code']??null)!==null || $errors>0;
            $successAge=isset($snapshot['success_ms']) ? $now-(int)$snapshot['success_ms'] : null;
            $data=match(true) {
                $fetchFailed=>'SYNC_ERROR',
                $candleAge===null || $successAge===null=>'MISSING',
                $candleAge<0 || $candleAge>120000 || $successAge<0 || $successAge>180000=>'OUTDATED',
                default=>'FRESH',
            };
            $gate=acts_auto_feed_reason($db,$pair,$now);
            if ($data!=='FRESH' || $gate!==null) { $ready=false; }
            $rows[]=['pair'=>$pair,'data'=>$data,'candle_age_ms'=>$candleAge,'last_success_age_ms'=>$successAge,
                'consecutive_failures'=>$errors,'automatic_feed_block'=>$gate];
        }
        mysqli_commit($db);
        return ['state'=>$ready ? 'FEED_READY' : 'CHECK_REQUIRED','worker_phase'=>$phase,
            'heartbeat_age_ms'=>$heartbeat,'worker_issues'=>$workerIssues,'pairs'=>$rows,'live'=>false];
    } catch (Throwable $e) {
        mysqli_rollback($db);
        throw $e;
    }
}
