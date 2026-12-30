<?php
declare(strict_types=1);
require_once __DIR__.'/demo_exchange.php';
require_once __DIR__.'/auto_paper.php';
require_once __DIR__.'/../adapters/demo_market.php';
require_once __DIR__.'/../models/demo_auto_plan.php';
require_once __DIR__.'/../models/user_strategy.php';

function acts_demo_auto_version($db,array $session,int $strategy): ?array
{
    if (!acts_can($db,$session,'admin.status.view')||!acts_can($db,$session,'risk.control')||!acts_can($db,$session,'strategy.enable')) { return null; }
    $s=Strategy($db,$strategy);$u=UserStrategy($db,$strategy,$session['acts_user_id']);
    if ($s===null||$u===null||(int)$s['status']!==11||(int)$s['auto_paper_allowed']!==1||
        $s['quote_currency']!=='USDT'||(int)$u['status']!==1||acts_strategy_signal_rule($s)===null) { return null; }
    $userCap=acts_risk_minor($u['paper_max_notional']);$versionCap=$s['version_max_notional']===null?$userCap:acts_risk_minor($s['version_max_notional']);
    if ($userCap===null||$versionCap===null||min($userCap,$versionCap)<1) { return null; }
    return $s+['cap_minor'=>min($userCap,$versionCap)];
}
// Configuration only: never makes an exchange request. All changes share the
// provider lock with order submission, so an OFF response cannot race a new order.
function acts_demo_auto_control($db,array $session,string $action,array $f=[],int $id=0,string $confirm=''): bool
{
    if (!in_array(getenv('ACTS_ENV'),['local','test'],true)||
        !in_array($action,['save','enable','on','off'],true)||
        !acts_can($db,$session,'admin.status.view')||!acts_can($db,$session,'risk.control')||!acts_can($db,$session,'strategy.enable')) { return false; }
    $owner=$session['acts_user_id'];
    if (in_array($action,['on','off'],true)) {
        $plan=DemoAutoPlan($db,$id);
        if ($plan===null||(int)$plan['user']!==$owner) { return false; }
        $provider=$plan['provider'];
    } else { $provider=$f['provider']??null; }
    if (!is_string($provider)||!acts_demo_provider($provider)) { return false; }
    if (in_array($action,['enable','on'],true)&&$confirm!=='ENABLE DEMO AUTO') { return false; }
    $name=(string)mysqli_fetch_row(mysqli_query($db,'SELECT DATABASE()'))[0];
    $lock='acts_demo_'.substr(hash('sha256',$name.':'.$provider),0,40);
    if ((int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT GET_LOCK(?,0)',[$lock]))[0]!==1) { return false; }
    try {
        if (!acts_can($db,$session,'admin.status.view')||!acts_can($db,$session,'risk.control')||!acts_can($db,$session,'strategy.enable')) { return false; }
        if (in_array($action,['on','off'],true)) {
            $plan=DemoAutoPlan($db,$id);
            if ($plan===null||(int)$plan['user']!==$owner||$plan['provider']!==$provider) { return false; }
            if ($action==='off') { return (int)$plan['status']===0||DemoAutoPlanStat($db,$id,$owner,0); }
            $f=['provider'=>$provider,'symbol'=>$plan['symbol'],'strategy_id'=>(int)$plan['strategy_id'],
                'quantity'=>$plan['quantity'],'max_daily_attempts'=>(int)$plan['max_daily_attempts']];
        }
        if (!acts_demo_symbol($f['symbol']??null)||!is_int($f['strategy_id']??null)||
            !is_int($f['max_daily_attempts']??null)||$f['max_daily_attempts']<1||$f['max_daily_attempts']>5||
            acts_demo_auto_version($db,$session,$f['strategy_id'])===null) { return false; }
        $q=acts_live_contract_quantity($f['quantity']??null);
        if ($q===null||acts_live_u($q)==='0') { return false; }
        if ($action==='on') { return (int)$plan['status']===1||DemoAutoPlanStat($db,$id,$owner,1); }
        // The dashboard always saves/edits OFF; CLI enable is an explicit opt-in.
        return DemoAutoPlanNew($db,$owner,$f,$action==='enable'?1:0);
    } catch(Throwable $e) { return false; }
    finally { try { mysqli_execute_query($db,'SELECT RELEASE_LOCK(?)',[$lock]); } catch(Throwable $ignored){} }
}
function acts_demo_auto_enable($db,array $session,array $f,string $confirm): bool
{
    return PHP_SAPI==='cli'&&acts_demo_auto_control($db,$session,'enable',$f,0,$confirm);
}

function acts_demo_auto_tick($db,array $session,int $id,?callable $marketFixture=null,?callable $orderFixture=null,?int $fixtureNow=null): array
{
    $deny=static fn(string $reason):array=>['state'=>$reason,'requested'=>false,'demo_only'=>true,'live'=>false];
    $env=getenv('ACTS_ENV');
    if (PHP_SAPI!=='cli'||!in_array($env,['local','test'],true)||
        ($env==='test'&&($marketFixture===null||$orderFixture===null))||
        ($env==='local'&&($marketFixture!==null||$orderFixture!==null||$fixtureNow!==null))||
        getenv('ACTS_ENABLE_DEMO_AUTOMATION')!=='1'||getenv('ACTS_ENABLE_DEMO_ORDERS')!=='1'||getenv('ACTS_ENABLE_DEMO_EXCHANGES')!=='1') { return $deny('AUTO_DISABLED'); }
    $name=(string)mysqli_fetch_row(mysqli_query($db,'SELECT DATABASE()'))[0];
    $lock='acts_demo_auto_'.substr(hash('sha256',$name.':'.$id),0,40);
    if ((int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT GET_LOCK(?,0)',[$lock]))[0]!==1) { return $deny('AUTO_BUSY'); }
    $providerLock=null;
    try {
        $plan=DemoAutoPlan($db,$id);
        if ($plan===null||(int)$plan['status']!==1||(int)$plan['user']!==($session['acts_user_id']??0)) { return $deny('PLAN_DISABLED'); }
        $owner=(int)$plan['user'];$provider=$plan['provider'];$symbol=$plan['symbol'];
        // Same named lock as the manual gateway. MySQL supports reentrant acquisition
        // on the same connection, preventing manual/concurrent plan races in the daily cap.
        $candidate='acts_demo_'.substr(hash('sha256',$name.':'.$provider),0,40);
        if ((int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT GET_LOCK(?,0)',[$candidate]))[0]!==1) { return $deny('PROVIDER_BUSY'); }
        $providerLock=$candidate;
        $plan=DemoAutoPlan($db,$id);
        if ($plan===null||(int)$plan['status']!==1||(int)$plan['user']!==$owner||$plan['provider']!==$provider||$plan['symbol']!==$symbol) { return $deny('PLAN_DISABLED'); }
        $now=$fixtureNow??(int)floor(microtime(true)*1000);
        $pending=mysqli_fetch_assoc(mysqli_execute_query($db,"SELECT client_id FROM app_demo_exchange_order
            WHERE user=? AND provider=? AND state<>'TERMINAL' AND status=1 ORDER BY id LIMIT 1",[$owner,$provider]));
        if ($pending!==null) {
            // Status-only recovery. Never retry a create and never create another order in this cycle.
            return acts_demo_gateway($db,$session,$provider,'status',$pending,$orderFixture)+['auto_recovery'=>true];
        }
        $version=acts_demo_auto_version($db,$session,(int)$plan['strategy_id']);
        if ($version===null) { return $deny('STRATEGY_NOT_APPROVED'); }
        if ((int)(RiskControl($db,'paper_entries')['status']??0)!==1) { return $deny('EMERGENCY_STOP'); }
        $market=acts_demo_market_candles($provider,$symbol,($marketFixture??'acts_demo_market_read')($provider,$symbol),$now);
        $signal=$market===null?null:acts_auto_paper_signal($market,$version);
        if ($signal===null) { return $deny('MARKET_UNVERIFIED'); }
        $candle=$signal['candle'];
        if (!DemoAutoPlanUpdate($db,$id,$owner,$candle,$signal['side']===null?'NO_SIGNAL':'SIGNAL_CHECKED')) { return $deny('DUPLICATE_CANDLE'); }
        if ($signal['side']===null) { return $deny('NO_SIGNAL'); }
        // Count all provider demo intents today (manual included), plus conservatively cap total submitted notional.
        $daily=mysqli_fetch_assoc(mysqli_execute_query($db,"SELECT COUNT(*) AS n,COALESCE(SUM(CAST(quantity AS DECIMAL(26,8))*CAST(limit_price AS DECIMAL(26,8))),0) AS spent
            FROM app_demo_exchange_order WHERE user=? AND provider=? AND status=1 AND created>=UTC_DATE()",[$owner,$provider]));
        if ((int)($daily['n']??999)>=(int)$plan['max_daily_attempts']) { return $deny('DAILY_ATTEMPT_LIMIT'); }
        $price=$market['closed_candles'][0]['close'];$q=acts_live_contract_quantity($plan['quantity']);$p=acts_live_contract_quantity($price);
        if ($q===null||$p===null||acts_live_cmp(acts_live_mul($q,$p),(string)$version['cap_minor'].str_repeat('0',14))>0) { return $deny('STRATEGY_ORDER_LIMIT'); }
        $rules=acts_paper_rule_current($db,$owner,'USDT');
        if ($rules===null) { return $deny('RISK_SETTINGS_MISSING'); }
        // Exact sum in fixed 16-decimal quote units, ignoring neither manual nor failed intents.
        $spent=(string)($daily['spent']??'');
        if (!preg_match('/\A[0-9]{1,30}(?:\.[0-9]{1,16})?\z/',$spent)) { return $deny('DAILY_EVIDENCE_UNVERIFIED'); }
        [$w,$f]=array_pad(explode('.',$spent,2),2,'');
        $total=acts_live_add($w.str_pad($f,16,'0'),acts_live_mul($q,$p));
        if (acts_live_cmp($total,(string)$rules['account_exposure_minor'].str_repeat('0',14))>0) { return $deny('DAILY_NOTIONAL_LIMIT'); }
        $current=DemoAutoPlan($db,$id);
        $currentVersion=acts_demo_auto_version($db,$session,(int)$plan['strategy_id']);
        if ($currentVersion===null||(int)($current['status']??0)!==1||
            (int)$current['strategy_id']!==(int)$plan['strategy_id']||$current['quantity']!==$plan['quantity']||
            (int)$current['max_daily_attempts']!==(int)$plan['max_daily_attempts']||
            acts_live_cmp(acts_live_mul($q,$p),(string)$currentVersion['cap_minor'].str_repeat('0',14))>0) { return $deny('PLAN_CHANGED'); }
        $client='acts-demo-'.substr(hash('sha256',"$provider:$owner:$id:$candle"),0,24);
        $entryRecheck=static function()use($db,$session,$id,$owner,$provider,$symbol,$plan,$version,$currentVersion,$candle,$q,$p,$fixtureNow):bool{
            $latest=DemoAutoPlan($db,$id);$v=acts_demo_auto_version($db,$session,(int)$plan['strategy_id']);
            $now=$fixtureNow??(int)floor(microtime(true)*1000);
            return $latest!==null&&(int)$latest['user']===$owner&&(int)$latest['status']===1&&$latest['provider']===$provider&&$latest['symbol']===$symbol&&
                (int)$latest['strategy_id']===(int)$plan['strategy_id']&&$latest['quantity']===$plan['quantity']&&
                (int)$latest['max_daily_attempts']===(int)$plan['max_daily_attempts']&&(int)$latest['last_candle_ms']===$candle&&
                $v!==null&&$v===$currentVersion&&$v===$version&&$now>=$candle+60000&&$now-$candle-60000<=120000&&
                acts_live_cmp(acts_live_mul($q,$p),(string)$v['cap_minor'].str_repeat('0',14))<=0;
        };
        return acts_demo_gateway($db,$session,$provider,'submit' ,['client_id'=>$client,'symbol'=>$symbol,'side'=>$signal['side'],
            'quantity'=>$plan['quantity'],'limit_price'=>$price],$orderFixture,$entryRecheck);
    } catch(Throwable $e) { return $deny('AUTO_REVIEW_REQUIRED'); }
    finally { try{if($providerLock!==null){mysqli_execute_query($db,'SELECT RELEASE_LOCK(?)',[$providerLock]);}mysqli_execute_query($db,'SELECT RELEASE_LOCK(?)',[$lock]);}catch(Throwable $ignored){} }
}
