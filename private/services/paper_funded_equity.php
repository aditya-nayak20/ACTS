<?php
declare(strict_types=1);
require_once __DIR__.'/priced_wallet_funding.php';
require_once __DIR__.'/../models/paper_equity_evidence.php';
require_once __DIR__.'/paper_drawdown_bootstrap.php';
require_once __DIR__.'/paper_drawdown_checkpoint.php';

/* Called in the same owner-locked settlement transaction or a consistent
 * read snapshot. Fixed fixture wallets and unattested earlier priced wallets
 * cannot become verified principal for the new population evidence. */
function acts_funded_equity_population($db,int $owner,string $quote): ?array
{
    if ($owner<1||!in_array($quote,['INR','USDT'],true)||($quote==='INR'&&PaperWallet($db,$owner)!==null)) { return null; }
    $rows=PricedWalletFundings($db,['owner'=>$owner]);
    if (count($rows)>50) { return null; }
    $fills=mysqli_fetch_all(mysqli_execute_query($db,'SELECT id,user,pair,status,created_at,side,lots,close_micros,
        notional_minor,fee_minor,released_cost_minor FROM app_priced_fill WHERE user=? AND SUBSTRING_INDEX(pair,\'_\',-1)=? ORDER BY id LIMIT 5001',[$owner,$quote]),MYSQLI_ASSOC);
    if (count($fills)>5000) { return null; }
    $byPair=[];foreach ($fills as $f) { $byPair[$f['pair']][]=$f; }
    $out=[];
    foreach ($rows as $w) {
        if (!str_ends_with($w['pair'],'_'.$quote)) { continue; }
        $pair=$w['pair'];$history=$byPair[$pair]??[];
        $checked=acts_priced_funding_evidence($w,$history);
        if ($checked['state']!=='RECORDED_OPENING_RECONCILED') { return null; }
        $out[$pair]=['wallet'=>$w,'fills'=>$history,'identity'=>[(int)$w['wallet_id'],$pair,(int)$w['wallet_created_at'],$checked['opening_minor'],$w['receipt_sha256']]];
        unset($byPair[$pair]);
    }
    $orphan=mysqli_fetch_row(mysqli_execute_query($db,'SELECT EXISTS(SELECT 1 FROM app_priced_wallet_funding r
        WHERE r.user=? AND r.quote=? AND NOT EXISTS(SELECT 1 FROM app_priced_wallet w WHERE w.id=r.wallet_id
        AND w.user=r.user AND w.status=1 AND w.pair=r.pair))',[$owner,$quote]));
    if ($byPair!==[]||(int)($orphan[0]??1)!==0) { return null; }
    ksort($out,SORT_STRING);return $out;
}

/* Canonical fill prefix digest includes every field used by exact replay. */
function acts_funded_equity_fill_digest(array $fills): string
{
    $rows=[];foreach ($fills as $f) {
        $rows[]=[(int)$f['id'],(int)$f['user'],$f['pair'],(int)$f['status'],(int)$f['created_at'],$f['side'],
            (int)$f['lots'],(int)$f['close_micros'],(int)$f['notional_minor'],(int)$f['fee_minor'],(int)$f['released_cost_minor']];
    }
    return hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR));
}

/* Record the actual cash, lots, close and exact fill prefix for each wallet.
 * This does not attest that any earlier unrecorded equity point exists. */
