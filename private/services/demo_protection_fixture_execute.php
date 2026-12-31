<?php
declare(strict_types=1);
require_once __DIR__.'/demo_protection_consumption.php';
require_once __DIR__.'/../models/demo_protection_fixture_submit.php';

// This entry point is deliberately unavailable in local/production and
// never chooses HTTP transport. No scheduler, web route or CLI enables it.
function acts_demo_protection_fixture_execute($db,array $session,string $provider,string $symbol,int $reservation,string $confirm,callable $fixture):array
{
    $deny=static fn(string $state,?string $client=null,bool $attempted=false):array=>
        acts_demo_result($state,$attempted,$client)+['submit_attempted'=>$attempted,'fixture_only'=>true,'execution_allowed'=>false];
    if(getenv('ACTS_ENV')!=='test'||getenv('ACTS_DB_NAME')!=='acts_test'||mysqli_fetch_row(mysqli_query($db,'SELECT DATABASE()'))[0]!=='acts_test'||
        !acts_demo_protection_admin_allowed($db,$session,$provider,$symbol)||$reservation<1){return $deny('FIXTURE_ONLY_DISABLED');}
    // Separate, per-attempt exact consent, default OFF. Persist in the
    // immutable journal receipt before any fixture submit is attempted.
    if($confirm!=='EXECUTE ONE PROTECTIVE SELL FIXTURE'){return $deny('FIXTURE_CONFIRMATION_REQUIRED');}
    if(getenv('ACTS_ENABLE_DEMO_ORDERS')!=='1'||getenv('ACTS_ENABLE_DEMO_EXCHANGES')!=='1'){return $deny('DEMO_STOPPED');}
    $authorizedAt=(int)floor(microtime(true)*1000);
    $owner=$session['acts_user_id'];$lock='acts_demo_'.substr(hash('sha256','acts_test:'.$provider),0,40);
    if((int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT GET_LOCK(?,0)',[$lock]))[0]!==1){return $deny('BUSY');}
    $transaction=false;$attempted=false;$client=null;
    try{
        mysqli_begin_transaction($db);$transaction=true;
        $p=acts_demo_protection_reservation_read($db,$owner,$provider,$symbol,$reservation);
        if($p===null){return $deny('RESERVATION_REVIEW_REQUIRED');}
        $r=$p['row'];$x=$p['body'];$client=$r['client_id'];
        // Any durable journal means status/reconciliation only, even if
        // prior send was never attempted or its outcome is unknown.
        if((int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT COUNT(*) FROM app_demo_exchange_order WHERE provider=? AND client_id=?',[$provider,$client]))[0]!==0){
            return $deny('JOURNAL_EXISTS_STATUS_ONLY',$client);
        }
        $cons=DemoProtectionConsumption($db,$owner,$reservation);
        if($cons===null||$cons['state']!=='CONSUMED_NOT_SUBMITTED'||!acts_demo_protection_consumption_verified($cons,$owner,$reservation)){
            return $deny('CONSUMPTION_REVIEW_REQUIRED',$client);
        }
        $c=json_decode($cons['evidence_body'],true,32,JSON_THROW_ON_ERROR);
        if(($c['reservation_sha256']??null)!==$r['evidence_sha256']||($c['scope']??null)!==$x['scope']||
            $c['quantity']!==$x['quantity']||$c['limit_price']!==$x['limit_price']||$c['trigger']!==$x['trigger']||
            !is_int($c['event_ms']??null)||$c['event_ms']<$x['reserved_ms']||$c['event_ms']>$authorizedAt||
            $authorizedAt-$x['reserved_ms']>60000||$c['authorization']!=='PREPARE ONLY; NO ORDER SUBMISSION'){
            return $deny('CONSUMPTION_EXPIRED_OR_REVIEW_REQUIRED',$client);
        }
        if(DemoProtectionFixtureSubmit($db,$owner,(int)$cons['id'])!==null){return $deny('JOURNAL_EXISTS_STATUS_ONLY',$client);}
        $digest=$r['key_digest'];$scope=acts_demo_protection_scope($db,$provider);
        if($scope===null||$scope!==$x['scope']||!acts_demo_wallet_scope_exclusive($db,$owner,$provider,$digest)){return $deny('PROFILE_OR_OWNER_REVIEW_REQUIRED',$client);}
        $rc=acts_demo_protection_control_chain($db,$owner,$provider,$symbol,$scope);
        if($rc===null||!$rc['enabled']||(int)$rc['latest']['id']!==(int)$r['control_id']||$rc['latest']['evidence_sha256']!==$x['control_sha256']){
            return $deny('RESERVATION_CONTROL_CHANGED_REVIEW_REQUIRED',$client);}
        $es=$scope+['reservation_control_id'=>(int)$r['control_id'],'reservation_control_sha256'=>$x['control_sha256']];
        $ec=acts_demo_execution_control_chain($db,$owner,$provider,$symbol,$es);
        if($ec===null||!$ec['enabled']||(int)$ec['latest']['id']!==(int)$cons['execution_control_id']||$ec['latest']['evidence_sha256']!==$c['execution_control_sha256']){
            return $deny('EXECUTION_PREPARATION_CHANGED_REVIEW_REQUIRED',$client);}
        $observed=DemoExitObservation($db,$owner,(int)$cons['observation_id']);
        $old=acts_demo_exit_observation_verify($observed,$owner,$provider,$symbol,$digest,$c['event_ms'],true);
        if($old===null||$observed['evidence_sha256']!==$c['observation_sha256']||$old['quantity']!==$x['quantity']||
            $old['limit_price']!==$x['limit_price']||($x['trigger']!=='TRAILING_THRESHOLD'&&$old['state']!==$x['trigger'])){return $deny('CONSUMPTION_OBSERVATION_REVIEW_REQUIRED',$client);}
        $oldBody=json_decode($observed['evidence_body'],true,32,JSON_THROW_ON_ERROR);
        $trailing=null;
        if($x['trigger']==='TRAILING_THRESHOLD'){
            require_once __DIR__.'/demo_trailing_admission.php';
            if($c['version']!=='demo_protection_consumption_v2'||($c['fixed_trigger']??null)!=='HOLD_THRESHOLD_NOT_REACHED'||
                !is_array($c['trailing']??null)||!is_int($c['trailing']['sequence']??null)||
                acts_demo_trailing_sample_binding($db,$owner,$provider,$symbol,$digest,$observed,$oldBody,$old,$c['trailing']['sequence'])!==$c['trailing']||
                !acts_demo_trailing_binding_continues($x['trailing'],$c['trailing'])||$c['trailing']['recorded_ms']>$c['event_ms']){
                return $deny('CONSUMPTION_TRAILING_REVIEW_REQUIRED',$client);}
        }
        if($oldBody['version']!=='demo_exit_observation_v3'||$oldBody['profile_id']!==$scope['profile_id']||
            $oldBody['profile_revision']!==$scope['profile_revision']||$oldBody['profile_seal_sha256']!==$scope['profile_seal_sha256']||
            $oldBody['opening_sha256']!==$x['opening_sha256']||$oldBody['history_sha256']!==$x['history_sha256']||
            $oldBody['lot']!==$p['original']['lot']||$oldBody['account_ms']<=max($x['reserved_ms'],$ec['last_ms'])){
            return $deny('CONSUMPTION_OBSERVATION_REVIEW_REQUIRED',$client);}
        $pending=static fn():int=>(int)mysqli_fetch_row(mysqli_execute_query($db,"SELECT COUNT(*) FROM app_demo_exchange_order WHERE provider=? AND status=1 AND state<>'TERMINAL'",[$provider]))[0];
        if($pending()!==0){return $deny('UNRESOLVED_DEMO_ORDER',$client);}
        // Fresh fixture-only account, metadata, fee, band and book under the
        // same provider lock. Never reuse the consumed observation.
        $fresh=acts_demo_exit_observe($db,$session,$provider,$symbol,$fixture);
        if(!isset($fresh['observation_id'])){return $deny('FRESH_EXIT_OBSERVATION_REQUIRED',$client);}
        $obs=DemoExitObservation($db,$owner,$fresh['observation_id']);$now=(int)floor(microtime(true)*1000);
        $v=acts_demo_exit_observation_verify($obs,$owner,$provider,$symbol,$digest,$now,true);
        if($v===null){return $deny('FRESH_EXIT_EVIDENCE_REVIEW_REQUIRED',$client);}
        $o=json_decode($obs['evidence_body'],true,32,JSON_THROW_ON_ERROR);
        if($fresh['observation_id']===(int)$cons['observation_id']||$o['version']!=='demo_exit_observation_v3'||
            $o['profile_id']!==$scope['profile_id']||$o['profile_revision']!==$scope['profile_revision']||
            $o['profile_seal_sha256']!==$scope['profile_seal_sha256']||$o['account_ms']<$authorizedAt||$o['account_ms']<=$c['event_ms']||
            $o['opening_sha256']!==$x['opening_sha256']||$o['history_sha256']!==$x['history_sha256']||$o['lot']!==$p['original']['lot']||
            ($x['trigger']!=='TRAILING_THRESHOLD'&&$v['state']!==$x['trigger'])||$v['quantity']!==$x['quantity']||$v['limit_price']!==$x['limit_price']){
            return $deny('FRESH_TRIGGER_OR_CANDIDATE_CHANGED',$client);}
        if($x['trigger']==='TRAILING_THRESHOLD'){
            // Preserve fixed SL/TP priority; never redirect an already
            // reserved trailing claim to a changed reason/price.
            if($v['state']!=='HOLD_THRESHOLD_NOT_REACHED'){return $deny('FRESH_TRIGGER_OR_CANDIDATE_CHANGED',$client);}
            $sample=acts_demo_trailing_record_locked($db,$session,$provider,$symbol,(int)$obs['id']);
            if($sample['state']!=='TRAILING_THRESHOLD'){return $deny('FRESH_TRAILING_TRIGGER_REVIEW_REQUIRED',$client);}
            $trailing=acts_demo_trailing_current_binding($db,$owner,$provider,$symbol,$digest,$obs,$o,$v);
            if($trailing===null||!acts_demo_trailing_binding_continues($c['trailing'],$trailing)){
                return $deny('FRESH_TRAILING_TRIGGER_OR_PEAK_CHANGED',$client);}
        }
        $pos=acts_demo_protection_positions($db,$session,$provider,$symbol);
        $base=DemoWalletBaseline($db,$owner,$provider,$digest);
        if($base===null||$pos['state']!=='PROTECTION_LOTS_VERIFIED'||$pos['opening_sha256']!==$x['opening_sha256']||
            $pos['history_sha256']!==$x['history_sha256']||$pos['lots'][0]!==$o['lot']){
            return $deny('POSITION_CHANGED_REVIEW_REQUIRED',$client);}
        $history=acts_demo_wallet_history($db,$owner,$provider,$digest,$base,true,$symbol);
        $intent=['client_id'=>$client,'symbol'=>$symbol,'side'=>'sell','quantity'=>$v['quantity'],'limit_price'=>$v['limit_price']];
        if($history['state']!=='EXPECTED_BALANCES_VERIFIED'||$history['history_sha256']!==$x['history_sha256']||
            ($sell=acts_demo_sell_receipt($owner,$provider,$digest,$intent,$base,$history,$o['balances'],$o['account_ms']))===null){
            return $deny('SELL_INVENTORY_REVIEW_REQUIRED',$client);}
        $keys=acts_api_credentials($provider);
        if($keys===null||hash('sha256',$provider.':'.$keys['key'])!==$digest){return $deny('PROFILE_OR_OWNER_REVIEW_REQUIRED',$client);}
        // Final pre-journal recheck before any possibility of submission.
        $recheck=static function()use($db,$owner,$provider,$symbol,$digest,$scope,$es,$rc,$ec,$cons,$reservation,$obs,$v,$x,$trailing):bool{
            $now=(int)floor(microtime(true)*1000);
            return getenv('ACTS_ENV')==='test'&&getenv('ACTS_DB_NAME')==='acts_test'&&getenv('ACTS_ENABLE_DEMO_ORDERS')==='1'&&
                getenv('ACTS_ENABLE_DEMO_EXCHANGES')==='1'&&$now-$x['reserved_ms']<=60000&&
                acts_demo_protection_scope($db,$provider)===$scope&&acts_demo_protection_control_chain($db,$owner,$provider,$symbol,$scope)===$rc&&
                acts_demo_execution_control_chain($db,$owner,$provider,$symbol,$es)===$ec&&DemoProtectionConsumption($db,$owner,$reservation)===$cons&&
                acts_demo_exit_observation_verify(DemoExitObservation($db,$owner,(int)$obs['id']),$owner,$provider,$symbol,$digest,$now,true)===$v&&
                ($trailing===null||acts_demo_trailing_head_still_matches($db,$owner,$provider,$symbol,$digest,$x['buy_order_id'],$trailing));
        };
        $creation=acts_demo_order_creation_scope($db,$owner,$provider,$digest,$intent,$base,$keys,true,'PROTECTIVE_FIXTURE');
        if(!$recheck()||$pending()!==0||$creation===null||!DemoExchangeOrderNew($db,$owner,$provider,$digest,$intent,null,$sell,null,$creation)){
            return $deny('FIXTURE_JOURNAL_REVIEW_REQUIRED',$client);}
        $order=DemoExchangeOrder($db,$owner,$provider,$client);
        if($order===null||($order['creation_scope_sha256']??null)!==$creation['sha']||acts_demo_order_creation_scope_verify($order)===null||$order['state']!=='UNKNOWN'||!acts_demo_sell_receipt_current($order,$sell,(int)floor(microtime(true)*1000))){
            return $deny('FIXTURE_JOURNAL_REVIEW_REQUIRED',$client);}
        // Journal + one-time immutable consent/observation link commit
        // atomically BEFORE fixture transport. Crash -> UNKNOWN, no retry.
        $body=json_encode(['version'=>$trailing===null?'demo_protection_fixture_submit_v1':'demo_protection_fixture_submit_v2','mode'=>'TEST_FIXTURE_ONLY','owner'=>$owner,'provider'=>$provider,'symbol'=>$symbol,
            'key_digest'=>$digest,'scope'=>$scope,'reservation_id'=>$reservation,'reservation_sha256'=>$r['evidence_sha256'],
            'consumption_id'=>(int)$cons['id'],'consumption_sha256'=>$cons['evidence_sha256'],'observation_id'=>(int)$obs['id'],'observation_sha256'=>$obs['evidence_sha256'],
            'order_id'=>(int)$order['id'],'intent'=>$intent,'sell_admission_sha256'=>$sell['sha'],'authorized_ms'=>$authorizedAt,
            'journal_ms'=>(int)floor(microtime(true)*1000),'authorization'=>$confirm]+($trailing===null?[]:['trigger'=>'TRAILING_THRESHOLD','fixed_trigger'=>$v['state'],'trailing'=>$trailing]),JSON_THROW_ON_ERROR);
        $sha=hash('sha256',$body);
        $id=DemoProtectionFixtureSubmitNew($db,$owner,$provider,$symbol,$digest,$reservation,(int)$cons['id'],(int)$obs['id'],(int)$order['id'],$client,$body,$sha);
        $saved=DemoProtectionFixtureSubmit($db,$owner,(int)$cons['id']);
        if($id<1||$saved===null||(int)$saved['id']!==$id||$saved['evidence_sha256']!==$sha||$saved['evidence_body']!==$body||!$recheck()){
            return $deny('FIXTURE_JOURNAL_REVIEW_REQUIRED',$client);}
        mysqli_commit($db);$transaction=false;
        if(!$recheck()||DemoExchangeOrder($db,$owner,$provider,$client)!==$order||
            DemoProtectionFixtureSubmit($db,$owner,(int)$cons['id'])!==$saved||!acts_demo_sell_receipt_current($order,$sell,(int)floor(microtime(true)*1000))){
            return $deny('JOURNAL_EXISTS_STATUS_ONLY',$client);}
        $attempted=true;
        try{$ack=acts_demo_ack($provider,$fixture($provider,'submit',$intent,$keys),$intent);}catch(Throwable $e){$ack=null;}
        if($ack===null||!DemoExchangeOrderUpdate($db,$order,['state'=>'ACKNOWLEDGED','exchange_id'=>$ack])){
            return $deny('REVIEW_REQUIRED',$client,true);}
        return $deny('ACKNOWLEDGED_CHECK_STATUS',$client,true);
    }catch(Throwable $e){return $deny('FIXTURE_EXECUTION_REVIEW_REQUIRED',$client,$attempted);}
    finally{if($transaction){mysqli_rollback($db);}mysqli_execute_query($db,'SELECT RELEASE_LOCK(?)',[$lock]);}
}
