<?php
declare(strict_types=1);
require_once __DIR__.'/demo_capability_receipt.php';

// A common evidence prerequisite for a prospective LOCAL protective adapter,
// NOT execution authorization. No key decryption, transport, or writes.
// Called under the same provider lock as the receipt and protective pipeline.
function acts_demo_local_protection_requirement($db,array $session,int $planId,?int $fixtureNow=null):array
{
    $deny=static fn(string $s):array=>['state'=>$s,'execution_allowed'=>false,'live'=>false,'external_requests'=>0];
    $owner=$session['acts_user_id']??0;$env=getenv('ACTS_ENV');
    if(!is_int($owner)||$owner<1||$planId<1||!acts_can($db,$session,'admin.status.view')||!acts_can($db,$session,'risk.control')||
        acts_api_source()!=='database'||!in_array($env,['local','test'],true)){return $deny('DENIED');}
    $name=(string)mysqli_fetch_row(mysqli_query($db,'SELECT DATABASE()'))[0];
    if(($env==='test'&&($name!=='acts_test'||getenv('ACTS_DB_NAME')!=='acts_test'))||($env==='local'&&$fixtureNow!==null)){return $deny('DENIED');}
    $p=DemoAutoPlan($db,$planId);
    if($p===null||(int)$p['user']!==$owner||(int)$p['status']!==1||!acts_demo_provider($p['provider'])||!acts_demo_symbol($p['symbol'])||
        acts_demo_auto_version($db,$session,(int)$p['strategy_id'])===null){return $deny('ENABLED_APPROVED_PLAN_REQUIRED');}
    $provider=$p['provider'];$symbol=$p['symbol'];$lock='acts_demo_'.substr(hash('sha256',$name.':'.$provider),0,40);
    // Must be safe both as a standalone metadata check and nested under a
    // later locked admission. MySQL named locks are reentrant per connection.
    if((int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT GET_LOCK(?,0)',[$lock]))[0]!==1){return $deny('BUSY');}
    try{
        if(!acts_demo_capability_safe_posture($db)){return $deny('SAFE_READ_ONLY_POSTURE_REQUIRED');}
        $row=DemoCapabilityReceipt($db,$owner,$provider,$symbol);
        if($row===null){return $deny('CAPABILITY_REQUIRED');}
        $x=acts_demo_capability_receipt_verify($row,$owner,$provider,$symbol);
        if($x===null){return $deny('CAPABILITY_INTEGRITY_REVIEW_REQUIRED');}
        if($x['state']!=='READ_ONLY_CAPABILITIES_OBSERVED'){return $deny('LATEST_CAPABILITY_FAILED');}
        if($x['version']!=='demo_capability_receipt_v2'){return $deny('EXACT_PLAN_RECEIPT_REQUIRED');}
        if($x['plan_id']!==$planId||DemoAutoPlan($db,$planId)!==$p||acts_demo_capability_plan_hash($p)!==$x['plan_sha256']){
            return $deny('PLAN_CHANGED');}
        // Compare the hash of the current stored seal without selecting or
        // decrypting credentials, alongside exact current metadata revision.
        $profile=mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT id,status,profile_revision,SHA2(encrypted_credentials,256) AS seal
            FROM app_api_profile WHERE user=0 AND provider=?',[$provider]));
        $scope=$x['scope'];
        if(!$profile||(int)$profile['status']!==1||(int)$profile['id']!==$scope['profile_id']||
            (int)$profile['profile_revision']!==$scope['profile_revision']||$profile['seal']!==$scope['profile_seal_sha256']){
            return $deny('PROFILE_CHANGED');}
        $digest=$scope['key_digest'];
        if(!acts_demo_wallet_scope_exclusive($db,$owner,$provider,$digest)){return $deny('ACCOUNT_SCOPE_REVIEW_REQUIRED');}
        $base=DemoWalletBaseline($db,$owner,$provider,$digest);
        if($base===null||acts_demo_wallet_baseline_data($base,true)===null||$base['evidence_sha256']!==$x['opening_sha256']){
            return $deny('BASELINE_CHANGED');}
        $history=acts_demo_wallet_history($db,$owner,$provider,$digest,$base,true,$symbol);
        if($history['state']!=='EXPECTED_BALANCES_VERIFIED'||$history['history_sha256']!==$x['history_sha256']||
            acts_demo_capability_hash_balances($history['expected'])!==$x['expected_balances_sha256']){
            return $deny('HISTORY_CHANGED');}
        $now=$fixtureNow??(int)floor(microtime(true)*1000);
        if($now<$x['finished_ms']||$now-$x['finished_ms']>10000||$now-$x['sources'][0]['observed_ms']>15000){
            return $deny('CAPABILITY_STALE');}
        foreach([2,3,4] as $i){if($now-$x['sources'][$i]['observed_ms']>10000){return $deny('CAPABILITY_STALE');}}
        $meta=$x['sources'][1]['body'];$fee=['status'=>200,'body'=>$x['sources'][2]['body']];
        $band=['status'=>200,'body'=>$x['sources'][3]['body']];$book=['status'=>200,'body'=>$x['sources'][4]['body']];
        if(acts_demo_fee_rate($provider,$symbol,$fee,$now,'buy')===null||acts_demo_fee_rate($provider,$symbol,$fee,$now,'sell')===null||
            acts_demo_band_bounds($provider,$symbol,$meta,$band,$now,'buy')===null||acts_demo_band_bounds($provider,$symbol,$meta,$band,$now,'sell')===null||
            acts_demo_exit_book($provider,$symbol,$book,$now)===null){return $deny('CAPABILITY_STALE');}
        if(!acts_demo_capability_safe_posture($db)||DemoAutoPlan($db,$planId)!==$p||
            DemoCapabilityReceipt($db,$owner,$provider,$symbol)!==$row||
            acts_demo_auto_version($db,$session,(int)$p['strategy_id'])===null){return $deny('STATE_CHANGED');}
        // Even exact fixtures can never satisfy the prospective local gate.
        if($env!=='local'||$x['mode']!=='LOCAL_READ_ONLY'){return $deny('FIXTURE_NOT_LOCAL_CAPABILITY')+['fixture_integrity_matched'=>$env==='test'&&$x['mode']==='TEST_FIXTURE_ONLY'];}
        return $deny('LOCAL_READ_ONLY_EVIDENCE_MATCHED_NOT_AUTHORIZED')+['receipt_id'=>(int)$row['id'],'observed_ms'=>$x['finished_ms']];
    }catch(Throwable $e){return $deny('CAPABILITY_REVIEW_REQUIRED');}
    finally{mysqli_execute_query($db,'SELECT RELEASE_LOCK(?)',[$lock]);}
}
