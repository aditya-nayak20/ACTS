<?php
declare(strict_types=1);
require_once __DIR__.'/demo_protection_control.php';
require_once __DIR__.'/../models/demo_trailing_sample.php';
require_once __DIR__.'/../models/demo_trailing_head.php';

// Reconstruct exactly the past terminal history prefix from today's verified
// fill rows. Never re-read a current rule for historical cost/lot/peak.
function acts_demo_trailing_prefix(string $symbol,array $opening,array $rows,int $cutoff):?array
{
    $selected=[];$found=false;
    foreach($rows as $row){
        $id=(int)$row['id'];if($id>$cutoff){break;}
        $selected[]=$row;if($id===$cutoff){$found=true;break;}
    }
    if(!$found){return null;}
    $tracked=acts_demo_wallet_sell_inventory($symbol,$selected);
    $expected=acts_demo_wallet_expected($opening,$selected);
    if($tracked===null||$expected===null){return null;}
    $p=acts_demo_protection_lots($symbol,['state'=>'EXPECTED_BALANCES_VERIFIED','position_rows'=>$selected]+$tracked);
    if($p['state']!=='PROTECTION_LOTS_VERIFIED'){return null;}
    return ['lot'=>$p['lots'][0],'history_sha256'=>$tracked['history_sha256'],'expected'=>$expected];
}
function acts_demo_trailing_sample_chain($db,int $owner,string $provider,string $symbol,string $digest,array $lot,array $baseline,array $history):?array
{
    $buy=$lot['buy_order_id'];$rows=DemoTrailingSamples($db,$buy);$head=DemoTrailingHead($db,$buy);
    $opening=acts_demo_wallet_baseline_data($baseline,true);
    if($opening===null||count($rows)>500||($rows===[])!==($head===null)){return null;}
    $seq=0;$prev='';$first='';$peak='0';$lastTime=0;$lastId=0;$lastObs=0;$lastCutoff=0;
    foreach($rows as $row){
        $seq++;
        if((int)$row['user']!==$owner||(int)$row['by']!==$owner||(int)$row['status']!==1||$row['provider']!==$provider||
            $row['symbol']!==$symbol||$row['key_digest']!==$digest||(int)$row['buy_order_id']!==$buy||(int)$row['sequence_no']!==$seq||
            !hash_equals($row['evidence_sha256'],hash('sha256',$row['evidence_body']))){return null;}
        $x=json_decode($row['evidence_body'],true,32,JSON_THROW_ON_ERROR);
        if(($x['version']??null)!=='demo_trailing_sample_v1'||($x['owner']??null)!==$owner||($x['provider']??null)!==$provider||
            ($x['symbol']??null)!==$symbol||($x['key_digest']??null)!==$digest||($x['buy_order_id']??null)!==$buy||
            ($x['source_fill_sha256']??null)!==$lot['source_fill_sha256']||($x['frozen_rule']??null)!==$lot['frozen_rule']||
            ($x['opening_sha256']??null)!==$baseline['evidence_sha256']||($x['sequence']??null)!==$seq||($x['previous_sha256']??null)!==$prev||
            ($x['observation_id']??null)!==(int)$row['observation_id']||$x['observation_id']<=$lastObs||
            !is_int($x['recorded_ms']??null)||$x['recorded_ms']<$lastTime||$x['recorded_ms']>(int)floor(microtime(true)*1000)||
            !is_int($x['history_cutoff_order_id']??null)||$x['history_cutoff_order_id']<$lastCutoff){return null;}
        $prefix=acts_demo_trailing_prefix($symbol,$opening,$history['position_rows'],$x['history_cutoff_order_id']);
        if($prefix===null||$prefix['lot']['buy_order_id']!==$buy||$prefix['lot']['source_fill_sha256']!==$lot['source_fill_sha256']||
            $prefix['lot']['frozen_rule']!==$lot['frozen_rule']||($x['history_sha256']??null)!==$prefix['history_sha256']){return null;}
        $obs=DemoExitObservation($db,$owner,$x['observation_id']);
        $v=acts_demo_exit_observation_verify($obs,$owner,$provider,$symbol,$digest,$x['recorded_ms'],true);
        if($v===null||($x['observation_sha256']??null)!==$obs['evidence_sha256']){return null;}
        $o=json_decode($obs['evidence_body'],true,32,JSON_THROW_ON_ERROR);
        if($o['version']!=='demo_exit_observation_v3'||$o['lot']!==$prefix['lot']||
            $o['opening_sha256']!==$x['opening_sha256']||$o['history_sha256']!==$x['history_sha256']||
            acts_demo_wallet_compare($prefix['expected'],$o['balances'])!==[]||$o['book_ms']<=$lastTime){return null;}
        $price=acts_live_u(acts_demo_fill_units($v['limit_price']));
        if($price==='0'||($x['price_units']??null)!==$price){return null;}
        if(acts_live_cmp($price,$peak)>0){$peak=$price;}
        $threshold=acts_live_mul($peak,(string)(10000-$lot['frozen_rule']['trailing']['trailing_bps']));
        $state=acts_live_cmp(acts_live_mul($price,'10000'),$threshold)<=0?'TRAILING_THRESHOLD':'TRAILING_HOLD';
        if(($x['peak_price_units']??null)!==$peak||$row['peak_price_units']!==$peak||($x['threshold_scaled_units']??null)!==$threshold||
            ($x['decision']??null)!==$state){return null;}
        $prev=$row['evidence_sha256'];if($seq===1){$first=$prev;}
        $lastTime=$x['recorded_ms'];$lastId=(int)$row['id'];$lastObs=$x['observation_id'];$lastCutoff=$x['history_cutoff_order_id'];
    }
    if($head!==null&&((int)$head['user']!==$owner||(int)$head['by']!==$owner||(int)$head['status']!==1||
        $head['provider']!==$provider||$head['symbol']!==$symbol||$head['key_digest']!==$digest||
        (int)$head['buy_order_id']!==$buy||(int)$head['sample_count']!==$seq||
        $head['first_sha256']!==$first||$head['last_sha256']!==$prev||$head['peak_price_units']!==$peak)){return null;}
    return ['count'=>$seq,'first_sha256'=>$first,'last_sha256'=>$prev,'peak'=>$peak,'last_ms'=>$lastTime,'last_id'=>$lastId,'last_observation'=>$lastObs,'head'=>$head];
}

