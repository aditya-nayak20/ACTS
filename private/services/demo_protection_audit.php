<?php
declare(strict_types=1);
require_once __DIR__.'/demo_protection_fixture_monitor.php';

// Read-only operator report under provider lock. Never calls transport,
// never prints key/digest/sealed credentials or raw account/fill evidence.
function acts_demo_audit_symbols($db,int $owner,string $provider):array
{
    $tables=['app_demo_exchange_order','app_demo_auto_plan','app_demo_protection_control','app_demo_protection_reservation',
        'app_demo_trailing_rule','app_demo_fixture_monitor','app_demo_fixture_job'];
    $parts=[];$params=[];
    foreach($tables as $table){$parts[]="SELECT symbol FROM $table WHERE user=? AND provider=?";$params[]=$owner;$params[]=$provider;}
    $rows=mysqli_fetch_all(mysqli_execute_query($db,'SELECT DISTINCT symbol FROM ('.implode(' UNION ALL ',$parts).') AS owned ORDER BY symbol LIMIT 13',$params),MYSQLI_ASSOC);
    return array_column($rows,'symbol');
}
function acts_demo_audit_state(mixed $v):string
{
    return is_string($v)&&preg_match('/\A[A-Z][A-Z0-9_]{0,100}\z/',$v)?$v:'EVIDENCE_REVIEW_REQUIRED';
}
function acts_demo_audit_reservation($db,int $owner,string $provider,string $symbol,int $id,?array $scope,int $now):array
{
    $out=['reservation_id'=>$id,'state'=>'RESERVATION_EVIDENCE_REVIEW_REQUIRED','generation'=>'UNVERIFIED','trigger'=>null,'client_id'=>null,'reserved_ms'=>null,'journal_state'=>null,'fixture_only'=>false];
    try{
        $p=acts_demo_protection_reservation_read($db,$owner,$provider,$symbol,$id);
        if($p===null){return $out;}
        $r=$p['row'];$x=$p['body'];
        $out=array_replace($out,['trigger'=>acts_demo_audit_state($x['trigger']),'client_id'=>$r['client_id'],'reserved_ms'=>$x['reserved_ms'],
            'generation'=>$scope===null?'CURRENT_PROFILE_UNAVAILABLE':($scope===$x['scope']?'CURRENT':'EARLIER_REVIEW_REQUIRED')]);
        $c=DemoProtectionConsumption($db,$owner,$id);
        $order=DemoExchangeOrder($db,$owner,$provider,$r['client_id']);
        if($c===null){
            $out['state']=$order!==null?'UNEXPECTED_JOURNAL_REVIEW_REQUIRED':($now-$x['reserved_ms']>60000?'EXPIRED_UNCONSUMED_REVIEW':'RESERVED_NOT_AUTHORIZED');
            return $out;
        }
        if(!acts_demo_protection_consumption_verified($c,$owner,$id)){return array_replace($out,['state'=>'CONSUMPTION_EVIDENCE_REVIEW_REQUIRED']);}
        $body=json_decode($c['evidence_body'],true,32,JSON_THROW_ON_ERROR);
        if($body['scope']!==$x['scope']||$body['reservation_sha256']!==$r['evidence_sha256']||$body['trigger']!==$x['trigger']||
            $body['quantity']!==$x['quantity']||$body['limit_price']!==$x['limit_price']){
            $out['state']='CONSUMPTION_EVIDENCE_REVIEW_REQUIRED';return $out;}
        if($c['state']==='ABANDONED_NOT_SUBMITTED'){
            $out['state']=$order===null?'ABANDONED_NOT_SUBMITTED':'UNEXPECTED_JOURNAL_REVIEW_REQUIRED';return $out;}
        $obs=DemoExitObservation($db,$owner,(int)$c['observation_id']);
        $v=acts_demo_exit_observation_verify($obs,$owner,$provider,$symbol,$r['key_digest'],$body['event_ms'],true);
        if($v===null||$obs['evidence_sha256']!==$body['observation_sha256']||$v['quantity']!==$body['quantity']||$v['limit_price']!==$body['limit_price']){
            $out['state']='CONSUMPTION_EVIDENCE_REVIEW_REQUIRED';return $out;}
        $o=json_decode($obs['evidence_body'],true,32,JSON_THROW_ON_ERROR);
        if($o['history_sha256']!==$x['history_sha256']||$o['opening_sha256']!==$x['opening_sha256']||$o['lot']!==$p['original']['lot']){
            $out['state']='CONSUMPTION_EVIDENCE_REVIEW_REQUIRED';return $out;}
        if($x['trigger']==='TRAILING_THRESHOLD'){
            if(!isset($body['trailing']['sequence'])||acts_demo_trailing_sample_binding($db,$owner,$provider,$symbol,$r['key_digest'],$obs,$o,$v,$body['trailing']['sequence'])!==$body['trailing']||
                !acts_demo_trailing_binding_continues($x['trailing'],$body['trailing'])){
                $out['state']='CONSUMPTION_EVIDENCE_REVIEW_REQUIRED';return $out;}
        }elseif($v['state']!==$x['trigger']){$out['state']='CONSUMPTION_EVIDENCE_REVIEW_REQUIRED';return $out;}
        $out['state']=$now-$x['reserved_ms']>60000?'CONSUMED_EXPIRED_REVIEW':'CONSUMED_NOT_SUBMITTED';
        $j=mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT * FROM app_demo_fixture_job WHERE user=? AND consumption_id=?',[$owner,$c['id']]));
        $link=DemoProtectionFixtureSubmit($db,$owner,(int)$c['id']);
        if($link!==null||$order!==null){
            $out['fixture_only']=$link!==null;
            $out['state']='JOURNAL_LINK_REVIEW_REQUIRED';
            if($link!==null&&$order!==null&&$j!==null){
                $jb=acts_demo_fixture_job_body($j,$owner);
                if($jb!==null&&acts_demo_fixture_scheduler_order($db,$j,$jb)===$order){
                    $out['journal_state']=acts_demo_audit_state($order['state']);
                    $out['state']=$order['state']==='TERMINAL'?'FIXTURE_TERMINAL':'FIXTURE_STATUS_ONLY';
                }
            }elseif($link!==null&&$order!==null){
                // A direct explicit fixture attempt (no scheduler job) is
                // still fixture only; never infer successful exchange access.
                $lb=json_decode($link['evidence_body'],true,32,JSON_THROW_ON_ERROR);
                if(hash_equals($link['evidence_sha256'],hash('sha256',$link['evidence_body']))&&($lb['mode']??null)==='TEST_FIXTURE_ONLY'&&
                    (int)$link['order_id']===(int)$order['id']&&$link['client_id']===$order['client_id']&&
                    ($lb['consumption_sha256']??null)===$c['evidence_sha256']&&($lb['reservation_sha256']??null)===$r['evidence_sha256']){
                    $out['journal_state']=acts_demo_audit_state($order['state']);$out['state']='FIXTURE_DIRECT_JOURNAL';
                }
            }
        }elseif($j!==null){$out['fixture_only']=true;$out['state']='FIXTURE_QUEUED_NOT_SUBMITTED';}
        return $out;
    }catch(Throwable $e){return $out;}
}
function acts_demo_audit_job($db,int $owner,array $j,?array $scope,int $now):array
{
    $out=['id'=>(int)$j['id'],'state'=>'QUEUE_EVIDENCE_REVIEW_REQUIRED','generation'=>'UNVERIFIED','due_ms'=>(int)$j['due_ms'],'phase'=>null,'submit_count'=>null,'cancel_count'=>null];
    try{
        $x=acts_demo_fixture_job_body($j,$owner);$c=$x===null?null:acts_demo_fixture_job_chain($db,$j);
        if($c===null){return $out;}
        $out['generation']=$scope===null?'CURRENT_PROFILE_UNAVAILABLE':($scope===$x['scope']?'CURRENT':'EARLIER_REVIEW_REQUIRED');
        $out['phase']=$c['phase'];$out['submit_count']=$c['submit'];$out['cancel_count']=$c['cancel'];
        if($c['submit']===0){$out['state']=$c['phase']==='EXPIRED'||$now>=$x['expires_ms']?'QUEUE_EXPIRED_REVIEW':'QUEUED_FIXTURE_ONLY';}
        elseif($c['phase']==='REVIEW_NO_JOURNAL'){$out['state']='NO_JOURNAL_REVIEW_NO_RETRY';}
        else{
            $r=acts_demo_fixture_scheduler_order($db,$j,$x);
            $out['state']=$r===null?'JOURNAL_LINK_REVIEW_REQUIRED':($c['phase']==='RECONCILED'?'FIXTURE_RECONCILED':($r['state']==='TERMINAL'?'FIXTURE_FILL_REVIEW':'FIXTURE_STATUS_ONLY'));
        }
        return $out;
    }catch(Throwable $e){return $out;}
}
function acts_demo_audit_monitor($db,int $owner,array $m,?array $scope,int $now):array
{
    $out=['id'=>(int)$m['id'],'state'=>'MONITOR_EVIDENCE_REVIEW_REQUIRED','generation'=>'UNVERIFIED','cycles'=>null,'max_cycles'=>null,
        'interval_seconds'=>null,'gap'=>null,'next_due_ms'=>null,'queue_one'=>null];
    try{
        $x=acts_demo_fixture_monitor_body($m,$owner);$c=$x===null?null:acts_demo_fixture_monitor_chain($db,$m,$x);
        if($c===null){return $out;}
        $out=array_replace($out,['generation'=>$scope===null?'CURRENT_PROFILE_UNAVAILABLE':($scope===$x['scope']?'CURRENT':'EARLIER_REVIEW_REQUIRED'),
            'cycles'=>$c['cycles'],'max_cycles'=>$x['max_cycles'],'interval_seconds'=>$x['interval_seconds'],'gap'=>$c['gap'],
            'next_due_ms'=>$c['terminal']?null:$c['due_ms'],'queue_one'=>$x['queue_one']]);
        if($c['terminal']){
            $last=DemoFixtureMonitorEvent($db,$owner,(int)$m['id'],$c['sequence']);$body=json_decode($last['evidence_body'],true,32,JSON_THROW_ON_ERROR);
            $out['state']=acts_demo_audit_state($body['result']['state']??'MONITOR_CLOSED');
        }elseif($out['generation']!=='CURRENT'){$out['state']='PROFILE_GENERATION_REVIEW_REQUIRED';}
        elseif($c['last']==='START'){$out['state']='INTERRUPTED_REVIEW_NO_RETRY';}
        elseif($c['gap']){$out['state']='COVERAGE_GAP_QUEUE_BLOCKED';}
        elseif($now>$c['due_ms']+$x['lag_seconds']*1000){$out['state']='CADENCE_LATE_REVIEW_REQUIRED';}
        else{$out['state']='MONITOR_ACTIVE_FIXTURE_ONLY';}
        return $out;
    }catch(Throwable $e){return $out;}
}
function acts_demo_protection_audit($db,array $session):?array
{
    $owner=$session['acts_user_id']??0;
    if(!is_int($owner)||$owner<1||!acts_can($db,$session,'admin.status.view')||!acts_can($db,$session,'risk.control')){return null;}
    $now=(int)floor(microtime(true)*1000);$name=(string)mysqli_fetch_row(mysqli_query($db,'SELECT DATABASE()'))[0];
    $result=['mode'=>'READ_ONLY_DB_AUDIT','checked_ms'=>$now,'external_requests'=>0,'execution_allowed'=>false,'live'=>false,
        'actual_protection_execution_verified'=>false,'actual_account_access_verified'=>false,'fixture_worker_available'=>getenv('ACTS_ENV')==='test'&&$name==='acts_test',
        'blockers'=>['PROTECTION_SUBMISSION_TEST_FIXTURE_ONLY','ACTUAL_PROVIDER_ACCESS_AND_FEE_FILTERS_UNVERIFIED','LOCAL_PROTECTIVE_SCHEDULER_AND_PILOT_PENDING','LIVE_OFF'],
        'providers'=>[]];
    foreach(['binance_testnet','bybit_demo'] as $provider){
        $report=['provider'=>$provider,'profile'=>'PROFILE_OFF_OR_MISSING','profile_revision'=>null,'account_scope'=>'NOT_VERIFIED','symbols'=>[],'symbols_truncated'=>false];
        $lock='acts_demo_'.substr(hash('sha256',$name.':'.$provider),0,40);
        if((int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT GET_LOCK(?,0)',[$lock]))[0]!==1){$report['profile']='BUSY_RECHECK';$result['providers'][]=$report;continue;}
        try{
            $scope=null;
            if(acts_api_source()==='database'){
                try{$scope=acts_demo_protection_scope($db,$provider);}catch(Throwable $e){$report['profile']='PROFILE_UNREADABLE';}
            }
            if($scope!==null){
                $report['profile']='LOCAL_PROFILE_DECRYPTED_ONLY';$report['profile_revision']=$scope['profile_revision'];
                $report['account_scope']=acts_demo_wallet_scope_exclusive($db,$owner,$provider,$scope['key_digest'])?'OWNER_LOCAL_SCOPE_EXCLUSIVE':'ACCOUNT_SCOPE_REVIEW_REQUIRED';
            }
            $symbols=acts_demo_audit_symbols($db,$owner,$provider);$report['symbols_truncated']=count($symbols)>12;
            foreach(array_slice($symbols,0,12) as $symbol){
                if(!acts_demo_symbol($symbol)){$report['symbols'][]=['symbol'=>'INVALID_SAVED_SYMBOL','position'=>'REVIEW_REQUIRED'];continue;}
                $s=['symbol'=>$symbol,'reservation_control'=>'OFF_OR_UNVERIFIED','preparation_control'=>'OFF_OR_UNVERIFIED',
                    'position'=>'NOT_VERIFIED','lot'=>null,'trailing'=>null,'observations'=>null,'reservations'=>[],'queue'=>[],'monitors'=>[],'truncated'=>[]];
                if($scope!==null&&$report['account_scope']==='OWNER_LOCAL_SCOPE_EXCLUSIVE'){
                    $rc=acts_demo_protection_control_chain($db,$owner,$provider,$symbol,$scope);
                    if($rc===null){$s['reservation_control']='EVIDENCE_REVIEW_REQUIRED';}
                    elseif($rc['enabled']){
                        $s['reservation_control']='RESERVATIONS_ON_NOT_EXECUTION';
                        $es=$scope+['reservation_control_id'=>(int)$rc['latest']['id'],'reservation_control_sha256'=>$rc['latest']['evidence_sha256']];
                        $ec=acts_demo_execution_control_chain($db,$owner,$provider,$symbol,$es);
                        $s['preparation_control']=$ec===null?'EVIDENCE_REVIEW_REQUIRED':($ec['enabled']?'PREPARATION_ON_NOT_EXECUTION':'OFF');
                    }else{$s['reservation_control']='OFF';}
                    $pos=acts_demo_protection_positions($db,$session,$provider,$symbol);$s['position']=acts_demo_audit_state($pos['state']);
                    if($pos['state']==='PROTECTION_LOTS_VERIFIED'){
                        $lot=$pos['lots'][0];$s['lot']=['buy_order_id'=>$lot['buy_order_id'],'lot_count'=>count($pos['lots']),'open_quantity'=>$lot['open_quantity'],'open_cost'=>$lot['open_cost'],
                            'stop_loss_bps'=>$lot['frozen_rule']['stop_loss_bps'],'take_profit_bps'=>$lot['frozen_rule']['take_profit_bps'],
                            'trailing_bps'=>$lot['frozen_rule']['trailing']['trailing_bps']??null];
                        $rule=$lot['frozen_rule']['trailing']??null;
                        $s['trailing']=['state'=>'TRAILING_NOT_FROZEN_OR_OFF','sample_count'=>0,'sampled_peak'=>null,'last_sample_ms'=>null,'continuous_coverage'=>false];
                        if($rule!==null&&$rule['trailing_bps']>0){
                            $base=DemoWalletBaseline($db,$owner,$provider,$scope['key_digest']);
                            $h=$base===null?null:acts_demo_wallet_history($db,$owner,$provider,$scope['key_digest'],$base,true,$symbol,true);
                            $rules=acts_demo_trailing_rule_chain($db,$owner,$provider,$symbol);
                            $chain=$h===null||$h['state']!=='EXPECTED_BALANCES_VERIFIED'||($rules['events'][$rule['rule_id']]??null)!==$rule?null:
                                acts_demo_trailing_sample_chain($db,$owner,$provider,$symbol,$scope['key_digest'],$lot,$base,$h);
                            if($chain===null){$s['trailing']['state']='TRAILING_HISTORY_REVIEW_REQUIRED';}
                            elseif($chain['count']===0){$s['trailing']['state']='NO_SAMPLED_PEAK';}
                            else{$s['trailing']=array_replace($s['trailing'],['state'=>'SAMPLED_PEAK_VERIFIED_NOT_CONTINUOUS','sample_count'=>$chain['count'],
                                'sampled_peak'=>acts_demo_fill_decimal($chain['peak'],8),'last_sample_ms'=>$chain['last_ms']]);}
                        }
                    }
                    $o=mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT id,observed_ms FROM app_demo_exit_observation WHERE user=? AND provider=? AND symbol=? AND key_digest=? ORDER BY id DESC LIMIT 1',
                        [$owner,$provider,$symbol,$scope['key_digest']]));
                    if($o!==null){
                        $row=DemoExitObservation($db,$owner,(int)$o['id']);$historical=acts_demo_exit_observation_verify($row,$owner,$provider,$symbol,$scope['key_digest'],(int)$o['observed_ms'],true);
                        $fresh=acts_demo_exit_observation_verify($row,$owner,$provider,$symbol,$scope['key_digest'],$now,true);
                        $ob=$historical===null?null:json_decode($row['evidence_body'],true,32,JSON_THROW_ON_ERROR);
                        $current=$ob!==null&&($ob['version']??null)==='demo_exit_observation_v3'&&$ob['profile_id']===$scope['profile_id']&&
                            $ob['profile_revision']===$scope['profile_revision']&&$ob['profile_seal_sha256']===$scope['profile_seal_sha256'];
                        $s['observations']=['id'=>(int)$o['id'],'observed_ms'=>(int)$o['observed_ms'],'state'=>$historical===null?'EVIDENCE_REVIEW_REQUIRED':
                            (!$current?'EARLIER_PROFILE_REVIEW_REQUIRED':($fresh===null?'HISTORICAL_ONLY_STALE':'FRESH_STORED_OBSERVATION_ONLY'))];
                    }
                }
                foreach(['reservations'=>'app_demo_protection_reservation','queue'=>'app_demo_fixture_job','monitors'=>'app_demo_fixture_monitor'] as $key=>$table){
                    $rows=mysqli_fetch_all(mysqli_execute_query($db,"SELECT * FROM $table WHERE user=? AND provider=? AND symbol=? ORDER BY id DESC LIMIT 6",[$owner,$provider,$symbol]),MYSQLI_ASSOC);
                    $s['truncated'][$key]=count($rows)>5;
                    foreach(array_slice($rows,0,5) as $r){$s[$key][]=match($key){
                        'reservations'=>acts_demo_audit_reservation($db,$owner,$provider,$symbol,(int)$r['id'],$scope,$now),
                        'queue'=>acts_demo_audit_job($db,$owner,$r,$scope,$now),
                        default=>acts_demo_audit_monitor($db,$owner,$r,$scope,$now)};}
                }
                $report['symbols'][]=$s;
            }
        }catch(Throwable $e){$report['profile']='AUDIT_REVIEW_REQUIRED';}
        finally{mysqli_execute_query($db,'SELECT RELEASE_LOCK(?)',[$lock]);}
        $result['providers'][]=$report;
    }
    return $result;
}
