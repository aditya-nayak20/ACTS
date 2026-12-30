<?php
declare(strict_types=1);
require_once __DIR__.'/priced_paper.php';
require_once __DIR__.'/candle_history.php';
require_once __DIR__.'/../models/paper_equity_snapshot.php';
require_once __DIR__.'/paper_funded_equity.php';

function acts_paper_equity_value(int $cash,int $lots,int $price): ?int
{
    if ($cash<0||$cash>4294967295||$lots<0||$lots>10000000||$price<0||
        ($lots>0 && ($price===0||$price>intdiv(PHP_INT_MAX,$lots)))) { return null; }
    $value=$cash+intdiv($lots*$price,100000000);
    return $value<=1000000000000?$value:null;
}

// MySQL stores prices at scale 18; trim only insignificant fractional zeros.
function acts_paper_equity_price(mixed $raw): ?int
{
    $decimal=acts_history_decimal($raw);
    if ($decimal===null) { return null; }
    return acts_priced_micros(rtrim(rtrim($decimal,'0'),'.'));
}

// Caller owns a consistent DB snapshot and, for recording, the user identity lock.
function acts_paper_equity_scope($db,int $owner,string $quote,int $now): ?array
{
    if ($now<1000000000000||acts_account_paper_risk($db,$owner,$quote)===null) { return null; }
    $rows=PricedWallets($db,['owner'=>$owner,'summary'=>true]);
    if (count($rows)>50) { return null; }
    $scope=[];$marks=[];$equity=0;$bucket=intdiv($now,60000)*60000;
    foreach ($rows as $row) {
        $policy=acts_priced_market_policy($row['pair']);
        if ($policy===null) { return null; }
        if ($policy['quote']!==$quote) { continue; }
        if (acts_priced_wallet_snapshot_issues($row,$policy)!==[]) { return null; }
        $cash=(int)$row['cash_minor'];$lots=(int)$row['lots'];$price=0;$fetched=0;
        if ($lots>0) {
            $bar=CandleHistory($db,$row['pair'],'1m',$bucket-60000);
            if ($bar===null||$bar['source']!=='CoinDCX public'||(int)$bar['fetched_ms']<$bucket||
                (int)$bar['fetched_ms']>$now) { return null; }
            $checked=acts_history_bar($row['pair'],'1m',[
                'open_time_ms'=>(int)$bar['open_time_ms'],'open'=>$bar['open_price'],'high'=>$bar['high_price'],
                'low'=>$bar['low_price'],'close'=>$bar['close_price'],'volume'=>$bar['volume']],$now);
            if ($checked===null||($price=acts_paper_equity_price($checked['close']))===null) { return null; }
            $fetched=(int)$bar['fetched_ms'];
        }
        $value=acts_paper_equity_value($cash,$lots,$price);
        if ($value===null) { return null; }
        $scope[]=$row['pair'];$equity+=$value;$marks[$row['pair']]=['cash'=>$cash,'lots'=>$lots,'price'=>$price,'fetched'=>$fetched];
    }
    if ($quote==='INR' && ($fixed=PaperWallet($db,$owner))!==null) {
        if (!acts_paper_reconcile($db,$owner,$fixed)['matched']) { return null; }
        $cash=(int)$fixed['cash_minor'];$units=(int)$fixed['demo_units'];
        if ($cash<0||$cash>4294967295||$units<0||$units>10000000) { return null; }
        $scope[]='fixed-INR';$equity+=$cash+$units*1000;
    }
    if ($scope===[]||$equity>1000000000000||count(array_unique($scope))!==count($scope)) { return null; }
    sort($scope,SORT_STRING);
    return ['bucket_ms'=>$bucket,'wallet_set'=>hash('sha256',implode('|',$scope)),'wallet_count'=>count($scope),'equity_minor'=>$equity,'marks'=>$marks];
}

