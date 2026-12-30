<?php
declare(strict_types=1);
require_once __DIR__.'/priced_wallet_funding.php';
require_once __DIR__.'/../models/paper_equity_evidence.php';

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
function acts_funded_equity_verify($db,int $owner,string $quote,array $row,array $population): ?array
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
        $prefix=array_slice($data['fills'],0,$n);
        if (!hash_equals(acts_funded_equity_fill_digest($prefix),$sha)||
            !acts_priced_funding_replay(array_replace($data['wallet'],['cash_minor'=>$cash,'lots'=>$lots]),$prefix,$identity[3])) { return null; }
        if ($lots===0) { if ($price!==0||$fetched!==0) { return null; } }
        else {
            $bar=CandleHistory($db,$pair,'1m',$bucket-60000);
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

/* Caller owns consistent read/settlement transaction. Display a sampled
 * principal-adjusted peak ONLY when all recorded samples have valid evidence.
 * Still NOT a continuous or execution-authorizing baseline. */
function acts_funded_equity_report($db,int $owner,string $quote): array
{
    $result=static fn(string $state,int $samples=0,?int $capital=null,?int $peak=null):array=>[
        'state'=>$state,'verified_samples'=>$samples,'current_principal_minor'=>$capital,
        'adjusted_sampled_peak_minor'=>$peak,'guard_ready'=>false,'execution_allowed'=>false,'live'=>false];
    $population=acts_funded_equity_population($db,$owner,$quote);
    if ($population===null||acts_account_paper_risk($db,$owner,$quote)===null) { return $result('FUNDING_REVIEW_REQUIRED'); }
    if ($population===[]) { return $result('NO_ATTESTED_WALLETS'); }
    $rows=PaperEquityEvidences($db,$owner,$quote);
    if (count($rows)>2000) { return $result('EVIDENCE_LIMIT_REVIEW_REQUIRED'); }
    $total=(int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT COUNT(*) FROM app_paper_equity_snapshot WHERE user=? AND quote=?',[$owner,$quote]))[0];
    if ($total!==count($rows)) { return $result('LEGACY_OR_MISSING_EVIDENCE_REVIEW_REQUIRED'); }
    if ($rows===[]) { return $result('BASELINE_REQUIRED'); }
    $prev=[];$last=0;$gain=0;$n=0;$capital=0;foreach ($population as $data) { $capital+=$data['identity'][3]; }
    foreach ($rows as $row) {
        $sample=acts_funded_equity_verify($db,$owner,$quote,$row,$population);
        if ($sample===null||$sample['bucket']<=$last) { return $result('HISTORICAL_EVIDENCE_REVIEW_REQUIRED',$n); }
        foreach ($prev as $pair=>$prefix) {
            if (!isset($sample['prefixes'][$pair])||$sample['prefixes'][$pair]<$prefix) { return $result('HISTORICAL_EVIDENCE_REVIEW_REQUIRED',$n); }
        }
        $prev=$sample['prefixes'];$last=$sample['bucket'];$gain=max($gain,$sample['equity']-$sample['principal']);$n++;
    }
    if ($capital+$gain>1000000000000) { return $result('HISTORICAL_EVIDENCE_REVIEW_REQUIRED',$n); }
    return $result('RECORDED_SAMPLES_VERIFIED',$n,$capital,$capital+$gain);
}