function acts_funded_equity_build(int $owner,string $quote,array $scope,array $population,int $observed): ?array
{
    $members=[];$principal=0;$equity=0;$identities=[];
    if ($population===[]||count($population)!==(int)$scope['wallet_count']||
        array_keys($population)!==array_keys($scope['marks'])) { return null; }
    foreach ($population as $pair=>$data) {
        $w=$data['wallet'];$identity=$data['identity'];$mark=$scope['marks'][$pair];$fills=$data['fills'];
        if ((int)$w['cash_minor']!==$mark['cash']||(int)$w['lots']!==$mark['lots']||
            ($value=acts_paper_equity_value($mark['cash'],$mark['lots'],$mark['price']))===null) { return null; }
        $members[]=[$identity,$mark['cash'],$mark['lots'],$mark['price'],$mark['fetched'],count($fills),
            acts_funded_equity_fill_digest($fills)];
        $identities[]=$identity;$principal+=$identity[3];$equity+=$value;
    }
    if ($equity!==$scope['equity_minor']) { return null; }
    $json=json_encode([$observed,$members],JSON_THROW_ON_ERROR);
    if (strlen($json)>65535) { return null; }
    $pop=hash('sha256',json_encode($identities,JSON_THROW_ON_ERROR));
    $digest=hash('sha256',json_encode(['priced-equity-v1',$owner,$quote,$scope['bucket_ms'],$scope['wallet_set'],
        $scope['wallet_count'],$equity,$principal,$pop,$json],JSON_THROW_ON_ERROR));
    return ['bucket_ms'=>$scope['bucket_ms'],'principal_minor'=>$principal,'population_sha256'=>$pop,
        'members_json'=>$json,'evidence_sha256'=>$digest];
}

/* Compare every stored member against today's immutable receipt and historical
 * prefix, including exact historical mark evidence. No recent-window reset. */
function acts_funded_equity_verify($db,int $owner,string $quote,array $row,array $population,?array $marks=null,?array &$prefixCache=null): ?array
{
    $bucket=acts_priced_funding_int($row['bucket_ms']??null,1000000000000,PHP_INT_MAX);
    $principal=acts_priced_funding_int($row['principal_minor']??null,1,214748364750);
    $count=acts_priced_funding_int($row['wallet_count']??null,1,50);
    $eq=acts_priced_funding_int($row['equity_minor']??null,0,1000000000000);
    $json=$row['members_json']??null;
    if ($bucket===null||$bucket%60000!==0||$principal===null||$count===null||$eq===null||
        (int)$row['user']!==$owner||$row['quote']!==$quote||(int)$row['status']!==1||(int)$row['sample_status']!==1||
        !is_string($json)||strlen($json)>65535) { return null; }
    try { $decoded=json_decode($json,true,64,JSON_THROW_ON_ERROR); } catch(Throwable $e) { return null; }
    if (!is_array($decoded)||!array_is_list($decoded)||count($decoded)!==2||
        !is_int($decoded[0])||$decoded[0]<$bucket||$decoded[0]>=$bucket+60000||
        !is_array($decoded[1])||!array_is_list($decoded[1])||count($decoded[1])!==$count) { return null; }
    [$observed,$members]=$decoded;$ids=[];$seen=[];$prefixes=[];$total=0;$cashValue=0;
    foreach ($members as $m) {
        if (!is_array($m)||!array_is_list($m)||count($m)!==7||!is_array($m[0])||count($m[0])!==5||
            !is_string($m[0][1]??null)||isset($seen[$m[0][1]])||!isset($population[$m[0][1]])) { return null; }
        [$identity,$cash,$lots,$price,$fetched,$n,$sha]=$m;
        $pair=$identity[1];$data=$population[$pair];$seen[$pair]=true;
        if ($identity!==$data['identity']||!is_int($cash)||!is_int($lots)||!is_int($price)||!is_int($fetched)||
            !is_int($n)||$n<0||$n>count($data['fills'])||!is_string($sha)) { return null; }
        // Scope-local cache only: never persist or trust a cached historical
        // replay across transactions. Repeated identical prefixes occur in
        // almost every minute where no new fill settles.
        $cached=$prefixCache[$pair]??null;
        if ($cached!==null&&$cached['n']===$n) {
            if ($cached['cash']!==$cash||$cached['lots']!==$lots||!hash_equals($cached['sha'],$sha)) { return null; }
        } else {
            $prefix=array_slice($data['fills'],0,$n);
            if (!hash_equals(acts_funded_equity_fill_digest($prefix),$sha)||
                !acts_priced_funding_replay(array_replace($data['wallet'],['cash_minor'=>$cash,'lots'=>$lots]),$prefix,$identity[3])) { return null; }
            if ($prefixCache!==null) { $prefixCache[$pair]=['n'=>$n,'cash'=>$cash,'lots'=>$lots,'sha'=>$sha]; }
        }
        if ($lots===0) { if ($price!==0||$fetched!==0) { return null; } }
        else {
            $bar=$marks===null?CandleHistory($db,$pair,'1m',$bucket-60000):($marks[$pair][$bucket-60000]??null);
            if ($bar===null||$bar['source']!=='CoinDCX public'||(int)$bar['fetched_ms']!==$fetched||$fetched<$bucket||$fetched>$observed||
                acts_history_bar($pair,'1m',['open_time_ms'=>(int)$bar['open_time_ms'],'open'=>$bar['open_price'],
                    'high'=>$bar['high_price'],'low'=>$bar['low_price'],'close'=>$bar['close_price'],'volume'=>$bar['volume']],$fetched)===null||
                acts_paper_equity_price($bar['close_price'])!==$price) { return null; }
        }
        if (($val=acts_paper_equity_value($cash,$lots,$price))===null) { return null; }
        $total+=$identity[3];$cashValue+=$val;$ids[]=$identity;$prefixes[$pair]=$n;
    }
    $pairs=array_keys($seen);$sorted=$pairs;sort($sorted,SORT_STRING);
    if ($pairs!==$sorted||$total!==$principal||$cashValue!==$eq||
        !hash_equals(hash('sha256',implode('|',$pairs)),(string)$row['wallet_set'])||
        !hash_equals(hash('sha256',json_encode($ids,JSON_THROW_ON_ERROR)),(string)$row['population_sha256'])) { return null; }
    $digest=hash('sha256',json_encode(['priced-equity-v1',$owner,$quote,$bucket,$row['wallet_set'],$count,$eq,$principal,
        $row['population_sha256'],$json],JSON_THROW_ON_ERROR));
    return hash_equals($digest,(string)$row['evidence_sha256'])?['bucket'=>$bucket,'equity'=>$eq,'principal'=>$principal,'prefixes'=>$prefixes]:null;
}