// DB-only preview/record. No submit, no reservation mutation, no effect on
// fixed SL/TP decision; only an observed sampled high-water, not a claim of
// continuous market monitoring or an invented historical peak.
function acts_demo_trailing_record_locked($db,array $session,string $provider,string $symbol,int $observation):array
{
    $deny=static fn(string $s):array=>['state'=>$s,'execution_allowed'=>false,'live'=>false,'sampled_only'=>true];
    if(!acts_demo_protection_admin_allowed($db,$session,$provider,$symbol)||$observation<1){return $deny('DISABLED_OR_DENIED');}
    $owner=$session['acts_user_id'];$name=(string)mysqli_fetch_row(mysqli_query($db,'SELECT DATABASE()'))[0];
    $lock='acts_demo_'.substr(hash('sha256',$name.':'.$provider),0,40);
    if((int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT IS_USED_LOCK(?)=CONNECTION_ID()',[$lock]))[0]!==1){return $deny('BUSY');}
    try{
        $scope=acts_demo_protection_scope($db,$provider);
        if($scope===null){return $deny('PROFILE_REVIEW_REQUIRED');}
        $digest=$scope['key_digest'];
        $pos=acts_demo_protection_positions($db,$session,$provider,$symbol);
        if($pos['state']!=='PROTECTION_LOTS_VERIFIED'){return $deny($pos['state']);}
        $lot=$pos['lots'][0];$buy=$lot['buy_order_id'];
        $rule=$lot['frozen_rule']['trailing']??null;
        if($rule===null||$rule['trailing_bps']===0){return $deny('TRAILING_NOT_FROZEN_OR_OFF');}
        $rules=acts_demo_trailing_rule_chain($db,$owner,$provider,$symbol);
        if($rules===null||($rules['events'][$rule['rule_id']]??null)!==$rule){return $deny('TRAILING_RULE_EVIDENCE_REVIEW_REQUIRED');}
        $base=DemoWalletBaseline($db,$owner,$provider,$digest);
        if($base===null){return $deny('OPENING_BASELINE_REQUIRED');}
        $history=acts_demo_wallet_history($db,$owner,$provider,$digest,$base,true,$symbol,true);
        if($history['state']!=='EXPECTED_BALANCES_VERIFIED'||$history['history_sha256']!==$pos['history_sha256']){
            return $deny('POSITION_EVIDENCE_REVIEW_REQUIRED');}
        $chain=acts_demo_trailing_sample_chain($db,$owner,$provider,$symbol,$digest,$lot,$base,$history);
        if($chain===null||$chain['count']>=500){return $deny('TRAILING_HISTORY_REVIEW_REQUIRED');}
        if($observation<=$chain['last_observation']){return $deny('OBSERVATION_ALREADY_USED_OR_OLD');}
        // Do not pretend a first observed value represents the full history
        // of a partially disposed lot. Missing earlier anchor needs review.
        if($chain['count']===0){
            $openingRow=null;foreach($history['position_rows'] as $h){if((int)$h['id']===$buy){$openingRow=$h;break;}}
            $e=$openingRow===null?null:acts_demo_pnl_check_record($openingRow);
            $qty=$e===null?null:acts_live_sub($e['quantity'],$e['fees'][substr($symbol,0,-4)]??'0');
            if($qty===null||acts_live_cmp($qty,acts_demo_fill_units($lot['open_quantity']))!==0){return $deny('PRIOR_UNOBSERVED_PARTIAL_LOT_REVIEW_REQUIRED');}
        }
        $row=DemoExitObservation($db,$owner,$observation);
        $now=(int)floor(microtime(true)*1000);$v=acts_demo_exit_observation_verify($row,$owner,$provider,$symbol,$digest,$now,true);
        if($v===null){return $deny('OBSERVATION_REVIEW_REQUIRED');}
        $o=json_decode($row['evidence_body'],true,32,JSON_THROW_ON_ERROR);
        if($o['version']!=='demo_exit_observation_v3'||$o['profile_id']!==$scope['profile_id']||
            $o['profile_revision']!==$scope['profile_revision']||$o['profile_seal_sha256']!==$scope['profile_seal_sha256']||
            $o['opening_sha256']!==$pos['opening_sha256']||$o['history_sha256']!==$pos['history_sha256']||
            $o['lot']!==$lot||$o['book_ms']<=$chain['last_ms']||acts_demo_wallet_compare($history['expected'],$o['balances'])!==[]){
            return $deny('OBSERVATION_POSITION_OR_GENERATION_REVIEW_REQUIRED');}
        $price=acts_live_u(acts_demo_fill_units($v['limit_price']));
        if($price==='0'){return $deny('OBSERVATION_REVIEW_REQUIRED');}
        $peak=acts_live_cmp($price,$chain['peak'])>0?$price:$chain['peak'];
        $threshold=acts_live_mul($peak,(string)(10000-$rule['trailing_bps']));
        $state=acts_live_cmp(acts_live_mul($price,'10000'),$threshold)<=0?'TRAILING_THRESHOLD':'TRAILING_HOLD';
        $seq=$chain['count']+1;$last=end($history['position_rows']);
        $recorded=(int)floor(microtime(true)*1000);
        if(acts_demo_protection_scope($db,$provider)!==$scope||
            acts_demo_exit_observation_verify($row,$owner,$provider,$symbol,$digest,$recorded,true)!==$v){return $deny('OBSERVATION_REVIEW_REQUIRED');}
        $body=json_encode(['version'=>'demo_trailing_sample_v1','owner'=>$owner,'provider'=>$provider,'symbol'=>$symbol,'key_digest'=>$digest,
            'buy_order_id'=>$buy,'source_fill_sha256'=>$lot['source_fill_sha256'],'frozen_rule'=>$lot['frozen_rule'],'opening_sha256'=>$pos['opening_sha256'],
            'history_sha256'=>$pos['history_sha256'],'history_cutoff_order_id'=>(int)$last['id'],'sequence'=>$seq,'previous_sha256'=>$chain['last_sha256'],
            'observation_id'=>$observation,'observation_sha256'=>$row['evidence_sha256'],'recorded_ms'=>$recorded,'price_units'=>$price,
            'peak_price_units'=>$peak,'threshold_scaled_units'=>$threshold,'decision'=>$state],JSON_THROW_ON_ERROR);
        $sha=hash('sha256',$body);
        $id=DemoTrailingSampleNew($db,$owner,$provider,$symbol,$digest,$buy,$seq,$observation,$peak,$body,$sha);
        $updated=$chain['head']===null?DemoTrailingHeadNew($db,$owner,$provider,$symbol,$digest,$buy,$sha,$peak):
            DemoTrailingHeadUpdate($db,$chain['head'],$sha,$peak);
        $verified=acts_demo_trailing_sample_chain($db,$owner,$provider,$symbol,$digest,$lot,$base,$history);
        if($id<1||!$updated||$verified===null||$verified['count']!==$seq||$verified['last_sha256']!==$sha||
            acts_demo_exit_observation_verify($row,$owner,$provider,$symbol,$digest,(int)floor(microtime(true)*1000),true)!==$v){
            return $deny('TRAILING_HISTORY_REVIEW_REQUIRED');}
        return $deny($state)+['sample_id'=>$id,'sample_count'=>$seq,'buy_order_id'=>$buy,'trailing_bps'=>$rule['trailing_bps'],
            'sampled_peak_price'=>acts_demo_fill_decimal($peak,8),'current_limit_price'=>$v['limit_price'],
            'threshold_price_exact'=>acts_demo_fill_decimal($threshold,12),'fixed_decision'=>$v['state']];
    }catch(Throwable $e){return $deny('TRAILING_HISTORY_REVIEW_REQUIRED');}
}


// Own the transaction for explicit standalone recording. The locked helper
// above is also used inside the existing fixture execution transaction;
// it never implicitly commits caller work.
function acts_demo_trailing_record($db,array $session,string $provider,string $symbol,int $observation):array
{
    $deny=static fn(string $s):array=>['state'=>$s,'execution_allowed'=>false,'live'=>false,'sampled_only'=>true];
    if(!acts_demo_protection_admin_allowed($db,$session,$provider,$symbol)||$observation<1){return $deny('DISABLED_OR_DENIED');}
    $name=(string)mysqli_fetch_row(mysqli_query($db,'SELECT DATABASE()'))[0];$lock='acts_demo_'.substr(hash('sha256',$name.':'.$provider),0,40);
    if((int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT GET_LOCK(?,0)',[$lock]))[0]!==1){return $deny('BUSY');}
    $transaction=false;
    try{
        mysqli_begin_transaction($db);$transaction=true;
        $r=acts_demo_trailing_record_locked($db,$session,$provider,$symbol,$observation);
        if(in_array($r['state'],['TRAILING_HOLD','TRAILING_THRESHOLD'],true)){mysqli_commit($db);$transaction=false;}
        return $r;
    }catch(Throwable $e){return $deny('TRAILING_HISTORY_REVIEW_REQUIRED');}
    finally{if($transaction){mysqli_rollback($db);}mysqli_execute_query($db,'SELECT RELEASE_LOCK(?)',[$lock]);}
}
