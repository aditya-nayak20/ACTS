<?php
declare(strict_types=1);
require_once __DIR__.'/demo_exit_observation.php';
require_once __DIR__.'/../models/demo_protection_control.php';
require_once __DIR__.'/../models/demo_protection_reservation.php';

function acts_demo_protection_scope($db,string $provider):?array
{
    $row=ApiProfile($db,$provider);
    if($row===null||(int)$row['status']!==1||(int)$row['id']<1||(int)$row['profile_revision']<1){return null;}
    $keys=acts_api_unseal($provider,$row['encrypted_credentials']);
    return ['key_digest'=>hash('sha256',$provider.':'.$keys['key']),'profile_id'=>(int)$row['id'],
        'profile_revision'=>(int)$row['profile_revision'],'profile_seal_sha256'=>hash('sha256',$row['encrypted_credentials'])];
}
function acts_demo_protection_control_chain($db,int $owner,string $provider,string $symbol,array $scope):?array
{
    $rows=DemoProtectionControls($db,$owner,$provider,$symbol,$scope);
    if(count($rows)>500){return null;}
    $seq=0;$prev='';$time=0;$latest=null;
    foreach($rows as $row){
        $seq++;
        if((int)$row['user']!==$owner||(int)$row['by']!==$owner||(int)$row['status']!==1||(int)$row['sequence_no']!==$seq||
            !is_string($row['evidence_body'])||!hash_equals($row['evidence_sha256'],hash('sha256',$row['evidence_body']))){return null;}
        try{$x=json_decode($row['evidence_body'],true,16,JSON_THROW_ON_ERROR);}catch(Throwable $e){return null;}
        if(($x['version']??null)!=='demo_protection_control_v1'||($x['owner']??null)!==$owner||($x['provider']??null)!==$provider||
            ($x['symbol']??null)!==$symbol||($x['scope']??null)!==$scope||($x['sequence']??null)!==$seq||
            ($x['previous_sha256']??null)!==$prev||($x['enabled']??null)!==(int)$row['enabled']||
            !in_array($x['enabled'],[0,1],true)||!is_int($x['event_ms']??null)||$x['event_ms']<$time||
            $x['event_ms']>(int)floor(microtime(true)*1000)||($x['authorization']??null)!==($x['enabled']===1?'ENABLE DEMO PROTECTION RESERVATIONS':'DISABLE DEMO PROTECTION RESERVATIONS')){return null;}
        $prev=$row['evidence_sha256'];$time=$x['event_ms'];$latest=$row+['event_ms'=>$time];
    }
    return ['latest'=>$latest,'sequence'=>$seq,'last_sha256'=>$prev,'last_ms'=>$time,'enabled'=>(int)($latest['enabled']??0)===1];
}
function acts_demo_protection_admin_allowed($db,array $session,string $provider,string $symbol):bool
{
    return PHP_SAPI==='cli'&&in_array(getenv('ACTS_ENV'),['local','test'],true)&&acts_api_source()==='database'&&
        is_int($session['acts_user_id']??null)&&$session['acts_user_id']>0&&acts_demo_provider($provider)&&acts_demo_symbol($symbol)&&
        acts_can($db,$session,'admin.status.view')&&acts_can($db,$session,'risk.control');
}
// DB-only control. ON grants permission to prepare reservations only, never
// to send an exchange order. Missing state/current generation is OFF.
function acts_demo_protection_control($db,array $session,string $provider,string $symbol,string $action,string $confirm=''):array
{
    $deny=static fn(string $state):array=>['state'=>$state,'execution_allowed'=>false,'live'=>false];
    if(!acts_demo_protection_admin_allowed($db,$session,$provider,$symbol)||!in_array($action,['show','on','off'],true)){return $deny('DISABLED_OR_DENIED');}
    if($action==='on'&&$confirm!=='ENABLE DEMO PROTECTION RESERVATIONS'){return $deny('CONFIRMATION_REQUIRED');}
    $owner=$session['acts_user_id'];$name=(string)mysqli_fetch_row(mysqli_query($db,'SELECT DATABASE()'))[0];
    $lock='acts_demo_'.substr(hash('sha256',$name.':'.$provider),0,40);
    if((int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT GET_LOCK(?,0)',[$lock]))[0]!==1){return $deny('BUSY');}
    try{
        $scope=acts_demo_protection_scope($db,$provider);
        if($scope===null){return $deny('PROFILE_DISABLED_PROTECTION_OFF');}
        if(!acts_demo_wallet_scope_exclusive($db,$owner,$provider,$scope['key_digest'])){return $deny('ACCOUNT_SCOPE_REVIEW_REQUIRED');}
        $chain=acts_demo_protection_control_chain($db,$owner,$provider,$symbol,$scope);
        if($chain===null){return $deny('CONTROL_EVIDENCE_REVIEW_REQUIRED');}
        if($action==='show'||($action==='on'&&$chain['enabled'])||($action==='off'&&!$chain['enabled'])){
            return $deny($chain['enabled']?'RESERVATIONS_ON':'RESERVATIONS_OFF');
        }
        if($action==='on'){
            $pos=acts_demo_protection_positions($db,$session,$provider,$symbol);
            if($pos['state']!=='PROTECTION_LOTS_VERIFIED'){return $deny('VERIFIED_PROTECTED_POSITION_REQUIRED');}
        }
        $enabled=$action==='on'?1:0;$at=(int)floor(microtime(true)*1000);
        if($at<$chain['last_ms']||$chain['sequence']>=500){return $deny('CONTROL_EVIDENCE_REVIEW_REQUIRED');}
        $seq=$chain['sequence']+1;
        $body=json_encode(['version'=>'demo_protection_control_v1','owner'=>$owner,'provider'=>$provider,'symbol'=>$symbol,'scope'=>$scope,
            'sequence'=>$seq,'previous_sha256'=>$chain['last_sha256'],'enabled'=>$enabled,'event_ms'=>$at,
            'authorization'=>$enabled?'ENABLE DEMO PROTECTION RESERVATIONS':'DISABLE DEMO PROTECTION RESERVATIONS'],JSON_THROW_ON_ERROR);
        $id=DemoProtectionControlNew($db,$owner,$provider,$symbol,$scope,$seq,$enabled,$body,hash('sha256',$body));
        $after=acts_demo_protection_control_chain($db,$owner,$provider,$symbol,$scope);
        return $id>0&&$after!==null&&(int)$after['latest']['id']===$id?
            $deny($enabled?'RESERVATIONS_ON':'RESERVATIONS_OFF'):$deny('CONTROL_EVIDENCE_REVIEW_REQUIRED');
    }catch(Throwable $e){return $deny('CONTROL_EVIDENCE_REVIEW_REQUIRED');}
    finally{mysqli_execute_query($db,'SELECT RELEASE_LOCK(?)',[$lock]);}
}
function acts_demo_protection_reservation_verified(array $row,int $owner,string $claim,string $body,string $sha):bool
{
    if((int)$row['user']!==$owner||(int)$row['by']!==$owner||(int)$row['status']!==1||$row['claim_sha256']!==$claim||
        !hash_equals($row['evidence_body'],$body)||!hash_equals($row['evidence_sha256'],$sha)||!hash_equals($sha,hash('sha256',$body))){return false;}
    try{$x=json_decode($body,true,16,JSON_THROW_ON_ERROR);}catch(Throwable $e){return false;}
    return in_array($x['version']??null,['demo_protection_reservation_v1','demo_protection_reservation_v2'],true)&&($x['state']??null)==='RESERVED_NOT_AUTHORIZED'&&
        ($x['owner']??null)===$owner&&($x['provider']??null)===$row['provider']&&($x['symbol']??null)===$row['symbol']&&
        ($x['scope']['key_digest']??null)===$row['key_digest']&&($x['observation_id']??null)===(int)$row['observation_id']&&
        ($x['control_id']??null)===(int)$row['control_id']&&($x['claim_sha256']??null)===$claim&&($x['client_id']??null)===$row['client_id'];
}
// Atomic single claim under provider lock. Reservation is NOT order journal,
// does not block independent manual risk-reducing SELL, and has no submit path.
function acts_demo_protection_reserve($db,array $session,string $provider,string $symbol,int $observation,bool $allowTrailing=false):array
{
    $deny=static fn(string $state):array=>['state'=>$state,'execution_allowed'=>false,'live'=>false];
    if(!acts_demo_protection_admin_allowed($db,$session,$provider,$symbol)||$observation<1){return $deny('DISABLED_OR_DENIED');}
    $owner=$session['acts_user_id'];$name=(string)mysqli_fetch_row(mysqli_query($db,'SELECT DATABASE()'))[0];
    $lock='acts_demo_'.substr(hash('sha256',$name.':'.$provider),0,40);
    if((int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT GET_LOCK(?,0)',[$lock]))[0]!==1){return $deny('BUSY');}
    $transaction=false;
    try{
        mysqli_begin_transaction($db);$transaction=true;
        $scope=acts_demo_protection_scope($db,$provider);
        if($scope===null){return $deny('PROFILE_DISABLED_PROTECTION_OFF');}
        $digest=$scope['key_digest'];
        if(!acts_demo_wallet_scope_exclusive($db,$owner,$provider,$digest)){return $deny('ACCOUNT_SCOPE_REVIEW_REQUIRED');}
        $chain=acts_demo_protection_control_chain($db,$owner,$provider,$symbol,$scope);
        if($chain===null){return $deny('CONTROL_EVIDENCE_REVIEW_REQUIRED');}
        if(!$chain['enabled']){return $deny('RESERVATIONS_OFF');}
        $control=$chain['latest'];
        $row=DemoExitObservation($db,$owner,$observation);
        $now=(int)floor(microtime(true)*1000);
        $v=acts_demo_exit_observation_verify($row,$owner,$provider,$symbol,$digest,$now,true);
        if($v===null){return $deny('OBSERVATION_REVIEW_REQUIRED');}
        $x=json_decode($row['evidence_body'],true,32,JSON_THROW_ON_ERROR);
        // V1/V2 remain readable, but reservation requires current revision-bound V3.
        if(($x['version']??null)!=='demo_exit_observation_v3'||($x['profile_id']??null)!==$scope['profile_id']||
            ($x['profile_revision']??null)!==$scope['profile_revision']||($x['profile_seal_sha256']??null)!==$scope['profile_seal_sha256']||
            ($x['account_ms']??0)<=(int)$control['event_ms']){return $deny('OBSERVATION_GENERATION_OR_CONTROL_REVIEW_REQUIRED');}
        $trailing=null;$trigger=$v['state'];
        if(!in_array($trigger,['STOP_LOSS_THRESHOLD','TAKE_PROFIT_THRESHOLD'],true)){
            // Explicit trailing path only, and fixed SL/TP always has priority.
            if(!$allowTrailing||$trigger!=='HOLD_THRESHOLD_NOT_REACHED'){return $deny('NO_PROTECTIVE_TRIGGER');}
            require_once __DIR__.'/demo_trailing_admission.php';
            $trailing=acts_demo_trailing_current_binding($db,$owner,$provider,$symbol,$digest,$row,$x,$v);
            if($trailing===null){return $deny('TRAILING_TRIGGER_REVIEW_REQUIRED');}
            $trigger='TRAILING_THRESHOLD';
        }
        $pos=acts_demo_protection_positions($db,$session,$provider,$symbol);
        if($pos['state']!=='PROTECTION_LOTS_VERIFIED'||$pos['opening_sha256']!==$x['opening_sha256']||
            $pos['history_sha256']!==$x['history_sha256']||$pos['lots'][0]!==$x['lot']){
            return $deny('POSITION_CHANGED_REVIEW_REQUIRED');
        }
        $b=DemoWalletBaseline($db,$owner,$provider,$digest);
        if($b===null){return $deny('OPENING_BASELINE_REQUIRED');}
        $h=acts_demo_wallet_history($db,$owner,$provider,$digest,$b,true,$symbol);
        if($h['state']!=='EXPECTED_BALANCES_VERIFIED'||$h['history_sha256']!==$x['history_sha256']||
            acts_demo_wallet_compare($h['expected'],$x['balances'])!==[]){return $deny('POSITION_CHANGED_REVIEW_REQUIRED');}
        $pending=(int)mysqli_fetch_row(mysqli_execute_query($db,"SELECT COUNT(*) FROM app_demo_exchange_order WHERE provider=? AND status=1 AND state<>'TERMINAL'",[$provider]))[0];
        if($pending!==0){return $deny('UNRESOLVED_DEMO_ORDER');}
        // Same oldest lot and unmodified history permit ONE claim, regardless
        // of observation count, trigger side, or profile re-enable/revision.
        $claim=hash('sha256',json_encode(['demo_protection_claim_v1',$owner,$provider,$symbol,$digest,$x['opening_sha256'],$x['history_sha256'],
            $x['lot']['buy_order_id'],$x['lot']['open_quantity'],$x['lot']['open_cost']],JSON_THROW_ON_ERROR));
        $existing=DemoProtectionReservation($db,$owner,$claim);
        if($existing!==null){return $deny('ALREADY_RESERVED_REVIEW_REQUIRED')+['reservation_id'=>(int)$existing['id']];}
        $client='acts-demo-'.substr($claim,0,24);
        if((int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT COUNT(*) FROM app_demo_exchange_order WHERE provider=? AND client_id=?',[$provider,$client]))[0]!==0){return $deny('CLIENT_ID_COLLISION_REVIEW_REQUIRED');}
        $created=(int)floor(microtime(true)*1000);
        if(acts_demo_protection_scope($db,$provider)!==$scope||
            acts_demo_exit_observation_verify(DemoExitObservation($db,$owner,$observation),$owner,$provider,$symbol,$digest,$created,true)!==$v){
            return $deny('OBSERVATION_REVIEW_REQUIRED');
        }
        if($trailing!==null&&!acts_demo_trailing_head_still_matches($db,$owner,$provider,$symbol,$digest,$x['lot']['buy_order_id'],$trailing)){
            return $deny('TRAILING_TRIGGER_REVIEW_REQUIRED');}
        $body=json_encode(['version'=>$trailing===null?'demo_protection_reservation_v1':'demo_protection_reservation_v2','state'=>'RESERVED_NOT_AUTHORIZED','owner'=>$owner,'provider'=>$provider,'symbol'=>$symbol,
            'scope'=>$scope,'observation_id'=>$observation,'observation_sha256'=>$row['evidence_sha256'],'control_id'=>(int)$control['id'],
            'control_sha256'=>$control['evidence_sha256'],'claim_sha256'=>$claim,'client_id'=>$client,'opening_sha256'=>$x['opening_sha256'],
            'history_sha256'=>$x['history_sha256'],'buy_order_id'=>$x['lot']['buy_order_id'],'quantity'=>$v['quantity'],'limit_price'=>$v['limit_price'],
            'trigger'=>$trigger,'reserved_ms'=>$created]+($trailing===null?[]:['fixed_trigger'=>$v['state'],'trailing'=>$trailing]),JSON_THROW_ON_ERROR);
        $sha=hash('sha256',$body);
        $id=DemoProtectionReservationNew($db,$owner,$provider,$symbol,$digest,$observation,(int)$control['id'],$claim,$client,$body,$sha);
        $saved=DemoProtectionReservation($db,$owner,$claim);
        if($id<1||$saved===null||(int)$saved['id']!==$id||!acts_demo_protection_reservation_verified($saved,$owner,$claim,$body,$sha)||
            acts_demo_exit_observation_verify($row,$owner,$provider,$symbol,$digest,(int)floor(microtime(true)*1000),true)===null||
            ($trailing!==null&&!acts_demo_trailing_head_still_matches($db,$owner,$provider,$symbol,$digest,$x['lot']['buy_order_id'],$trailing))){
            return $deny('RESERVATION_REVIEW_REQUIRED');
        }
        mysqli_commit($db);$transaction=false;
        return $deny('RESERVED_NOT_AUTHORIZED')+['reservation_id'=>$id,'client_id'=>$client,'quantity'=>$v['quantity'],'limit_price'=>$v['limit_price']];
    }catch(Throwable $e){return $deny('RESERVATION_REVIEW_REQUIRED');}
    finally{if($transaction){mysqli_rollback($db);}mysqli_execute_query($db,'SELECT RELEASE_LOCK(?)',[$lock]);}
}
