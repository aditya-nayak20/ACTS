<?php
declare(strict_types=1);
require_once __DIR__.'/demo_pilot.php';
require_once __DIR__.'/demo_wallet_reconciliation.php';
require_once __DIR__.'/demo_reconciliation_queue.php';

// Configuration diagnostic only. No HTTP, order, scheduler registration or database write.
function acts_demo_readiness($db,array $session):?array
{
    $owner=$session['acts_user_id']??0;
    if(!is_int($owner)||$owner<1||!acts_can($db,$session,'admin.status.view')||
        !acts_can($db,$session,'risk.control')){return null;}
    $flags=['demo_connections'=>getenv('ACTS_ENABLE_DEMO_EXCHANGES')==='1',
        'demo_orders'=>getenv('ACTS_ENABLE_DEMO_ORDERS')==='1',
        'demo_automation'=>getenv('ACTS_ENABLE_DEMO_AUTOMATION')==='1',
        'database_profiles'=>acts_api_source()==='database'];
    $stop=RiskControl($db,'paper_entries');
    $resumed=(int)($stop['status']??0)===1;
    $risk=acts_paper_rule_current($db,$owner,'USDT')!==null;
    $enabled=(int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT COUNT(*) FROM app_demo_auto_plan WHERE user=? AND status=1',[$owner]))[0];
    $result=['demo_only'=>true,'live'=>false,'external_requests'=>0,'flags'=>$flags,'paper_control_resumed'=>$resumed,
        'usdt_risk_rules_valid'=>$risk,'enabled_plan_count'=>$enabled,'provider_reports'=>[],
        'actual_account_connection_verified'=>false,'actual_balance_match_verified'=>false,'actual_scheduler_verified'=>false];
    foreach(['binance_testnet','bybit_demo'] as $provider){
        $profile=ApiProfile($db,$provider);$status=(int)($profile['status']??0);
        $profileState=$status!==1?'PROFILE_OFF_OR_MISSING':'PROFILE_NOT_VERIFIED';
        $digest=null;$baseline=false;
        if($status===1&&$flags['database_profiles']){
            try{
                $keys=acts_api_unseal($provider,$profile['encrypted_credentials']);
                if(!preg_match('/\A[A-Za-z0-9_-]{8,256}\z/',$keys['key'])||!preg_match('/\A[!-~]{8,512}\z/',$keys['secret'])){
                    throw new RuntimeException('Unsupported sandbox credential format.');
                }
                $digest=hash('sha256',$provider.':'.$keys['key']);
                unset($keys);
                $profileState='PROFILE_DECRYPTED_LOCAL_ONLY';
                $b=DemoWalletBaseline($db,$owner,$provider,$digest);
                $baseline=$b!==null&&acts_demo_wallet_scope_exclusive($db,$owner,$provider,$digest)&&acts_demo_wallet_baseline_data($b,true)!==null;
            }catch(Throwable $e){$profileState='PROFILE_UNREADABLE';}
        }
        $count=(int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT COUNT(*) FROM app_demo_auto_plan WHERE user=? AND provider=? AND status=1',[$owner,$provider]))[0];
        $plans=mysqli_fetch_all(mysqli_execute_query($db,'SELECT id,symbol,strategy_id,quantity,max_daily_attempts FROM app_demo_auto_plan
            WHERE user=? AND provider=? AND status=1 ORDER BY id LIMIT 13',[$owner,$provider]),MYSQLI_ASSOC);
        $rows=[];foreach($plans as $p){
            $q=acts_live_contract_quantity($p['quantity']);
            $ok=acts_demo_symbol($p['symbol'])&&$q!==null&&acts_live_u($q)!=='0'&&
                (int)$p['max_daily_attempts']>=1&&(int)$p['max_daily_attempts']<=5&&acts_demo_auto_version($db,$session,(int)$p['strategy_id'])!==null;
            $rows[]=['plan_id'=>(int)$p['id'],'symbol'=>$p['symbol'],'configuration_valid'=>$ok];
        }
        $open=(int)mysqli_fetch_row(mysqli_execute_query($db,"SELECT COUNT(*) FROM app_demo_exchange_order WHERE user=? AND provider=? AND status=1 AND state<>'TERMINAL'",[$owner,$provider]))[0];
        $pending=acts_demo_reconciliation_backlog($db,$owner,$provider);
        $last=mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT MAX(created_at) AS last_start,MAX(CASE WHEN status=4 THEN modified_at END) AS last_finish FROM app_demo_pilot_run WHERE user=? AND provider=?',[$owner,$provider]));
        $blocks=[];
        foreach($flags as $f=>$ok){if(!$ok){$blocks[]='FLAG_OFF_'.$f;}}
        if(!$resumed){$blocks[]='PAPER_CONTROL_PAUSED';}
        if(!$risk){$blocks[]='USDT_RISK_SETTINGS_MISSING';}
        if($profileState!=='PROFILE_DECRYPTED_LOCAL_ONLY'){$blocks[]=$profileState;}
        if(!$baseline){$blocks[]='CURRENT_ACCOUNT_OPENING_BASELINE_REQUIRED';}
        if($count===0){$blocks[]='NO_ENABLED_PROVIDER_PLANS';}
        if($enabled>12){$blocks[]='TOO_MANY_ENABLED_PLANS';}
        foreach($rows as $row){if(!$row['configuration_valid']){$blocks[]='ENABLED_PLAN_CONFIGURATION_REVIEW';break;}}
        if($open>0){$blocks[]='UNRESOLVED_ORDER_REVIEW_REQUIRED';}
        if($pending['pending']>0){$blocks[]='UNVERIFIED_TERMINAL_FILLS';}
        $result['provider_reports'][]=['provider'=>$provider,'state'=>$blocks===[]?'LOCAL_CHECKS_PASS_REMOTE_TESTS_REQUIRED':'LOCAL_CHECKS_PENDING',
            'profile'=>$profileState,'opening_baseline_valid'=>$baseline,'enabled_plans'=>$count,'plans'=>$rows,
            'unresolved_orders'=>$open,'terminal_fills_pending'=>$pending['pending'],'last_recorded_start_epoch'=>$last['last_start']===null?null:(int)$last['last_start'],
            'last_recorded_finish_epoch'=>$last['last_finish']===null?null:(int)$last['last_finish'],'blockers'=>$blocks];
    }
    return $result;
}