function acts_paper_capture_equity($db,array $session,string $quote,?int $fixtureNow=null): array
{
    $result=static fn(string $state):array=>['state'=>$state,'execution_allowed'=>false,'live'=>false];
    $owner=$session['acts_user_id']??null;
    if (!is_int($owner)||$owner<1||acts_paper_quote_policy($quote)===null||
        ($fixtureNow!==null&&(PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='test'))) { return $result('DENIED'); }
    mysqli_begin_transaction($db);
    try {
        // Same lock order as the existing paper trade path. No stop flag, order or wallet is changed.
        mysqli_fetch_assoc(mysqli_query($db,"SELECT status FROM app_risk_control WHERE user=0 AND control_key='paper_entries' FOR UPDATE"));
        if (!acts_paper_lock_identity($db,$owner)||!acts_can($db,$session,'strategy.enable')) {
            mysqli_rollback($db);return $result('DENIED');
        }
        $now=$fixtureNow??(int)floor(microtime(true)*1000);
        $scope=acts_paper_equity_scope($db,$owner,$quote,$now);
        if ($scope===null) { mysqli_rollback($db);return $result('REVIEW_REQUIRED'); }
        $latest=PaperEquitySnapshots($db,$owner,$quote)[0]??null;
        if ($latest!==null&&(int)$latest['bucket_ms']>$scope['bucket_ms']) { mysqli_rollback($db);return $result('REVIEW_REQUIRED'); }
        if (PaperEquitySnapshot($db,$owner,$quote,$scope['bucket_ms'])!==null) {
            mysqli_rollback($db);return $result('ALREADY_CAPTURED');
        }
        if (!PaperEquitySnapshotNew($db,$owner,$quote,$scope)) { throw new RuntimeException('Snapshot not saved.'); }
        // Record a stronger population receipt only where every priced wallet
        // has an attested opening and exact reconciled history. Never backfill
        // the old preview series or make the fixed fixture a funded baseline.
        $population=acts_funded_equity_population($db,$owner,$quote);
        if ($population!==null&&$population!==[]) {
            $proof=acts_funded_equity_build($owner,$quote,$scope,$population,$now);
            if ($proof===null||!PaperEquityEvidenceNew($db,$owner,$quote,$proof)) { throw new RuntimeException('Equity funding evidence unavailable.'); }
        }
        mysqli_commit($db);return $result('CAPTURED');
    } catch (Throwable $e) { mysqli_rollback($db);return $result('REVIEW_REQUIRED'); }
}

/* Descending samples. Compare only the contiguous latest wallet population.
 * A new independently funded wallet begins a separate series, not synthetic profit. */
function acts_paper_sampled_drawdown(array $rows,int $cap): array
{
    $out=['state'=>'INSUFFICIENT_EVIDENCE','samples'=>0,'current_bps'=>null,'max_bps'=>null,
        'limit_bps'=>$cap,'limit_reached'=>null,'truncated'=>false,'execution_allowed'=>false,'live'=>false];
    if ($cap<1||$cap>1000||count($rows)>1001||$rows===[]) { return $out; }
    $set=$rows[0]['wallet_set']??null;
    if (!is_string($set)||!preg_match('/\A[a-f0-9]{64}\z/',$set)) { return $out; }
    $values=[];$prior=null;$count=(int)($rows[0]['wallet_count']??0);
    if ($count<1||$count>51) { return $out; }
    foreach ($rows as $row) {
        if (($row['wallet_set']??null)!==$set) { break; }
        $v=filter_var($row['equity_minor']??null,FILTER_VALIDATE_INT);
        $stamp=filter_var($row['bucket_ms']??null,FILTER_VALIDATE_INT);
        if ($v===false||$v<0||$v>1000000000000||$stamp===false||$stamp<1000000000000||$stamp%60000!==0||
            (int)($row['wallet_count']??0)!==$count||($prior!==null&&$stamp>=$prior)) { return $out; }
        $prior=$stamp;$values[]=$v;
    }
    if (count($values)>1000) { $out['truncated']=true;array_pop($values); }
    $out['samples']=count($values);
    if (count($values)<2) { return $out; }
    $peak=0;$max=0;$current=null;
    foreach (array_reverse($values) as $value) {
        $peak=max($peak,$value);
        if ($peak>0) {
            // Ceiling, never understate a displayed threshold by rounding.
            $current=intdiv(($peak-$value)*10000+$peak-1,$peak);$max=max($max,$current);
        }
    }
    if ($current===null) { return $out; }
    $out['state']='SAMPLED_PREVIEW';$out['current_bps']=$current;$out['max_bps']=$max;
    $out['limit_reached']=$current>=$cap;
    return $out;
}
