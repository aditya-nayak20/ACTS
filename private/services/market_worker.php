<?php
declare(strict_types=1);
require_once __DIR__ . '/market_data.php';
require_once __DIR__ . '/candle_history.php';
require_once __DIR__ . '/../models/market_worker.php';
require_once __DIR__ . '/../models/auto_feed_gate.php';

function acts_market_worker_pairs(string|false $setting): ?array
{
    $pairs=$setting===false ? [] : array_map('trim',explode(',',$setting));
    if (count($pairs)>4 || count($pairs)!==count(array_unique($pairs))) { return null; }
    foreach ($pairs as $p) { if (!acts_market_pair_valid($p)) { return null; } }
    return $pairs;
}

/* No implicit coin. The operator's explicit list supplements saved active plans,
 * open holdings and pending orders. Reject over-capacity instead of dropping markets. */
function acts_market_saved_pairs($db,?int $owner=null): ?array
{
    if ($owner!==null && $owner<1) { return null; }
    $scope=$owner===null ? '' : ' AND user=?';
    $params=$owner===null ? [] : [$owner,$owner,$owner];
    $result=mysqli_execute_query($db,"SELECT pair FROM (
        SELECT pair FROM app_auto_paper_plan WHERE status=1$scope
        UNION SELECT pair FROM app_priced_wallet WHERE status=1 AND lots>0$scope
        UNION SELECT pair FROM app_priced_order WHERE status=3 AND remaining_lots>0$scope
    ) AS configured ORDER BY pair LIMIT 5",$params);
    $pairs=array_column(mysqli_fetch_all($result,MYSQLI_ASSOC),'pair');
    if (count($pairs)>4) { return null; }
    foreach ($pairs as $pair) { if (!is_string($pair) || !acts_market_pair_valid($pair)) { return null; } }
    return $pairs;
}

function acts_market_worker_config($db,string|false $setting): ?array
{
    $explicit=acts_market_worker_pairs($setting);
    $saved=acts_market_saved_pairs($db);
    if ($explicit===null || $saved===null) { return null; }
    $pairs=array_values(array_unique(array_merge($explicit,$saved)));
    return $pairs===[] ? [] : acts_market_worker_pairs(implode(',',$pairs));
}

function acts_market_worker_clock(): int { return (int)floor(microtime(true)*1000); }

function acts_market_worker_lock($db): string
{
    $name=(string)mysqli_fetch_row(mysqli_query($db,'SELECT DATABASE()'))[0];
    return 'acts_market_sync_'.substr(hash('sha256',$name),0,40);
}

function acts_market_worker_close(mixed $v): ?string
{
    if (!is_string($v) || !preg_match('/\A(0|[1-9][0-9]{0,23})(?:\.([0-9]{1,12}))?\z/',$v,$m)) {
        return null;
    }
    $frac=rtrim($m[2]??'','0');
    return $frac==='' ? ($m[1]==='0' ? null : $m[1]) : $m[1].'.'.$frac;
}

