<?php
declare(strict_types=1);
require_once __DIR__.'/demo_local_protection_gate.php';

// Explicit one-run read-only operator preview. Reuse the very same five
// capability observations to calculate the oldest FIFO lot's fixed SL/TP.
// No separate stale command or second snapshot, no reservation/consumption,
// no journal, no order. This is not a trailing-stop admission or permission.
function acts_demo_local_protection_preview($db,array $session,int $planId,string $confirm,?callable $fixture=null):array
{
    $deny=static fn(string $s,int $requests=0):array=>['state'=>$s,'read_requests'=>$requests,'execution_allowed'=>false,'live'=>false,
        'order_submitted'=>false,'trailing_execution_verified'=>false];
    $owner=$session['acts_user_id']??0;$env=getenv('ACTS_ENV');
    if(PHP_SAPI!=='cli'||!is_int($owner)||$owner<1||$planId<1||!acts_can($db,$session,'admin.status.view')||
        !acts_can($db,$session,'risk.control')||acts_api_source()!=='database'||!in_array($env,['local','test'],true)||
        ($env==='local'&&$fixture!==null)||($env==='test'&&$fixture===null)){return $deny('DENIED');}
    if($confirm!=='PREVIEW ONE READ-ONLY DEMO PROTECTION'){return $deny('CONFIRMATION_REQUIRED');}
    $name=(string)mysqli_fetch_row(mysqli_query($db,'SELECT DATABASE()'))[0];
    if($env==='test'&&($name!=='acts_test'||getenv('ACTS_DB_NAME')!=='acts_test')){return $deny('DENIED');}
    if(!acts_demo_capability_safe_posture($db)){return $deny('SAFE_READ_ONLY_POSTURE_REQUIRED');}
    $plan=DemoAutoPlan($db,$planId);
    if($plan===null||(int)$plan['user']!==$owner||(int)$plan['status']!==1||!acts_demo_provider($plan['provider'])||!acts_demo_symbol($plan['symbol'])||
        acts_demo_auto_version($db,$session,(int)$plan['strategy_id'])===null){return $deny('ENABLED_APPROVED_PLAN_REQUIRED');}
    $provider=$plan['provider'];$symbol=$plan['symbol'];$lock='acts_demo_'.substr(hash('sha256',$name.':'.$provider),0,40);
    if((int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT GET_LOCK(?,0)',[$lock]))[0]!==1){return $deny('BUSY');}
    $requests=0;
    try{
        if(DemoAutoPlan($db,$planId)!==$plan||!acts_demo_capability_safe_posture($db)){return $deny('STATE_CHANGED');}
        $probe=acts_demo_capability_probe($db,$session,$planId,'CHECK READ-ONLY DEMO CAPABILITIES',$fixture);
        $requests=$probe['read_requests'];
        if($probe['state']!=='READ_ONLY_CAPABILITIES_OBSERVED'){return $deny($probe['state'],$requests);}
        $row=DemoCapabilityReceipt($db,$owner,$provider,$symbol);
        $x=acts_demo_capability_receipt_verify($row,$owner,$provider,$symbol);
        if($x===null||(int)$row['id']!==$probe['receipt_id']||$x['plan_sha256']!==acts_demo_capability_plan_hash($plan)){
            return $deny('CAPABILITY_REVIEW_REQUIRED',$requests);}
        $fixtureMatch=static fn(array $g):bool=>$env==='test'&&$g['state']==='FIXTURE_NOT_LOCAL_CAPABILITY'&&($g['fixture_integrity_matched']??false)===true;
        $gate=acts_demo_local_protection_requirement($db,$session,$planId);
        if($gate['state']!=='LOCAL_READ_ONLY_EVIDENCE_MATCHED_NOT_AUTHORIZED'&&!$fixtureMatch($gate)){return $deny($gate['state'],$requests);}
        $position=acts_demo_protection_positions($db,$session,$provider,$symbol);
        if(($position['opening_sha256']??null)!==$x['opening_sha256']||($position['history_sha256']??null)!==$x['history_sha256']){
            return $deny('POSITION_EVIDENCE_REVIEW_REQUIRED',$requests);}
        if($position['state']!=='PROTECTION_LOTS_VERIFIED'){return $deny($position['state'],$requests);}
        $lot=$position['lots'][0];
        $now=(int)floor(microtime(true)*1000);$meta=$x['sources'][1]['body'];
        $fee=acts_demo_fee_rate($provider,$symbol,['status'=>200,'body'=>$x['sources'][2]['body']],$now,'sell');
        $band=acts_demo_band_bounds($provider,$symbol,$meta,['status'=>200,'body'=>$x['sources'][3]['body']],$now,'sell');
        $book=acts_demo_exit_book($provider,$symbol,['status'=>200,'body'=>$x['sources'][4]['body']],$now);
        if($fee===null||$band===null||$book===null){return $deny('CAPABILITY_STALE',$requests);}
        $v=acts_demo_exit_candidate($lot,$book,$fee,$x['matched_balances'],$symbol,$x['parsed']['filters'],$band);
        // Final lock-protected recheck after the FIFO replay. Any latest
        // receipt or exact plan/history change invalidates the entire preview.
        $again=acts_demo_local_protection_requirement($db,$session,$planId);
        if($again!==$gate||DemoCapabilityReceipt($db,$owner,$provider,$symbol)!==$row||acts_demo_protection_positions($db,$session,$provider,$symbol)!==$position){
            return $deny('STATE_OR_FRESHNESS_CHANGED',$requests);}
        // Recheck freshness after the second history scan, not just before.
        if(acts_demo_local_protection_requirement($db,$session,$planId)!==$gate){return $deny('STATE_OR_FRESHNESS_CHANGED',$requests);}
        if(!in_array($v['state'],['STOP_LOSS_THRESHOLD','TAKE_PROFIT_THRESHOLD','HOLD_THRESHOLD_NOT_REACHED'],true)){return $deny($v['state'],$requests);}
        return $deny('FIXED_PROTECTION_PREVIEW_ONLY',$requests)+['mode'=>$x['mode'],'receipt_id'=>(int)$row['id'],
            'observed_ms'=>$x['finished_ms'],'buy_order_id'=>$lot['buy_order_id'],'fixed_trigger'=>$v['state'],
            'candidate_quantity'=>$v['quantity'],'candidate_limit_price'=>$v['limit_price'],
            'net_quote'=>$v['net_quote'],'residual_quantity'=>$v['residual_quantity'],
            'trailing_rule_present'=>($lot['frozen_rule']['trailing']['trailing_bps']??0)>0];
    }catch(Throwable $e){return $deny('PROTECTION_PREVIEW_REVIEW_REQUIRED',$requests);}
    finally{mysqli_execute_query($db,'SELECT RELEASE_LOCK(?)',[$lock]);}
}
