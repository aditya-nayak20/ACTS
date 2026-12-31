<?php
declare(strict_types=1);
require_once __DIR__.'/demo_capability_receipt.php';
require_once __DIR__.'/demo_pnl.php';
require_once __DIR__.'/demo_order_provenance.php';

// Snapshot-only advisory evidence. The current credential is NOT decrypted:
// bind a latest successful exact-plan capability receipt to current profile
// metadata/seal, then independently reconstruct its owner/account history.
// Only future journals bind creation mode/revision. A same-key re-enable
// can NOT prove earlier orders occurred in that revision.
function acts_live_demo_account_evidence($db,array $session,string $provider,array $plans):?array
{
    $owner=$session['acts_user_id']??0;$env=getenv('ACTS_ENV');
    if(!is_int($owner)||$owner<1||!acts_demo_provider($provider)||!acts_can($db,$session,'admin.status.view')||
        !acts_can($db,$session,'risk.control')){return null;}
    $deny=static fn(string $s):array=>['state'=>$s,'receipt_mode'=>null,'receipt_observed_ms'=>null,
        'account_history_matched'=>false,'current_key_pnl_records_match'=>false,'current_key_disposal_present'=>false,
        'current_revision_order_provenance_verified'=>false,'order_creation_scope_counts'=>[],'actual_local_receipt_matched'=>false,
        'actual_current_remote_balance_verified'=>false,'checked_orders'=>0,'groups'=>[],
        'external_requests'=>0,'execution_allowed'=>false,'live'=>false];
    if(!$plans||count($plans)>12||!array_is_list($plans)||!in_array($env,['local','test'],true)||acts_api_source()!=='database'){
        return $deny('CURRENT_ENABLED_PLAN_REQUIRED');}
    try{
        $profile=mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT id,status,profile_revision,SHA2(encrypted_credentials,256) AS seal
            FROM app_api_profile WHERE user=0 AND provider=?',[$provider]));
        if(!$profile||(int)$profile['status']!==1){return $deny('PROFILE_METADATA_REQUIRED');}
        $digest=null;$baseline=null;$mode=null;$latestAt=null;$planSymbols=[];
        foreach($plans as $p){
            $plan=DemoAutoPlan($db,(int)($p['id']??0));
            if($plan===null||(int)$plan['user']!==$owner||(int)$plan['status']!==1||$plan['provider']!==$provider||
                !acts_demo_symbol($plan['symbol'])||acts_demo_auto_version($db,$session,(int)$plan['strategy_id'])===null){
                return $deny('CURRENT_ENABLED_PLAN_REQUIRED');}
            $symbol=$plan['symbol'];if(isset($planSymbols[$symbol])){return $deny('CURRENT_ENABLED_PLAN_REQUIRED');}
            $planSymbols[$symbol]=true;
            $row=DemoCapabilityReceipt($db,$owner,$provider,$symbol);
            if($row===null){return $deny('CURRENT_CAPABILITY_REQUIRED');}
            $x=acts_demo_capability_receipt_verify($row,$owner,$provider,$symbol);
            if($x===null){return $deny('CAPABILITY_INTEGRITY_REVIEW_REQUIRED');}
            if($x['state']!=='READ_ONLY_CAPABILITIES_OBSERVED'){return $deny('LATEST_CAPABILITY_FAILED');}
            if($x['version']!=='demo_capability_receipt_v2'||$x['plan_id']!==(int)$plan['id']||
                $x['plan_sha256']!==acts_demo_capability_plan_hash($plan)){return $deny('CURRENT_EXACT_PLAN_RECEIPT_REQUIRED');}
            $scope=$x['scope'];
            if((int)$profile['id']!==$scope['profile_id']||(int)$profile['profile_revision']!==$scope['profile_revision']||
                $profile['seal']!==$scope['profile_seal_sha256']){return $deny('CURRENT_PROFILE_RECEIPT_REQUIRED');}
            if(($env==='local'&&$x['mode']!=='LOCAL_READ_ONLY')||($env==='test'&&$x['mode']!=='TEST_FIXTURE_ONLY')){
                return $deny('CAPABILITY_MODE_REVIEW_REQUIRED');}
            if(($digest!==null&&$digest!==$scope['key_digest'])||!acts_demo_wallet_scope_exclusive($db,$owner,$provider,$scope['key_digest'])){
                return $deny('ACCOUNT_SCOPE_REVIEW_REQUIRED');}
            $digest=$scope['key_digest'];$mode=$x['mode'];
            $base=DemoWalletBaseline($db,$owner,$provider,$digest);
            if($base===null||($baseline!==null&&$baseline!==$base)||acts_demo_wallet_baseline_data($base,true)===null||
                $base['evidence_sha256']!==$x['opening_sha256']){return $deny('CURRENT_OWNER_BASELINE_REVIEW_REQUIRED');}
            $baseline=$base;
            $history=acts_demo_wallet_history($db,$owner,$provider,$digest,$baseline,true,$symbol,true);
            if($history['state']!=='EXPECTED_BALANCES_VERIFIED'||$history['history_sha256']!==$x['history_sha256']||
                acts_demo_capability_hash_balances($history['expected'])!==$x['expected_balances_sha256']){
                return $deny('CURRENT_ACCOUNT_HISTORY_CHANGED');}
            $latestAt=$latestAt===null?$x['finished_ms']:min($latestAt,$x['finished_ms']);
        }
        $history=acts_demo_wallet_history($db,$owner,$provider,$digest,$baseline,true,null,true);
        if($history['state']!=='EXPECTED_BALANCES_VERIFIED'){return $deny('CURRENT_ACCOUNT_HISTORY_CHANGED');}
        $pairs=[];$creationCounts=[];$allCurrent=$history['position_rows']!==[]&&$mode==='LOCAL_READ_ONLY';
        foreach($history['position_rows'] as $r){
            $pairs[$r['symbol']][]=$r;
            $classification=acts_demo_order_creation_scope_classify($r,$profile,$baseline['evidence_sha256'],$mode);
            $creationCounts[$classification]=($creationCounts[$classification]??0)+1;
            if($classification!=='CURRENT_LOCAL_JOURNAL_ONLY'){$allCurrent=false;}
        }
        ksort($creationCounts,SORT_STRING);
        $groups=[];$allMatched=$pairs!==[];$disposal=false;
        foreach($pairs as $symbol=>$orders){
            // Cross-symbol base fees and duplicate execution IDs cannot be
            // ignored by grouping; replay all current-key rows for each pair.
            $inventory=acts_demo_wallet_sell_inventory($symbol,$history['position_rows']);
            $pnl=acts_demo_pnl_pair($symbol,$orders);
            $open=acts_demo_fill_units($pnl['open_quantity']??null);
            if($inventory===null||$pnl['state']!=='MATCHED_ACTS_FILLS_ONLY'||$open===null||
                acts_live_cmp($open,$inventory['tracked_base_units'])!==0){
                $allMatched=false;$groups[]=['symbol'=>$symbol,'state'=>'CURRENT_KEY_PNL_REVIEW_REQUIRED'];continue;}
            $sold=acts_demo_fill_units($pnl['disposed_quantity']);
            // A disposal in a disabled/other pair does not satisfy an active
            // pair's pilot. No aggregate historical disposal can be promoted.
            if(isset($planSymbols[$symbol])&&$sold!==null&&acts_live_u($sold)!=='0'){$disposal=true;}
            $groups[]=['symbol'=>$symbol,'state'=>'CURRENT_KEY_HISTORICAL_FILLS_ONLY','open_quantity'=>$pnl['open_quantity'],
                'open_cost'=>$pnl['open_cost'],'realized_pnl'=>$pnl['realized_pnl'],'disposed_quantity'=>$pnl['disposed_quantity']];
        }
        $result=$deny($mode==='TEST_FIXTURE_ONLY'?'FIXTURE_ACCOUNT_HISTORY_MATCHED_NOT_LOCAL':'LOCAL_RECEIPT_HISTORY_MATCHED_NOT_CURRENT_BALANCE');
        return array_replace($result,['receipt_mode'=>$mode,'receipt_observed_ms'=>$latestAt,'account_history_matched'=>true,
            'current_key_pnl_records_match'=>$allMatched,'current_key_disposal_present'=>$allMatched&&$disposal,
            'current_revision_order_provenance_verified'=>$allCurrent,'order_creation_scope_counts'=>$creationCounts,
            'actual_local_receipt_matched'=>$mode==='LOCAL_READ_ONLY','checked_orders'=>$history['checked_orders'],'groups'=>$groups]);
    }catch(Throwable $e){return $deny('CURRENT_ACCOUNT_EVIDENCE_REVIEW_REQUIRED');}
}
