<?php
declare(strict_types=1);
require_once __DIR__.'/../adapters/demo_exchange.php';
require_once __DIR__.'/../models/demo_exchange_order.php';
require_once __DIR__.'/api_profile.php';
require_once __DIR__.'/paper_risk_rules.php';
require_once __DIR__.'/live_fixture_risk.php';
require_once __DIR__.'/demo_order_provenance.php';

function acts_demo_result(string $state,bool $requested=false,?string $client=null): array
{
    return ['state'=>$state,'requested'=>$requested,'client_id'=>$client,'demo_only'=>true,'live'=>false];
}
function acts_demo_account_verified(string $provider,array $reply): bool
{
    $r=acts_demo_response($provider,$reply);
    if ($r===null) { return false; }
    if ($provider==='binance_testnet') { return ($r['canTrade']??null)===true&&is_array($r['balances']??null)&&array_is_list($r['balances']); }
    return is_array($r['list']??null)&&count($r['list'])===1&&($r['list'][0]['accountType']??null)==='UNIFIED'&&is_array($r['list'][0]['coin']??null);
}
function acts_demo_account_observation_fresh(int $started,int $now):bool
{
    // Bound this synchronous read-to-submit attempt, not the age of an
    // exchange's last balance mutation. No cached account response used.
    return $started>=0&&$now>=$started&&$now-$started<=15000000000;
}
// Mode isolation, NOT a grant to execute. Verify the source tag before
// status/cancel/fills. Existing protective fixture link is independent of
// the journal receipt and remains authoritative even for older fixture rows.
function acts_demo_fixture_journal_transport_allowed($db,array $row,?callable $fixture):bool
{
    try{
        $env=getenv('ACTS_ENV');$name=(string)mysqli_fetch_row(mysqli_query($db,'SELECT DATABASE()'))[0];
        $test=$fixture!==null&&$env==='test'&&getenv('ACTS_DB_NAME')==='acts_test'&&$name==='acts_test';
        $local=$fixture===null&&$env==='local'&&is_string(getenv('ACTS_DB_NAME'))&&getenv('ACTS_DB_NAME')===$name&&
            preg_match('/\Aacts_dev(?:_[a-z0-9_]+)?\z/',$name)===1;
        if(!$test&&!$local){return false;}
        // Read the authoritative current journal by immutable identity;
        // caller-provided row replacement cannot erase a mode tag.
        $current=DemoExchangeOrder($db,(int)$row['user'],$row['provider'],$row['client_id']);
        if($current===null||(int)$current['id']!==(int)$row['id']||$current!==$row){return false;}
        $count=(int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT COUNT(*) FROM app_demo_protection_fixture_submit WHERE order_id=? OR (provider=? AND client_id=?)',
            [$row['id'],$row['provider'],$row['client_id']]))[0];
        $hasScope=($row['creation_scope_body']??null)!==null||($row['creation_scope_sha256']??null)!==null||
            ($row['creation_transport_mode']??null)!==null;
        if(!$hasScope){
            // Legacy journals remain accessible in their existing local or
            // exact test environment; old protective link always fixture-only.
            return $count===0||$test;
        }
        $scope=acts_demo_order_creation_scope_verify($row);
        if($scope===null){return false;}
        if($count!==0&&$scope['mode']!=='TEST_FIXTURE_ONLY'){return false;}
        return $scope['mode']==='TEST_FIXTURE_ONLY'?$test:$local;
    }catch(Throwable $e){return false;}
}
function acts_demo_gateway($db,array $session,string $provider,string $action,array $intent=[],?callable $fixture=null,?callable $entryRecheck=null): array
{
    $owner=$session['acts_user_id']??0;
    $env=getenv('ACTS_ENV');
    if (PHP_SAPI!=='cli'||!acts_demo_provider($provider)||!in_array($action,['account','submit','status','cancel','history'],true)||
        !is_int($owner)||!acts_can($db,$session,'admin.status.view')||!acts_can($db,$session,'risk.control')||
        !in_array($env,['local','test'],true)||($env==='test'&&$fixture===null)||($env==='local'&&$fixture!==null)||
        getenv('ACTS_ENABLE_DEMO_EXCHANGES')!=='1') { return acts_demo_result('DISABLED_OR_DENIED'); }
    if ($action==='history') { return acts_demo_result('HISTORY')+['orders'=>DemoExchangeOrders($db,$owner,$provider)]; }
    if (acts_api_source()!=='database') { return acts_demo_result('DEMO_PROFILE_NOT_CONFIGURED'); }
    // Read-only early isolation check (repeated under provider lock before
    // actual transport). Denied copied/invalid fixtures never need keys.
    if(in_array($action,['status','cancel'],true)&&acts_demo_client_id($intent['client_id']??null)){
        $candidate=DemoExchangeOrder($db,$owner,$provider,$intent['client_id']);
        if($candidate!==null&&!acts_demo_fixture_journal_transport_allowed($db,$candidate,$fixture)){
            return acts_demo_result('FIXTURE_JOURNAL_ISOLATED',false,$intent['client_id']);
        }
    }
    $credentials=acts_api_credentials($provider);
    if ($credentials===null) { return acts_demo_result('DEMO_PROFILE_NOT_CONFIGURED'); }
    $digest=hash('sha256',$provider.':'.$credentials['key']);
    $send=$fixture??'acts_demo_http';
    if ($action==='account') {
        try { return acts_demo_result(acts_demo_account_verified($provider,$send($provider,'account',[],$credentials))?'DEMO_ACCOUNT_VERIFIED':'DEMO_ACCOUNT_UNVERIFIED',true); }
        catch (Throwable $e) { return acts_demo_result('DEMO_ACCOUNT_UNVERIFIED',true); }
    }
    $client=$intent['client_id']??null;
    if (!acts_demo_client_id($client)) { return acts_demo_result('INVALID_CLIENT_ID'); }
    // One request at a time per provider, including status/cancel. No automatic retry.
    $name=(string)mysqli_fetch_row(mysqli_query($db,'SELECT DATABASE()'))[0];
    $lock='acts_demo_'.substr(hash('sha256',$name.':'.$provider),0,40);
    if ((int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT GET_LOCK(?,0)',[$lock]))[0]!==1) { return acts_demo_result('BUSY'); }
    $attempted=false;
    try {
        // Credentials were initially loaded before the provider lock. A
        // concurrent local edit may have completed first; never use stale keys.
        $fresh=acts_api_credentials($provider);
        if($fresh===null||!hash_equals($credentials['key'],$fresh['key'])||!hash_equals($credentials['secret'],$fresh['secret'])){
            return acts_demo_result('PROFILE_CHANGED_REVIEW_REQUIRED',false,$client);
        }
        unset($fresh);
        $row=DemoExchangeOrder($db,$owner,$provider,$client);
        if ($action==='submit') {
            if ($row!==null) { return acts_demo_result('DUPLICATE_CLIENT_ID',false,$client); }
            // Prepared protective reservations are not authorized order
            // intents and cannot be smuggled through the manual gateway.
            if((int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT COUNT(*) FROM app_demo_protection_reservation WHERE provider=? AND client_id=?',[$provider,$client]))[0]!==0){
                return acts_demo_result('PROTECTIVE_RESERVATION_NOT_AUTHORIZED',false,$client)+['submit_attempted'=>false];
            }
            $buy=($intent['side']??null)==='buy';
            if (getenv('ACTS_ENABLE_DEMO_ORDERS')!=='1'||($buy&&(int)(RiskControl($db,'paper_entries')['status']??0)!==1)) { return acts_demo_result('DEMO_STOPPED',false,$client); }
            // Validate before network or durable reservation; demo spot USDT only with a conservative max order size.
            acts_demo_request($provider,'submit',$intent,$credentials,(int)floor(microtime(true)*1000));
            $q=acts_live_contract_quantity($intent['quantity']);$p=acts_live_contract_quantity($intent['limit_price']);
            $rules=$buy?acts_paper_rule_current($db,$owner,'USDT'):null;
            $cap=$rules===null?0:min(10000,$rules['pair_exposure_minor'],$rules['account_exposure_minor']);
            if ($buy&&($cap===0||acts_live_cmp(acts_live_mul($q,$p),(string)$cap.str_repeat('0',14))>0)) { return acts_demo_result('DEMO_ORDER_LIMIT',false,$client); }
            $pending=(int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT COUNT(*) FROM app_demo_exchange_order WHERE provider=? AND status=1 AND state<>\'TERMINAL\'',[$provider]))[0];
            if ($pending>0) { return acts_demo_result('UNRESOLVED_DEMO_ORDER',false,$client); }
            require_once __DIR__.'/demo_wallet_reconciliation.php';
            if(!acts_demo_wallet_scope_exclusive($db,$owner,$provider,$digest)){
                return acts_demo_result('ACCOUNT_SCOPE_REVIEW_REQUIRED',false,$client)+['submit_attempted'=>false];
            }
            // No remote call on missing, legacy, corrupt or foreign
            // opening evidence. Require all subsequent fills reconciled.
            $baseline=DemoWalletBaseline($db,$owner,$provider,$digest);
            if($baseline===null){return acts_demo_result('OPENING_BASELINE_REQUIRED',false,$client)+['submit_attempted'=>false];}
            $history=acts_demo_wallet_history($db,$owner,$provider,$digest,$baseline,true,$buy?null:$intent['symbol']);
            if($history['state']!=='EXPECTED_BALANCES_VERIFIED'){
                return acts_demo_result($history['state'],false,$client)+['submit_attempted'=>false];
            }
            $expected=$history['expected'];
            if(!$buy&&acts_live_cmp($q,$history['tracked_base_units'])>0){return acts_demo_result('INSUFFICIENT_TRACKED_DEMO_BASE',false,$client)+['submit_attempted'=>false];}
            $started=hrtime(true);$attempted=true;
            $account=$send($provider,'account',[],$credentials);
            if (!acts_demo_account_verified($provider,$account)) { return acts_demo_result('DEMO_ACCOUNT_UNVERIFIED',true,$client)+['submit_attempted'=>false]; }
            $sellEvidence=null;$observedAt=(int)floor(microtime(true)*1000);
            $observed=acts_demo_wallet_snapshot($provider,$account);
            if($observed===null){return acts_demo_result('ACCOUNT_SNAPSHOT_REVIEW_REQUIRED',true,$client)+['submit_attempted'=>false];}
            if(acts_demo_wallet_compare($expected,$observed)!==[]){
                return acts_demo_result('BALANCE_MISMATCH_REVIEW_REQUIRED',true,$client)+['submit_attempted'=>false];
            }
            if($buy){
                // Exact free quote, positive remainder before dynamic fee test.
                $free=acts_demo_fill_units($observed['USDT']??'0');
                if($free===null||acts_live_cmp(acts_live_mul($q,$p),acts_live_q16($free))>=0){
                    return acts_demo_result('INSUFFICIENT_VERIFIED_DEMO_QUOTE',true,$client)+['submit_attempted'=>false];
                }
            }else{
                // Re-read complete local proof after the authenticated account read.
                $base=DemoWalletBaseline($db,$owner,$provider,$digest);
                if($base===null||$base!==$baseline||!acts_demo_wallet_scope_exclusive($db,$owner,$provider,$digest)||
                    acts_demo_wallet_history($db,$owner,$provider,$digest,$base,true,$intent['symbol'])!==$history){
                    return acts_demo_result('SELL_HISTORY_CHANGED_REVIEW_REQUIRED',true,$client)+['submit_attempted'=>false];
                }
                $sellEvidence=acts_demo_sell_receipt($owner,$provider,$digest,$intent,$baseline,$history,$observed,$observedAt);
                if($sellEvidence===null){return acts_demo_result('INSUFFICIENT_VERIFIED_DEMO_BASE',true,$client)+['submit_attempted'=>false];}
            }
            $current=acts_api_credentials($provider);
            if($current===null||!hash_equals($credentials['key'],$current['key'])||!hash_equals($credentials['secret'],$current['secret'])){
                return acts_demo_result('PROFILE_CHANGED_REVIEW_REQUIRED',true,$client)+['submit_attempted'=>false];
            }
            unset($current);
            $instrument=null;
            if($buy){
                require_once __DIR__.'/demo_instrument.php';
                $instrument=acts_demo_instrument_refresh_locked($db,$owner,$provider,$intent['symbol'],$credentials,$free,$fixture,$failure);
                if($instrument===null){return acts_demo_result($failure??'INSTRUMENT_REVIEW_REQUIRED',true,$client)+['submit_attempted'=>false];}
                $match=acts_demo_instrument_admission($db,$instrument,$owner,$provider,$intent['symbol'],$digest,$intent);
                if($match!=='INSTRUMENT_PRICE_FEE_MATCH'){return acts_demo_result($match,true,$client)+['submit_attempted'=>false];}
                // Hold all existing admission checks through the public read.
                $after=acts_api_credentials($provider);
                if($after===null||!hash_equals($credentials['key'],$after['key'])||!hash_equals($credentials['secret'],$after['secret'])||
                    (int)(RiskControl($db,'paper_entries')['status']??0)!==1){
                    return acts_demo_result('PROFILE_CHANGED_OR_STOPPED',true,$client)+['submit_attempted'=>false];
                }
                unset($after);
            }
            if(!acts_demo_account_observation_fresh($started,hrtime(true))){
                return acts_demo_result('ACCOUNT_OBSERVATION_STALE',true,$client)+['submit_attempted'=>false];
            }
            if($buy){
                $currentRules=acts_paper_rule_current($db,$owner,'USDT');
                $currentCap=$currentRules===null?0:min(10000,$currentRules['pair_exposure_minor'],$currentRules['account_exposure_minor']);
                if($currentCap===0||acts_live_cmp(acts_live_mul($q,$p),(string)$currentCap.str_repeat('0',14))>0||
                    ($entryRecheck!==null&&!$entryRecheck())){return acts_demo_result('ENTRY_CHANGED_REVIEW_REQUIRED',true,$client)+['submit_attempted'=>false];}
            }
            $protection=null;
            if($buy){
                require_once __DIR__.'/demo_protection.php';
                $protection=acts_demo_protection_snapshot($db,$owner,$provider,$digest,$intent,$instrument,$currentRules);
                if($protection===null){return acts_demo_result('PROTECTION_RULE_REVIEW_REQUIRED',true,$client)+['submit_attempted'=>false];}
            }
            if(!$buy&&$entryRecheck!==null&&!$entryRecheck()){return acts_demo_result('SELL_PLAN_CHANGED_REVIEW_REQUIRED',true,$client)+['submit_attempted'=>false];}
            // Reserve client identity before any submit. A crash leaves UNKNOWN; status only.
            $creation=acts_demo_order_creation_scope($db,$owner,$provider,$digest,$intent,$baseline,$credentials,$fixture!==null,'DEMO_GATEWAY');
            if ($creation===null||!DemoExchangeOrderNew($db,$owner,$provider,$digest,$intent,$instrument,$sellEvidence,$protection,$creation)) { return acts_demo_result('JOURNAL_UNAVAILABLE',false,$client); }
            $row=DemoExchangeOrder($db,$owner,$provider,$client);
            if ($row===null||($row['creation_scope_sha256']??null)!==$creation['sha']||acts_demo_order_creation_scope_verify($row)===null||getenv('ACTS_ENABLE_DEMO_ORDERS')!=='1'||!acts_demo_account_observation_fresh($started,hrtime(true))||
                (!$buy&&(!acts_demo_sell_receipt_current($row,$sellEvidence,(int)floor(microtime(true)*1000))||($entryRecheck!==null&&!$entryRecheck())))||
                ($buy&&(int)(RiskControl($db,'paper_entries')['status']??0)!==1)||
                ($buy&&(!acts_demo_account_observation_fresh($started,hrtime(true))||($entryRecheck!==null&&!$entryRecheck())||
                    acts_demo_protection_rule($row)===null||!hash_equals($protection['sha'],$row['protection_rule_sha256']??'')||
                    (int)$row['instrument_evidence_id']!==(int)$instrument['id']||!hash_equals($instrument['evidence_sha256'],$row['instrument_evidence_sha256']??'')||
                    acts_demo_instrument_admission($db,$instrument,$owner,$provider,$intent['symbol'],$digest,$intent)!=='INSTRUMENT_PRICE_FEE_MATCH'))) { return acts_demo_result('REVIEW_REQUIRED',false,$client)+['submit_attempted'=>false]; }
            try { $ack=acts_demo_ack($provider,$send($provider,'submit',$intent,$credentials),$intent); }
            catch (Throwable $e) { $ack=null; }
            if ($ack===null||!DemoExchangeOrderUpdate($db,$row,['state'=>'ACKNOWLEDGED','exchange_id'=>$ack])) {
                return acts_demo_result('REVIEW_REQUIRED',true,$client)+['submit_attempted'=>true];
            }
            return acts_demo_result('ACKNOWLEDGED_CHECK_STATUS',true,$client)+['submit_attempted'=>true];
        }
        if($row!==null&&!acts_demo_fixture_journal_transport_allowed($db,$row,$fixture)){
            return acts_demo_result('FIXTURE_JOURNAL_ISOLATED',false,$client);
        }
        if ($row===null||!hash_equals($row['key_digest'],$digest)) { return acts_demo_result('INTENT_OR_PROFILE_MISMATCH',false,$client); }
        if ($row['state']==='TERMINAL') { return acts_demo_result('TERMINAL',false,$client)+['exchange_state'=>$row['exchange_state']]; }
        if ($action==='cancel') {
            // Cancellation is an explicit user action on a journaled sandbox order. Verify through status afterward.
            try { $send($provider,'cancel',$row,$credentials); } catch (Throwable $e) {}
            return acts_demo_result('CANCEL_REQUESTED_CHECK_STATUS',true,$client);
        }
        $attempted=true;
        $status=acts_demo_status($provider,$send($provider,'status',$row,$credentials),$row);
        if ($status===null||!DemoExchangeOrderUpdate($db,$row,$status)) { return acts_demo_result('REVIEW_REQUIRED',true,$client); }
        return acts_demo_result($status['state'],true,$client)+['exchange_state'=>$status['exchange_state'],'filled_quantity'=>$status['filled_quantity']];
    } catch (Throwable $e) { return acts_demo_result('REVIEW_REQUIRED',$attempted,$client); }
    finally { try { mysqli_execute_query($db,'SELECT RELEASE_LOCK(?)',[$lock]); } catch (Throwable $ignored) {} }
}
