<?php
declare(strict_types=1);
require_once __DIR__.'/demo_protection_control.php';
require_once __DIR__.'/../models/demo_execution_control.php';
require_once __DIR__.'/../models/demo_protection_consumption.php';

function acts_demo_execution_control_chain($db,int $owner,string $provider,string $symbol,array $scope):?array
{
    $rows=DemoExecutionControls($db,$owner,$provider,$symbol,$scope);
    if(count($rows)>500){return null;}
    $seq=0;$prev='';$time=0;$latest=null;
    foreach($rows as $row){
        $seq++;
        if((int)$row['user']!==$owner||(int)$row['by']!==$owner||(int)$row['status']!==1||(int)$row['sequence_no']!==$seq||
            !is_string($row['evidence_body'])||!hash_equals($row['evidence_sha256'],hash('sha256',$row['evidence_body']))){return null;}
        try{$x=json_decode($row['evidence_body'],true,16,JSON_THROW_ON_ERROR);}catch(Throwable $e){return null;}
        if(($x['version']??null)!=='demo_execution_control_v1'||($x['owner']??null)!==$owner||($x['provider']??null)!==$provider||
            ($x['symbol']??null)!==$symbol||($x['scope']??null)!==$scope||($x['sequence']??null)!==$seq||
            ($x['previous_sha256']??null)!==$prev||($x['enabled']??null)!==(int)$row['enabled']||
            !in_array($x['enabled'],[0,1],true)||!is_int($x['event_ms']??null)||$x['event_ms']<$time||
            $x['event_ms']>(int)floor(microtime(true)*1000)||($x['authorization']??null)!==($x['enabled']===1?'ENABLE DEMO PROTECTION EXECUTION PREPARATION':'DISABLE DEMO PROTECTION EXECUTION PREPARATION')){return null;}
        $prev=$row['evidence_sha256'];$time=$x['event_ms'];$latest=$row+['event_ms'=>$time];
    }
    return ['latest'=>$latest,'sequence'=>$seq,'last_sha256'=>$prev,'last_ms'=>$time,'enabled'=>(int)($latest['enabled']??0)===1];
}

