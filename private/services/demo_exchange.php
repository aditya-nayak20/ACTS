<?php
declare(strict_types=1);
require_once __DIR__.'/../adapters/demo_exchange.php';
require_once __DIR__.'/../models/demo_exchange_order.php';
require_once __DIR__.'/api_profile.php';
require_once __DIR__.'/paper_risk_rules.php';
require_once __DIR__.'/live_fixture_risk.php';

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
function acts_demo_gateway($db,array $session,string $provider,string $action,array $intent=[],?callable $fixture=null): array
{
    $owner=$session['acts_user_id']??0;
    $env=getenv('ACTS_ENV');
    if (PHP_SAPI!=='cli'||!acts_demo_provider($provider)||!in_array($action,['account','submit','status','cancel','history'],true)||
        !is_int($owner)||!acts_can($db,$session,'admin.status.view')||!acts_can($db,$session,'risk.control')||
        !in_array($env,['local','test'],true)||($env==='test'&&$fixture===null)||($env==='local'&&$fixture!==null)||
        getenv('ACTS_ENABLE_DEMO_EXCHANGES')!=='1') { return acts_demo_result('DISABLED_OR_DENIED'); }
    if ($action==='history') { return acts_demo_result('HISTORY')+['orders'=>DemoExchangeOrders($db,$owner,$provider)]; }
    if (acts_api_source()!=='database') { return acts_demo_result('DEMO_PROFILE_NOT_CONFIGURED'); }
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
        $row=DemoExchangeOrder($db,$owner,$provider,$client);
        if ($action==='submit') {
            if ($row!==null) { return acts_demo_result('DUPLICATE_CLIENT_ID',false,$client); }
            if (getenv('ACTS_ENABLE_DEMO_ORDERS')!=='1'||(int)(RiskControl($db,'paper_entries')['status']??0)!==1) { return acts_demo_result('DEMO_STOPPED',false,$client); }
            // Validate before network or durable reservation; demo spot USDT only with a conservative max order size.
            acts_demo_request($provider,'submit',$intent,$credentials,(int)floor(microtime(true)*1000));
            $q=acts_live_contract_quantity($intent['quantity']);$p=acts_live_contract_quantity($intent['limit_price']);
            $rules=acts_paper_rule_current($db,$owner,'USDT');
            $cap=$rules===null?0:min(10000,$rules['pair_exposure_minor'],$rules['account_exposure_minor']);
            if ($cap===0||acts_live_cmp(acts_live_mul($q,$p),(string)$cap.str_repeat('0',14))>0) { return acts_demo_result('DEMO_ORDER_LIMIT',false,$client); }
            $pending=(int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT COUNT(*) FROM app_demo_exchange_order WHERE provider=? AND status=1 AND state<>\'TERMINAL\'',[$provider]))[0];
            if ($pending>0) { return acts_demo_result('UNRESOLVED_DEMO_ORDER',false,$client); }
            $attempted=true;
            if (!acts_demo_account_verified($provider,$send($provider,'account',[],$credentials))) { return acts_demo_result('DEMO_ACCOUNT_UNVERIFIED',true,$client); }
            // Reserve client identity before any submit. A crash leaves UNKNOWN; status only.
            if (!DemoExchangeOrderNew($db,$owner,$provider,$digest,$intent)) { return acts_demo_result('JOURNAL_UNAVAILABLE',false,$client); }
            $row=DemoExchangeOrder($db,$owner,$provider,$client);
            if ($row===null||(int)(RiskControl($db,'paper_entries')['status']??0)!==1) { return acts_demo_result('REVIEW_REQUIRED',false,$client); }
            try { $ack=acts_demo_ack($provider,$send($provider,'submit',$intent,$credentials),$intent); }
            catch (Throwable $e) { $ack=null; }
            if ($ack===null||!DemoExchangeOrderUpdate($db,$row,['state'=>'ACKNOWLEDGED','exchange_id'=>$ack])) {
                return acts_demo_result('REVIEW_REQUIRED',true,$client);
            }
            return acts_demo_result('ACKNOWLEDGED_CHECK_STATUS',true,$client);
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