/* One indexed history page can cover up to 100 minutes and 50 pairs.
 * Query exact minute keys, never a price-range approximation or latest value.
 * The page is internal to a single repeatable-read transaction. */
function acts_funded_equity_marks($db,array $page,array $population): array
{
    $wanted=[];
    foreach ($page as $row) {
        $bucket=acts_priced_funding_int($row['bucket_ms']??null,1000000000000,PHP_INT_MAX);
        if ($bucket===null||$bucket%60000!==0||!is_string($row['members_json']??null)||strlen($row['members_json'])>65535) { continue; }
        try { $decoded=json_decode($row['members_json'],true,64,JSON_THROW_ON_ERROR); } catch(Throwable $e) { continue; }
        $members=$decoded[1]??null;
        if (!is_array($members)||count($members)>50) { continue; }
        foreach ($members as $m) {
            if (!is_array($m)||!is_array($m[0]??null)||!is_string($m[0][1]??null)||!isset($population[$m[0][1]])||
                !is_int($m[2]??null)||$m[2]<1) { continue; }
            $wanted[$m[0][1]][$bucket-60000]=true;
        }
    }
    if ($wanted===[]) { return []; }
    // Bound memory and SQL arguments by the page size. One pair query per
    // page avoids thousands of one-candle round trips on active positions.
    $out=[];
    foreach ($wanted as $pair=>$stamps) {
        $keys=array_keys($stamps);$placeholders=implode(',',array_fill(0,count($keys),'?'));
        $params=array_merge([$pair],$keys);
        $rows=mysqli_fetch_all(mysqli_execute_query($db,"SELECT pair,candle_interval,open_time_ms,open_price,high_price,
            low_price,close_price,volume,fetched_ms,source FROM app_candle_history WHERE user=0 AND status=1
            AND pair=? AND candle_interval='1m' AND open_time_ms IN ($placeholders)",$params),MYSQLI_ASSOC);
        foreach ($rows as $bar) { $out[$pair][(int)$bar['open_time_ms']]=$bar; }
    }
    return $out;
}

/* A scope with no current wallets is NOT necessarily pristine. Any earlier
 * wallet, receipt, fill, order, preview or proof blocks empty bootstrap. */
function acts_funded_equity_empty_scope($db,int $owner,string $quote): string
{
    foreach (['app_priced_wallet','app_priced_fill','app_priced_order'] as $table) {
        $found=mysqli_fetch_row(mysqli_execute_query($db,"SELECT EXISTS(SELECT 1 FROM $table WHERE user=? AND SUBSTRING_INDEX(pair,'_',-1)=?)",[$owner,$quote]));
        if ((int)($found[0]??1)!==0) { return 'HISTORY_WITHOUT_ATTESTED_WALLETS_REVIEW_REQUIRED'; }
    }
    foreach (['app_priced_wallet_funding','app_paper_equity_snapshot','app_paper_equity_evidence','app_paper_drawdown_checkpoint'] as $table) {
        $found=mysqli_fetch_row(mysqli_execute_query($db,"SELECT EXISTS(SELECT 1 FROM $table WHERE user=? AND quote=?)",[$owner,$quote]));
        if ((int)($found[0]??1)!==0) { return 'HISTORY_WITHOUT_ATTESTED_WALLETS_REVIEW_REQUIRED'; }
    }
    if ($quote==='INR') {
        foreach (['app_paper_wallet','app_paper_order','app_paper_ledger'] as $table) {
            $found=mysqli_fetch_row(mysqli_execute_query($db,"SELECT EXISTS(SELECT 1 FROM $table WHERE user=?)",[$owner]));
            if ((int)($found[0]??1)!==0) { return 'HISTORY_WITHOUT_ATTESTED_WALLETS_REVIEW_REQUIRED'; }
        }
    }
    return 'PRISTINE_SCOPE_UNFUNDED';
}

/* Caller owns repeatable read/settlement transaction. Stream ALL recorded
 * samples through indexed keyset pages and retain the normalized high-water
 * gain, never a rolling horizon. Each page is bounded; the history is not.
 * Any interruption/invalid sample must leave the result unverified. */
function acts_funded_equity_report($db,int $owner,string $quote,?array &$trace=null): array
{
    if ($trace!==null) { $trace=[]; }
    $result=static fn(string $state,int $samples=0,?int $capital=null,?int $peak=null,string $baseline='REVIEW_REQUIRED',?int $checkpointCount=null):array=>[
        'state'=>$state,'verified_samples'=>$samples,'current_principal_minor'=>$capital,
        'adjusted_sampled_peak_minor'=>$peak,'baseline_state'=>$baseline,'checkpoint_verified_samples'=>$checkpointCount,'guard_ready'=>false,'execution_allowed'=>false,'live'=>false];
    $population=acts_funded_equity_population($db,$owner,$quote);
    if ($population===null||acts_account_paper_risk($db,$owner,$quote)===null) { return $result('FUNDING_REVIEW_REQUIRED'); }
    $bootstrap=acts_drawdown_bootstrap_current($db,$owner,$quote);
    $authorized=$bootstrap['state']==='PRISTINE_BOOTSTRAP_AUTHORIZED';
    $notAuthorized=$bootstrap['state']==='BOOTSTRAP_NOT_AUTHORIZED';
    $bootstrapSha=$authorized?$bootstrap['record']['approval_sha256']:null;
    $checkpoints=acts_drawdown_checkpoint_history($db,$owner,$quote,$bootstrapSha);
    if ($checkpoints===null) { return $result('CHECKPOINT_HISTORY_REVIEW_REQUIRED'); }
    $latestCheckpoint=$checkpoints['latest'];
    if ($population===[]&&$latestCheckpoint!==null) { return $result('CHECKPOINT_HISTORY_REVIEW_REQUIRED'); }
    if ($population===[]) {
        $state=acts_funded_equity_empty_scope($db,$owner,$quote);
        $baseline=$state!=='PRISTINE_SCOPE_UNFUNDED'?'REVIEW_REQUIRED':($authorized?'AUTHORIZED_PRISTINE_UNFUNDED':
            ($notAuthorized?'UNFUNDED_NO_BASELINE':$bootstrap['state']));
        return $result($state,0,null,null,$baseline);
    }
    $total=(int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT COUNT(*) FROM app_paper_equity_snapshot WHERE user=? AND quote=?',[$owner,$quote]))[0];
    $evidence=(int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT COUNT(*) FROM app_paper_equity_evidence WHERE user=? AND quote=?',[$owner,$quote]))[0];
    if ($latestCheckpoint!==null&&$total<$latestCheckpoint['verified_samples']) { return $result('CHECKPOINT_HISTORY_REVIEW_REQUIRED'); }
    if ($total!==$evidence) { return $result('LEGACY_OR_MISSING_EVIDENCE_REVIEW_REQUIRED'); }
    if ($total===0) { return $result('BASELINE_REQUIRED',0,null,null,$authorized?'AUTHORIZED_BASELINE_AWAITING_SAMPLES':($notAuthorized?'REVIEW_REQUIRED':$bootstrap['state'])); }
    $prev=[];$last=0;$gain=0;$n=0;$capital=0;$cached=[];$baseline=$authorized?'AUTHORIZED_PRISTINE_BASELINE_SAMPLED_ONLY':($notAuthorized?'FIRST_SAMPLE_NOT_AUTHORIZED_BOOTSTRAP':$bootstrap['state']);
    foreach ($population as $data) { $capital+=$data['identity'][3]; }
    // Only authorized pristine scopes may anchor a checkpoint. A prior audit
    // must match the same original proof prefix before any later gain is used.
    $chain=$authorized?acts_drawdown_proof_chain_seed($owner,$quote,$bootstrapSha):null;
    while ($n<$total) {
        $page=PaperEquityEvidences($db,$owner,$quote,$last,100);
        if ($page===[]) { return $result('HISTORICAL_EVIDENCE_REVIEW_REQUIRED',$n); }
        $marks=acts_funded_equity_marks($db,$page,$population);
        foreach ($page as $row) {
            $sample=acts_funded_equity_verify($db,$owner,$quote,$row,$population,$marks,$cached);
            if ($sample===null||$sample['bucket']<=$last||$n>=$total) { return $result('HISTORICAL_EVIDENCE_REVIEW_REQUIRED',$n); }
            foreach ($prev as $pair=>$prefix) {
                if (!isset($sample['prefixes'][$pair])||$sample['prefixes'][$pair]<$prefix) { return $result('HISTORICAL_EVIDENCE_REVIEW_REQUIRED',$n); }
            }
            if ($notAuthorized&&$n===0&&array_sum($sample['prefixes'])>0) { $baseline='FILLS_BEFORE_FIRST_SAMPLE_REVIEW_REQUIRED'; }
            $prev=$sample['prefixes'];$last=$sample['bucket'];$gain=max($gain,$sample['equity']-$sample['principal']);$n++;
            if ($chain!==null) {
                $chain=acts_drawdown_proof_chain_step($chain,$sample,$row['evidence_sha256']);
                $anchor=$checkpoints['anchors'][$n]??null;
                if ($anchor!==null&&($anchor['last_bucket_ms']!==$last||$anchor['peak_gain_minor']!==$gain||
                    !hash_equals($anchor['proof_chain_sha256'],$chain))) {
                    return $result('CHECKPOINT_HISTORY_REVIEW_REQUIRED',$n-1);
                }
            }
        }
    }
    if ($n!==$total||$capital+$gain>1000000000000) { return $result('HISTORICAL_EVIDENCE_REVIEW_REQUIRED',$n); }
    if ($trace!==null&&$authorized&&$chain!==null) {
        $trace=['verified_samples'=>$n,'last_bucket_ms'=>$last,'peak_gain_minor'=>$gain,'bootstrap_sha256'=>$bootstrapSha,
            'proof_chain_sha256'=>$chain,'latest_checkpoint'=>$latestCheckpoint];
    }
    return $result('RECORDED_SAMPLES_VERIFIED',$n,$capital,$capital+$gain,$baseline,$latestCheckpoint['verified_samples']??null);
}
