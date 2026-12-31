<?php
declare(strict_types=1);
require_once __DIR__.'/paper_readiness.php';
require_once __DIR__.'/demo_instrument.php';
require_once __DIR__.'/demo_exit_observation.php';
require_once __DIR__.'/demo_auto.php';
require_once __DIR__.'/demo_capability_receipt.php';
require_once __DIR__.'/demo_local_protection_gate.php';

// Historical receipt integrity only: the stored derived digest is used to
// reconstruct its hash. No encrypted credential column is selected and no
// profile key is decrypted. Do not infer that it belongs to today's key.
function acts_demo_preflight_instrument($db,int $owner,string $provider,string $symbol,int $now):array
{
    $out=['id'=>null,'observed_ms'=>null,'metadata'=>'NOT_RECORDED','signed_fee'=>'NOT_RECORDED','buy_band'=>'NOT_RECORDED',
        'profile_binding'=>'NOT_ATTESTED','actual_provider_verified'=>false];
    try{
        $r=mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT * FROM app_demo_instrument_evidence WHERE user=? AND provider=? AND symbol=? ORDER BY id DESC LIMIT 1',
            [$owner,$provider,$symbol]));
        if($r===null){return $out;}
        $t=(int)$r['observed_at'];$out['id']=(int)$r['id'];$out['observed_ms']=$t*1000;
        if($t>intdiv($now,1000)||acts_demo_instrument_verified($r,$owner,$provider,$symbol,$r['key_digest'],$t)===null){
            $out['metadata']='HISTORICAL_EVIDENCE_REVIEW_REQUIRED';return $out;}
        $out['metadata']='HISTORICAL_INTEGRITY_ONLY';
        if($r['band_observed_ms']!==null){
            $out['buy_band']=((int)$r['band_observed_ms']<=$now&&acts_demo_instrument_band_verified($r,(int)$r['band_observed_ms'])!==null)?
                'HISTORICAL_INTEGRITY_ONLY':'HISTORICAL_EVIDENCE_REVIEW_REQUIRED';}
        if($r['fee_observed_ms']!==null){
            $out['signed_fee']=((int)$r['fee_observed_ms']<=$now&&acts_demo_instrument_fee_verified($r,(int)$r['fee_observed_ms'])!==null)?
                'HISTORICAL_INTEGRITY_ONLY':'HISTORICAL_EVIDENCE_REVIEW_REQUIRED';}
        // No profile revision in existing instrument v1-v3. This cannot
        // become a capability receipt for a replaced/disabled/re-enabled key.
        $out['profile_binding']='LEGACY_KEY_DIGEST_ONLY_CURRENT_PROFILE_UNATTESTED';
        return $out;
    }catch(Throwable $e){$out['metadata']='HISTORICAL_EVIDENCE_REVIEW_REQUIRED';return $out;}
}
function acts_demo_preflight_exit($db,int $owner,string $provider,string $symbol,?array $profile,int $now):array
{
    $out=['id'=>null,'observed_ms'=>null,'sell_band_fee_book'=>'NOT_RECORDED','profile_binding'=>'NOT_ATTESTED','actual_provider_verified'=>false];
    try{
        $r=mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT * FROM app_demo_exit_observation WHERE user=? AND provider=? AND symbol=? ORDER BY id DESC LIMIT 1',
            [$owner,$provider,$symbol]));
        if($r===null){return $out;}
        $out['id']=(int)$r['id'];$at=(int)$r['observed_ms'];$out['observed_ms']=$at;
        if($at>$now||acts_demo_exit_observation_verify($r,$owner,$provider,$symbol,$r['key_digest'],$at,true)===null){
            $out['sell_band_fee_book']='HISTORICAL_EVIDENCE_REVIEW_REQUIRED';return $out;}
        $o=json_decode($r['evidence_body'],true,32,JSON_THROW_ON_ERROR);
        $out['sell_band_fee_book']='HISTORICAL_INTEGRITY_ONLY';
        if(($o['version']??null)!=='demo_exit_observation_v3'){$out['profile_binding']='LEGACY_NO_GENERATION';}
        elseif($profile===null||(int)$profile['status']!==1){$out['profile_binding']='CURRENT_PROFILE_OFF_OR_MISSING';}
        elseif($o['profile_id']!==(int)$profile['id']||$o['profile_revision']!==(int)$profile['profile_revision']){
            $out['profile_binding']='EARLIER_PROFILE_REVISION';}
        else{$out['profile_binding']='METADATA_REVISION_MATCH_KEY_UNATTESTED';}
        return $out;
    }catch(Throwable $e){$out['sell_band_fee_book']='HISTORICAL_EVIDENCE_REVIEW_REQUIRED';return $out;}
}
// Latest attempt only, never fall back to older success. Metadata reader
// deliberately cannot attest the current decrypted key or order permission.
function acts_demo_preflight_capability($db,int $owner,string $provider,string $symbol,?array $profile,int $now):array
{
    $out=['state'=>'NOT_RECORDED','mode'=>null,'receipt_id'=>null,'observed_ms'=>null,'profile_binding'=>'NOT_ATTESTED','actual_order_permission_verified'=>false];
    try{
        $row=DemoCapabilityReceipt($db,$owner,$provider,$symbol);
        if($row===null){return $out;}
        $out['receipt_id']=(int)$row['id'];$out['observed_ms']=(int)$row['observed_ms'];$out['mode']=$row['mode'];
        $x=acts_demo_capability_receipt_verify($row,$owner,$provider,$symbol);
        if($x===null){$out['state']='CAPABILITY_RECEIPT_REVIEW_REQUIRED';return $out;}
        $same=$profile!==null&&(int)$profile['status']===1&&(int)$profile['id']===$x['scope']['profile_id']&&
            (int)$profile['profile_revision']===$x['scope']['profile_revision'];
        $out['profile_binding']=$same?'METADATA_REVISION_MATCH_KEY_NOT_RECHECKED':'EARLIER_OR_DISABLED_PROFILE';
        if($x['state']!=='READ_ONLY_CAPABILITIES_OBSERVED'){$out['state']='LATEST_'.$x['state'];}
        elseif($x['mode']==='TEST_FIXTURE_ONLY'){$out['state']='TEST_FIXTURE_ONLY_NOT_ACTUAL_CAPABILITY';}
        elseif(!$same){$out['state']='EARLIER_PROFILE_RECEIPT_REVIEW_REQUIRED';}
        else{$out['state']=$now-(int)$row['observed_ms']<=10000?'LOCAL_READ_ONLY_RECEIPT_RECENT':'LOCAL_READ_ONLY_RECEIPT_HISTORICAL';}
        return $out;
    }catch(Throwable $e){$out['state']='CAPABILITY_RECEIPT_REVIEW_REQUIRED';return $out;}
}
function acts_demo_preflight_step(string $id,string $state,?string $command=null,string $kind='OPERATOR_REVIEW'):array
{
    return ['id'=>$id,'state'=>$state,'command'=>$command,'kind'=>$kind,'auto_run'=>false];
}
// Read-only metadata preflight. No calls to acts_api_credentials/unseal,
// no raw key columns, no HTTP or submit/enable/schedule actions.
function acts_demo_local_preflight($db,array $session):?array
{
    $owner=$session['acts_user_id']??0;
    if(!is_int($owner)||$owner<1||!acts_can($db,$session,'admin.status.view')||!acts_can($db,$session,'risk.control')){return null;}
    $now=(int)floor(microtime(true)*1000);$name=(string)mysqli_fetch_row(mysqli_query($db,'SELECT DATABASE()'))[0];
    $history=acts_setup_migration_history($db);
    $flags=['demo_connections'=>getenv('ACTS_ENABLE_DEMO_EXCHANGES')==='1','demo_orders'=>getenv('ACTS_ENABLE_DEMO_ORDERS')==='1',
        'demo_automation'=>getenv('ACTS_ENABLE_DEMO_AUTOMATION')==='1','database_profiles'=>acts_api_source()==='database'];
    $risk=$history['state']==='verified'?RiskControl($db,'paper_entries'):null;
    $paused=(int)($risk['status']??-1)===0;
    $safe=$paused&&!$flags['demo_orders']&&!$flags['demo_automation'];
    $php=PHP_VERSION_ID>=80300&&PHP_INT_SIZE===8&&extension_loaded('mysqli')&&extension_loaded('curl')&&extension_loaded('openssl');
    $result=['state'=>'ACTUAL_CAPABILITIES_UNVERIFIED','mode'=>'METADATA_ONLY_NO_CREDENTIALS_OR_NETWORK','checked_ms'=>$now,
        'environment'=>getenv('ACTS_ENV')==='local'?'LOCAL':(getenv('ACTS_ENV')==='test'?'TEST_FIXTURE':'UNVERIFIED'),
        'php_requirements_valid'=>$php,'migrations'=>$history,'paper_entries_paused'=>$paused,'safe_read_only_posture'=>$safe,
        'flags'=>$flags,'credentials_decrypted'=>false,'external_requests'=>0,'execution_allowed'=>false,'live'=>false,
        'actual_account_verified'=>false,'providers'=>[],'next_steps'=>[]];
    $result['next_steps'][]=acts_demo_preflight_step('VERIFY_LOCAL_ENGINE','LOCAL_CHECK_REQUIRED','php scripts/verify-local.php --connection-only','LOCAL_READ_ONLY');
    $result['next_steps'][]=acts_demo_preflight_step('VERIFY_MIGRATION_HISTORY',$history['state']==='verified'?'DB_HISTORY_MATCHED':'BACKUP_AND_MIGRATION_REVIEW_REQUIRED',
        'php scripts/verify-local.php','LOCAL_READ_ONLY');
    $result['next_steps'][]=acts_demo_preflight_step('SAFE_READ_ONLY_POSTURE',$safe?'PAUSED_ORDERS_AUTOMATION_OFF':'PAUSE_ENTRIES_AND_DISABLE_DEMO_ORDER_AUTOMATION');
    $result['next_steps'][]=acts_demo_preflight_step('PRIVATE_BACKUP_RESTORE','LOCAL_RESTORE_NOT_ATTESTED');
    if($history['state']!=='verified'){return $result;}
    foreach(['binance_testnet','bybit_demo'] as $provider){
        $r=['provider'=>$provider,'profile'=>'OFF_OR_MISSING','profile_revision'=>null,'baseline_records'=>0,'unresolved_orders'=>0,'plans'=>[],
            'symbols'=>[],'next_steps'=>[],'actual_capabilities'=>'UNVERIFIED','fee_route_support'=>$provider==='bybit_demo'?'DEMO_FEE_ENDPOINT_SUPPORT_NOT_ATTESTED':'SANDBOX_COMMISSION_ROUTE_IMPLEMENTED_NOT_ATTESTED'];
        $lock='acts_demo_'.substr(hash('sha256',$name.':'.$provider),0,40);
        if((int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT GET_LOCK(?,0)',[$lock]))[0]!==1){$r['profile']='BUSY_RECHECK';$result['providers'][]=$r;continue;}
        try{
            // Metadata only. Never select encrypted_credentials.
            $profile=mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT id,provider,status,profile_revision FROM app_api_profile WHERE user=0 AND provider=?',[$provider]))?:null;
            if($profile!==null){$r['profile_revision']=(int)$profile['profile_revision'];
                $r['profile']=(int)$profile['status']===1?'SAVED_ENABLED_METADATA_ONLY':'SAVED_DISABLED';}
            $r['baseline_records']=(int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT COUNT(*) FROM app_demo_wallet_baseline WHERE user=? AND provider=? AND status=1',[$owner,$provider]))[0];
            $r['unresolved_orders']=(int)mysqli_fetch_row(mysqli_execute_query($db,"SELECT COUNT(*) FROM app_demo_exchange_order WHERE user=? AND provider=? AND state<>'TERMINAL' AND status=1",[$owner,$provider]))[0];
            $r['terminal_fills_pending']=(int)mysqli_fetch_row(mysqli_execute_query($db,"SELECT COUNT(*) FROM app_demo_exchange_order o LEFT JOIN app_demo_fill_reconciliation f ON f.user=o.user AND f.order_id=o.id AND f.status=1
                WHERE o.user=? AND o.provider=? AND o.state='TERMINAL' AND o.status=1 AND f.id IS NULL",[$owner,$provider]))[0];
            $plans=mysqli_fetch_all(mysqli_execute_query($db,'SELECT id,symbol,status,strategy_id,quantity,max_daily_attempts FROM app_demo_auto_plan WHERE user=? AND provider=? ORDER BY id LIMIT 13',[$owner,$provider]),MYSQLI_ASSOC);
            $r['plans_truncated']=count($plans)>12;$valid=0;
            foreach(array_slice($plans,0,12) as $p){
                $q=acts_live_contract_quantity($p['quantity']);
                $ok=(int)$p['status']===1&&acts_demo_symbol($p['symbol'])&&$q!==null&&acts_live_u($q)!=='0'&&
                    (int)$p['max_daily_attempts']>=1&&(int)$p['max_daily_attempts']<=5&&acts_demo_auto_version($db,$session,(int)$p['strategy_id'])!==null;
                if($ok){$valid++;}
                $r['plans'][]=['id'=>(int)$p['id'],'symbol'=>acts_demo_symbol($p['symbol'])?$p['symbol']:'INVALID_SAVED_SYMBOL',
                    'enabled'=>(int)$p['status']===1,'approved_configuration_valid'=>$ok,'protective_evidence'=>$ok?acts_demo_local_protection_requirement($db,$session,(int)$p['id'])['state']:'ENABLED_APPROVED_PLAN_REQUIRED',
                    'instrument_command'=>$ok?'php scripts/demo-instrument.php '.$owner.' '.(int)$p['id']:null];
            }
            $symbols=mysqli_fetch_all(mysqli_execute_query($db,'SELECT DISTINCT symbol FROM (
                SELECT symbol FROM app_demo_auto_plan WHERE user=? AND provider=?
                UNION ALL SELECT symbol FROM app_demo_instrument_evidence WHERE user=? AND provider=?
                UNION ALL SELECT symbol FROM app_demo_exit_observation WHERE user=? AND provider=?
                ) AS owned ORDER BY symbol LIMIT 13',[$owner,$provider,$owner,$provider,$owner,$provider]),MYSQLI_ASSOC);
            $r['symbols_truncated']=count($symbols)>12;
            foreach(array_slice($symbols,0,12) as $s){
                $symbol=$s['symbol'];if(!acts_demo_symbol($symbol)){continue;}
                $r['symbols'][]=['symbol'=>$symbol,'instrument'=>acts_demo_preflight_instrument($db,$owner,$provider,$symbol,$now),
                    'exit'=>acts_demo_preflight_exit($db,$owner,$provider,$symbol,$profile,$now),
                    'capability'=>acts_demo_preflight_capability($db,$owner,$provider,$symbol,$profile,$now)];
            }
            $r['next_steps'][]=acts_demo_preflight_step('SANDBOX_PROFILE_SETUP',$r['profile']==='SAVED_ENABLED_METADATA_ONLY'&&$flags['database_profiles']?
                'METADATA_CONFIGURED_KEY_UNATTESTED':'CONFIGURE_SANDBOX_PROFILE_LOCALLY');
            $r['next_steps'][]=acts_demo_preflight_step('READ_ONLY_ACCOUNT','ACTUAL_ACCOUNT_READ_REQUIRED','php scripts/demo-exchange.php account '.$provider.' '.$owner,'OPERATOR_AUTHORIZED_READ_ONLY_REMOTE');
            $r['next_steps'][]=acts_demo_preflight_step('BASELINE_REVIEW',$r['baseline_records']===0?'PRISTINE_BASELINE_CAPTURE_REQUIRES_OPERATOR':'SAVED_BASELINE_NOT_BOUND_TO_CURRENT_KEY',
                'php scripts/demo-wallet-reconciliation.php check '.$provider.' '.$owner,'OPERATOR_AUTHORIZED_READ_ONLY_REMOTE');
            $r['next_steps'][]=acts_demo_preflight_step('ORDER_AND_FILL_REVIEW',($r['unresolved_orders']+$r['terminal_fills_pending'])>0?'UNRESOLVED_EVIDENCE_REVIEW_REQUIRED':'NO_LOCAL_BACKLOG_RECORDED',
                'php scripts/demo-exchange.php history '.$provider.' '.$owner,'LOCAL_READ_ONLY');
            $r['next_steps'][]=acts_demo_preflight_step('DYNAMIC_APPROVED_PAIR',$valid>0&&!$r['plans_truncated']?'LOCAL_VALID_PLAN_PRESENT':'ENABLED_APPROVED_PAIR_REQUIRED');
            foreach($r['plans'] as $p){if($p['instrument_command']!==null){
                $r['next_steps'][]=acts_demo_preflight_step('BASIC_FILTERS_PLAN_'.$p['id'],'FRESH_PUBLIC_FILTER_CAPTURE_REQUIRED',$p['instrument_command'],'OPERATOR_AUTHORIZED_READ_ONLY_REMOTE_AND_DB_RECEIPT');
            }}
            // Existing standalone basic instrument capture does not prove
            // signed fees, price bands, or executable depth. Do not suggest a
            // BUY just to test these capabilities.
            $r['next_steps'][]=acts_demo_preflight_step('SIGNED_FEE_AND_BAND','EXPLICIT_READ_ONLY_CAPABILITY_RUN_REQUIRED');
            foreach($r['plans'] as $p){if($p['approved_configuration_valid']){
                $r['next_steps'][]=acts_demo_preflight_step('CAPABILITY_PLAN_'.$p['id'],'OPERATOR_AUTHORIZED_SAFE_READ_ONLY_CHECK',
                    'php scripts/demo-capability-check.php '.$owner.' '.$p['id'].' "CHECK READ-ONLY DEMO CAPABILITIES"','OPERATOR_AUTHORIZED_READ_ONLY_REMOTE_AND_DB_RECEIPT');
            }}
            foreach($r['plans'] as $p){if($p['approved_configuration_valid']){
                $r['next_steps'][]=acts_demo_preflight_step('FIXED_PROTECTION_PREVIEW_PLAN_'.$p['id'],'OPERATOR_AUTHORIZED_READ_ONLY_PREVIEW_NO_ORDERS',
                    'php scripts/demo-protection-local-preview.php '.$owner.' '.$p['id'].' "PREVIEW ONE READ-ONLY DEMO PROTECTION"','OPERATOR_AUTHORIZED_READ_ONLY_REMOTE_AND_DB_RECEIPT');
            }}
            $r['next_steps'][]=acts_demo_preflight_step('PROTECTIVE_EXECUTION','FIXTURE_ONLY_LOCAL_ACTIVATION_BLOCKED');
            $r['next_steps'][]=acts_demo_preflight_step('DEMO_PILOT','ACTUAL_LOCAL_PILOT_AND_RECONCILIATION_PENDING');
        }catch(Throwable $e){$r['profile']='PREFLIGHT_EVIDENCE_REVIEW_REQUIRED';}
        finally{mysqli_execute_query($db,'SELECT RELEASE_LOCK(?)',[$lock]);}
        $result['providers'][]=$r;
    }
    return $result;
}