// Independent explicit consent, bound to the current reservation ON event.
// This increment only permits durable preparation, not submission.
function acts_demo_execution_control($db,array $session,string $provider,string $symbol,string $action,string $confirm=''):array
{
    $deny=static fn(string $state):array=>['state'=>$state,'execution_allowed'=>false,'live'=>false];
    if(!acts_demo_protection_admin_allowed($db,$session,$provider,$symbol)||!in_array($action,['show','on','off'],true)){return $deny('DISABLED_OR_DENIED');}
    if($action==='on'&&$confirm!=='ENABLE DEMO PROTECTION EXECUTION PREPARATION'){return $deny('CONFIRMATION_REQUIRED');}
    $owner=$session['acts_user_id'];$name=(string)mysqli_fetch_row(mysqli_query($db,'SELECT DATABASE()'))[0];
    $lock='acts_demo_'.substr(hash('sha256',$name.':'.$provider),0,40);
    if((int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT GET_LOCK(?,0)',[$lock]))[0]!==1){return $deny('BUSY');}
    try{
        $scope=acts_demo_protection_scope($db,$provider);
        if($scope===null){return $deny('PROFILE_DISABLED_PROTECTION_OFF');}
        if(!acts_demo_wallet_scope_exclusive($db,$owner,$provider,$scope['key_digest'])){return $deny('ACCOUNT_SCOPE_REVIEW_REQUIRED');}
        $reservationChain=acts_demo_protection_control_chain($db,$owner,$provider,$symbol,$scope);
        if($reservationChain===null){return $deny('CONTROL_EVIDENCE_REVIEW_REQUIRED');}
        if(!$reservationChain['enabled']){return $deny('EXECUTION_PREPARATION_OFF');}
        $scope+=['reservation_control_id'=>(int)$reservationChain['latest']['id'],
            'reservation_control_sha256'=>$reservationChain['latest']['evidence_sha256']];
        $chain=acts_demo_execution_control_chain($db,$owner,$provider,$symbol,$scope);
        if($chain===null){return $deny('CONTROL_EVIDENCE_REVIEW_REQUIRED');}
        if($action==='show'||($action==='on'&&$chain['enabled'])||($action==='off'&&!$chain['enabled'])){
            return $deny($chain['enabled']?'EXECUTION_PREPARATION_ON':'EXECUTION_PREPARATION_OFF');
        }
        if($action==='on'){
            $pos=acts_demo_protection_positions($db,$session,$provider,$symbol);
            if($pos['state']!=='PROTECTION_LOTS_VERIFIED'){return $deny('VERIFIED_PROTECTED_POSITION_REQUIRED');}
        }
        $enabled=$action==='on'?1:0;$at=(int)floor(microtime(true)*1000);
        if($at<$chain['last_ms']||$chain['sequence']>=500){return $deny('CONTROL_EVIDENCE_REVIEW_REQUIRED');}
        $seq=$chain['sequence']+1;
        $body=json_encode(['version'=>'demo_execution_control_v1','owner'=>$owner,'provider'=>$provider,'symbol'=>$symbol,'scope'=>$scope,
            'sequence'=>$seq,'previous_sha256'=>$chain['last_sha256'],'enabled'=>$enabled,'event_ms'=>$at,
            'authorization'=>$enabled?'ENABLE DEMO PROTECTION EXECUTION PREPARATION':'DISABLE DEMO PROTECTION EXECUTION PREPARATION'],JSON_THROW_ON_ERROR);
        $id=DemoExecutionControlNew($db,$owner,$provider,$symbol,$scope,$seq,$enabled,$body,hash('sha256',$body));
        $after=acts_demo_execution_control_chain($db,$owner,$provider,$symbol,$scope);
        return $id>0&&$after!==null&&(int)$after['latest']['id']===$id?
            $deny($enabled?'EXECUTION_PREPARATION_ON':'EXECUTION_PREPARATION_OFF'):$deny('CONTROL_EVIDENCE_REVIEW_REQUIRED');
    }catch(Throwable $e){return $deny('CONTROL_EVIDENCE_REVIEW_REQUIRED');}
    finally{mysqli_execute_query($db,'SELECT RELEASE_LOCK(?)',[$lock]);}
}

// Revalidate immutable reservation against historical observation at the
// original creation instant, not a newly reconstructed or guessed price.
function acts_demo_protection_reservation_read($db,int $owner,string $provider,string $symbol,int $reservation):?array
{
    $r=mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT * FROM app_demo_protection_reservation WHERE id=? AND user=? AND provider=? AND symbol=?',[$reservation,$owner,$provider,$symbol]))?:null;
    if($r===null||!acts_demo_protection_reservation_verified($r,$owner,$r['claim_sha256'],$r['evidence_body'],$r['evidence_sha256'])){return null;}
    try{$x=json_decode($r['evidence_body'],true,32,JSON_THROW_ON_ERROR);}catch(Throwable $e){return null;}
    $at=$x['reserved_ms']??null;
    if(!is_int($at)||$at<1000000000000||$at>(int)floor(microtime(true)*1000)){return null;}
    $original=DemoExitObservation($db,$owner,(int)$r['observation_id']);
    $v=acts_demo_exit_observation_verify($original,$owner,$provider,$symbol,$r['key_digest'],$at,true);
    if($v===null||$original['evidence_sha256']!==($x['observation_sha256']??null)){return null;}
    $o=json_decode($original['evidence_body'],true,32,JSON_THROW_ON_ERROR);
    $scope=$x['scope']??[];
    $claim=hash('sha256',json_encode(['demo_protection_claim_v1',$owner,$provider,$symbol,$r['key_digest'],$o['opening_sha256'],$o['history_sha256'],
        $o['lot']['buy_order_id'],$o['lot']['open_quantity'],$o['lot']['open_cost']],JSON_THROW_ON_ERROR));
    if($x['version']==='demo_protection_reservation_v2'){
        require_once __DIR__.'/demo_trailing_admission.php';
        $binding=$x['trailing']??null;
        if($x['trigger']!=='TRAILING_THRESHOLD'||($x['fixed_trigger']??null)!=='HOLD_THRESHOLD_NOT_REACHED'||
            !is_array($binding)||!is_int($binding['sequence']??null)||
            acts_demo_trailing_sample_binding($db,$owner,$provider,$symbol,$r['key_digest'],$original,$o,$v,$binding['sequence'])!==$binding||
            $binding['recorded_ms']>$at){return null;}
    }elseif($x['trigger']!==$v['state']||!in_array($v['state'],['STOP_LOSS_THRESHOLD','TAKE_PROFIT_THRESHOLD'],true)||isset($x['trailing'])){
        return null;
    }
    if(($o['version']??null)!=='demo_exit_observation_v3'||($scope['profile_id']??null)!==$o['profile_id']||
        ($scope['profile_revision']??null)!==$o['profile_revision']||($scope['profile_seal_sha256']??null)!==$o['profile_seal_sha256']||
        $x['opening_sha256']!==$o['opening_sha256']||$x['history_sha256']!==$o['history_sha256']||$x['buy_order_id']!==$o['lot']['buy_order_id']||
        $x['quantity']!==$v['quantity']||$x['limit_price']!==$v['limit_price']||$claim!==$r['claim_sha256']||
        $r['client_id']!=='acts-demo-'.substr($claim,0,24)){return null;}
    return ['row'=>$r,'body'=>$x,'original'=>$o];
}
function acts_demo_protection_consumption_verified(array $row,int $owner,int $reservation):bool
{
    if((int)$row['user']!==$owner||(int)$row['by']!==$owner||(int)$row['reservation_id']!==$reservation||(int)$row['status']!==1||
        !hash_equals($row['evidence_sha256'],hash('sha256',$row['evidence_body']))){return false;}
    try{$x=json_decode($row['evidence_body'],true,32,JSON_THROW_ON_ERROR);}catch(Throwable $e){return false;}
    return in_array($x['version']??null,['demo_protection_consumption_v1','demo_protection_consumption_v2'],true)&&($x['owner']??null)===$owner&&
        ($x['reservation_id']??null)===$reservation&&($x['state']??null)===$row['state']&&($x['client_id']??null)===$row['client_id']&&
        ($x['provider']??null)===$row['provider']&&($x['symbol']??null)===$row['symbol']&&($x['key_digest']??null)===$row['key_digest']&&
        ($x['observation_id']??null)===($row['observation_id']===null?null:(int)$row['observation_id'])&&
        ($x['execution_control_id']??null)===($row['execution_control_id']===null?null:(int)$row['execution_control_id'])&&
        ($x['submit_attempted']??null)===false;
}

// One durable terminal preparation result per reservation. No submit path,
// no exchange journal, no automatic expiry retry of an unchanged claim.
// Explicit abandon is permitted only if nothing has been consumed/journaled.
function acts_demo_protection_consume($db,array $session,string $provider,string $symbol,int $reservation,int $observation=0,string $abandon=''):array
{
    $deny=static fn(string $state):array=>['state'=>$state,'execution_allowed'=>false,'submit_attempted'=>false,'live'=>false];
    if(!acts_demo_protection_admin_allowed($db,$session,$provider,$symbol)||$reservation<1||
        ($observation<1&&$abandon!=='ABANDON UNATTEMPTED DEMO PROTECTION')||($observation>0&&$abandon!=='')){return $deny('DISABLED_OR_DENIED');}
    $owner=$session['acts_user_id'];$name=(string)mysqli_fetch_row(mysqli_query($db,'SELECT DATABASE()'))[0];
    $lock='acts_demo_'.substr(hash('sha256',$name.':'.$provider),0,40);
    if((int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT GET_LOCK(?,0)',[$lock]))[0]!==1){return $deny('BUSY');}
    $transaction=false;
    try{
        mysqli_begin_transaction($db);$transaction=true;
        $p=acts_demo_protection_reservation_read($db,$owner,$provider,$symbol,$reservation);
        if($p===null){return $deny('RESERVATION_REVIEW_REQUIRED');}
        $r=$p['row'];$x=$p['body'];
        $existing=DemoProtectionConsumption($db,$owner,$reservation);
        if($existing!==null){
            return $deny(acts_demo_protection_consumption_verified($existing,$owner,$reservation)?'ALREADY_CONSUMED_OR_ABANDONED_REVIEW_REQUIRED':'CONSUMPTION_EVIDENCE_REVIEW_REQUIRED');
        }
        if((int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT COUNT(*) FROM app_demo_exchange_order WHERE provider=? AND client_id=?',[$provider,$r['client_id']]))[0]!==0){
            return $deny('EXISTING_JOURNAL_STATUS_REVIEW_REQUIRED');
        }
        $now=(int)floor(microtime(true)*1000);$controlId=null;$controlSha=null;$orow=null;$v=null;$trailing=null;
        if($observation>0){
            // Cadence safety ceiling only. Fresh evidence itself has stricter
            // per-source limits (10/15s), never an old fallback.
            if($now-$x['reserved_ms']>60000){return $deny('RESERVATION_EXPIRED_REVIEW_REQUIRED');}
            $scope=acts_demo_protection_scope($db,$provider);
            if($scope===null||$scope!==$x['scope']){return $deny('PROFILE_GENERATION_REVIEW_REQUIRED');}
            if(!acts_demo_wallet_scope_exclusive($db,$owner,$provider,$r['key_digest'])){return $deny('ACCOUNT_SCOPE_REVIEW_REQUIRED');}
            $rc=acts_demo_protection_control_chain($db,$owner,$provider,$symbol,$scope);
            if($rc===null||!$rc['enabled']||(int)$rc['latest']['id']!==(int)$r['control_id']||$rc['latest']['evidence_sha256']!==$x['control_sha256']){
                return $deny('RESERVATION_CONTROL_CHANGED_REVIEW_REQUIRED');
            }
            $es=$scope+['reservation_control_id'=>(int)$r['control_id'],'reservation_control_sha256'=>$x['control_sha256']];
            $ec=acts_demo_execution_control_chain($db,$owner,$provider,$symbol,$es);
            if($ec===null){return $deny('EXECUTION_CONTROL_REVIEW_REQUIRED');}
            if(!$ec['enabled']){return $deny('EXECUTION_PREPARATION_OFF');}
            $controlId=(int)$ec['latest']['id'];$controlSha=$ec['latest']['evidence_sha256'];
            $orow=DemoExitObservation($db,$owner,$observation);
            $v=acts_demo_exit_observation_verify($orow,$owner,$provider,$symbol,$r['key_digest'],$now,true);
            if($v===null){return $deny('OBSERVATION_REVIEW_REQUIRED');}
            $o=json_decode($orow['evidence_body'],true,32,JSON_THROW_ON_ERROR);
            if($observation===(int)$r['observation_id']||($o['version']??null)!=='demo_exit_observation_v3'||
                $o['profile_id']!==$scope['profile_id']||$o['profile_revision']!==$scope['profile_revision']||
                $o['profile_seal_sha256']!==$scope['profile_seal_sha256']||$o['account_ms']<=max($x['reserved_ms'],$ec['last_ms'])){
                return $deny('FRESH_POST_CONSENT_OBSERVATION_REQUIRED');
            }
            if($x['trigger']==='TRAILING_THRESHOLD'){
                require_once __DIR__.'/demo_trailing_admission.php';
                $trailing=acts_demo_trailing_current_binding($db,$owner,$provider,$symbol,$r['key_digest'],$orow,$o,$v);
                if($trailing===null||!acts_demo_trailing_binding_continues($x['trailing'],$trailing)){
                    return $deny('TRAILING_TRIGGER_OR_PEAK_CHANGED_REVIEW_REQUIRED');}
            }
            if($o['opening_sha256']!==$x['opening_sha256']||$o['history_sha256']!==$x['history_sha256']||
                $o['lot']!==$p['original']['lot']||($trailing===null&&$v['state']!==$x['trigger'])||$v['quantity']!==$x['quantity']||$v['limit_price']!==$x['limit_price']){
                return $deny('TRIGGER_OR_CANDIDATE_CHANGED_REVIEW_REQUIRED');
            }
            $pos=acts_demo_protection_positions($db,$session,$provider,$symbol);
            $b=DemoWalletBaseline($db,$owner,$provider,$r['key_digest']);
            if($b===null||$pos['state']!=='PROTECTION_LOTS_VERIFIED'||$pos['opening_sha256']!==$x['opening_sha256']||
                $pos['history_sha256']!==$x['history_sha256']||$pos['lots'][0]!==$o['lot']){return $deny('POSITION_CHANGED_REVIEW_REQUIRED');}
            $h=acts_demo_wallet_history($db,$owner,$provider,$r['key_digest'],$b,true,$symbol);
            if($h['state']!=='EXPECTED_BALANCES_VERIFIED'||$h['history_sha256']!==$x['history_sha256']||
                acts_demo_wallet_compare($h['expected'],$o['balances'])!==[]){return $deny('POSITION_CHANGED_REVIEW_REQUIRED');}
            if((int)mysqli_fetch_row(mysqli_execute_query($db,"SELECT COUNT(*) FROM app_demo_exchange_order WHERE provider=? AND status=1 AND state<>'TERMINAL'",[$provider]))[0]!==0){
                return $deny('UNRESOLVED_DEMO_ORDER');
            }
            $now=(int)floor(microtime(true)*1000);
            if($now-$x['reserved_ms']>60000||acts_demo_protection_scope($db,$provider)!==$scope||
                acts_demo_exit_observation_verify(DemoExitObservation($db,$owner,$observation),$owner,$provider,$symbol,$r['key_digest'],$now,true)!==$v||
                ($trailing!==null&&!acts_demo_trailing_head_still_matches($db,$owner,$provider,$symbol,$r['key_digest'],$o['lot']['buy_order_id'],$trailing))){
                return $deny('OBSERVATION_OR_EXPIRY_REVIEW_REQUIRED');}
        }
        $state=$observation>0?'CONSUMED_NOT_SUBMITTED':'ABANDONED_NOT_SUBMITTED';
        $obs=$observation>0?$observation:null;
        $body=json_encode(['version'=>$trailing===null?'demo_protection_consumption_v1':'demo_protection_consumption_v2','owner'=>$owner,'provider'=>$provider,'symbol'=>$symbol,
            'key_digest'=>$r['key_digest'],'reservation_id'=>$reservation,'reservation_sha256'=>$r['evidence_sha256'],'scope'=>$x['scope'],
            'client_id'=>$r['client_id'],'state'=>$state,'observation_id'=>$obs,'observation_sha256'=>$orow['evidence_sha256']??null,
            'execution_control_id'=>$controlId,'execution_control_sha256'=>$controlSha,'quantity'=>$x['quantity'],'limit_price'=>$x['limit_price'],
            'trigger'=>$x['trigger'],'submit_attempted'=>false,'event_ms'=>$now,'authorization'=>$obs===null?$abandon:'PREPARE ONLY; NO ORDER SUBMISSION']+($trailing===null?[]:['fixed_trigger'=>$v['state'],'trailing'=>$trailing]),JSON_THROW_ON_ERROR);
        $sha=hash('sha256',$body);
        $id=DemoProtectionConsumptionNew($db,$owner,$provider,$symbol,$r['key_digest'],$reservation,$obs,$controlId,$state,$r['client_id'],$body,$sha);
        $saved=DemoProtectionConsumption($db,$owner,$reservation);
        if($id<1||$saved===null||(int)$saved['id']!==$id||$saved['evidence_sha256']!==$sha||!acts_demo_protection_consumption_verified($saved,$owner,$reservation)){
            return $deny('CONSUMPTION_EVIDENCE_REVIEW_REQUIRED');}
        if($obs!==null&&(acts_demo_exit_observation_verify($orow,$owner,$provider,$symbol,$r['key_digest'],(int)floor(microtime(true)*1000),true)!==$v||
            ($trailing!==null&&!acts_demo_trailing_head_still_matches($db,$owner,$provider,$symbol,$r['key_digest'],$x['buy_order_id'],$trailing)))){
            return $deny('OBSERVATION_REVIEW_REQUIRED');}
        mysqli_commit($db);$transaction=false;
        return $deny($state)+['consumption_id'=>$id,'reservation_id'=>$reservation,'client_id'=>$r['client_id']];
    }catch(Throwable $e){return $deny('CONSUMPTION_EVIDENCE_REVIEW_REQUIRED');}
    finally{if($transaction){mysqli_rollback($db);}mysqli_execute_query($db,'SELECT RELEASE_LOCK(?)',[$lock]);}
}