function acts_market_worker_tick($db,array $pairs,?callable $fixture=null,?callable $fixtureClock=null): array
{
    if (PHP_SAPI!=='cli' || !in_array(getenv('ACTS_ENV'),['local','test'],true) ||
        (($fixture!==null || $fixtureClock!==null) && getenv('ACTS_ENV')!=='test') ||
        $pairs===[] || !array_is_list($pairs)) {
        return ['state'=>'invalid_configuration','synced'=>0,'failed'=>0];
    }
    foreach ($pairs as $pair) {
        if (!is_string($pair) || !acts_market_pair_valid($pair)) {
            return ['state'=>'invalid_configuration','synced'=>0,'failed'=>0];
        }
    }
    if (count($pairs)>4 || count($pairs)!==count(array_unique($pairs))) {
        return ['state'=>'invalid_configuration','synced'=>0,'failed'=>0];
    }
    $source=$fixture ?? 'acts_coindcx_public_get';
    $clock=$fixtureClock ?? 'acts_market_worker_clock';
    $lock=acts_market_worker_lock($db);
    $r=mysqli_execute_query($db,'SELECT GET_LOCK(?,0)',[$lock]);
    if ((int)mysqli_fetch_row($r)[0]!==1) { return ['state'=>'already_running','synced'=>0,'failed'=>0]; }
    $key='market_sync';
    $done=0; $bad=0; $started=false;
    try {
        WorkerStatusNew($db,['key'=>$key,'now'=>$clock(),'pairs'=>$pairs]);
        $started=true;
        $catalog=null;
        // One catalog request per run; each candle request is synchronized independently.
        $fetch=static function (string $kind,array $query) use ($source,&$catalog): array {
            if ($kind!=='markets') { return $source($kind,$query); }
            if ($catalog===false) { throw new RuntimeException('Market catalog unavailable.'); }
            if ($catalog===null) {
                try { $catalog=$source($kind,$query); }
                catch (Throwable $e) { $catalog=false; throw $e; }
            }
            return $catalog;
        };
        foreach ($pairs as $pair) {
            $error=null; $open=null; $close=null; $history=null;
            try {
                $market=acts_market_candles($pair,'1m',1,$fetch,$clock());
                $bar=$market['closed_candles'][0]??null;
                if ($market['data_state']!=='fresh') {
                    $error=$market['data_state']==='stale' ? 'STALE_CANDLE' : 'MISSING_CANDLE';
                } elseif (($close=acts_market_worker_close($bar['close']??null))===null) {
                    $error='UNSUPPORTED_PRICE';
                } else {
                    $open=$bar['open_time_ms'];
                    $history=acts_history_bar($pair,'1m',$bar,$market['fetched_at_ms']);
                    if ($history===null) { $error='INVALID_OHLC'; }
                }
            } catch (Throwable $e) {
                $error='MARKET_DATA_UNAVAILABLE';
            }
            $now=$clock();
            mysqli_begin_transaction($db);
            $prior=MarketSnapshot($db,$pair,true);
            if ($error===null && ($open+60000>$now || $now-$open-60000>120000)) {
                $error='STALE_OR_FUTURE_CANDLE';
            }
            if ($error===null && $prior!==null && $prior['candle_open_ms']!==null) {
                $last=(int)$prior['candle_open_ms'];
                if ($open<$last || ($open===$last && $close!==$prior['last_close'])) {
                    $error='CANDLE_CONFLICT';
                }
            }
            if ($error===null && acts_history_store($db,$history)==='conflict') { $error='CANDLE_HISTORY_CONFLICT'; }
            $streak=$error===null ? 0 : min(65535,(int)($prior['failure_streak']??0)+1);
            $warning=$streak>=3 ? ($prior['warning_since_ms']??$now) : null;
            $entry=['streak'=>$streak,'warning'=>$warning,'pair'=>$pair,'now'=>$now,'success'=>$error===null ? $now : null,
                'candle'=>$error===null ? $open : null,'close'=>$error===null ? $close : null,'error'=>$error];
            if ($prior===null) { MarketSnapshotNew($db,$entry); } else { MarketSnapshotUpdate($db,$entry); }
            if ($streak>=3) { AutoFeedGateNew($db,['pair'=>$pair,'now'=>$now]); }
            mysqli_commit($db);
            if ($error===null) { $done++; } else { $bad++; }
            WorkerStatusUpdate($db,['key'=>$key,'now'=>$now,'phase'=>'running','failed'=>$bad,'finished'=>null]);
        }
        $now=$clock();
        $phase=$bad===0 ? 'healthy' : ($done===0 ? 'failed' : 'degraded');
        WorkerStatusUpdate($db,['key'=>$key,'now'=>$now,'phase'=>$phase,'failed'=>$bad,'finished'=>$now]);
        return ['state'=>$phase,'synced'=>$done,'failed'=>$bad];
    } catch (Throwable $e) {
        try { mysqli_rollback($db); } catch (Throwable $ignored) { /* Lost connection. */ }
        if ($started) {
            try {
                $now=$clock();
                WorkerStatusUpdate($db,['key'=>$key,'now'=>$now,'phase'=>'failed',
                    'failed'=>count($pairs)-$done,'finished'=>$now]);
            } catch (Throwable $ignored) { /* A lost DB connection is visible via missing heartbeat. */ }
        }
        return ['state'=>'failed','synced'=>$done,'failed'=>count($pairs)-$done];
    } finally {
        try { mysqli_execute_query($db,'SELECT RELEASE_LOCK(?)',[$lock]); }
        catch (Throwable $ignored) { /* Closing the worker connection also releases its lock. */ }
    }
}

function acts_market_worker_health($db,?int $now=null): array
{
    $row=WorkerStatus($db,'market_sync');
    if ($row===null) { return ['state'=>'not_started','worker'=>null,'pairs'=>[]]; }
    $now??=acts_market_worker_clock();
    $age=$now-(int)$row['heartbeat_ms'];
    $configured=json_decode($row['pair_set']??'null',true,8);
    $useSet=is_array($configured) && array_is_list($configured) && $configured!==[] &&
        count($configured)<=4 && count(array_filter($configured,static fn($id):bool=>
            is_string($id) && acts_market_pair_valid($id)))===count($configured);
    $pairs=MarketSnapshots($db,$useSet ? ['pairs'=>$configured] : ['since'=>(int)$row['started_ms']]);
    $state=$age<0 || $age>180000 ? 'heartbeat_missing' : $row['phase'];
    foreach ($pairs as &$pair) {
        $open=(int)($pair['candle_open_ms']??0);
        $pair['current']=$pair['error_code']===null && $open>0 && $open+60000<=$now && $now-$open-60000<=120000;
    }
    unset($pair);
    if ($state==='healthy' && (count($pairs)!==(int)$row['pair_count'] || in_array(false,array_column($pairs,'current'),true))) {
        $state='quotes_outdated';
    }
    return ['state'=>$state,'worker'=>$row,'pairs'=>$pairs];
}
