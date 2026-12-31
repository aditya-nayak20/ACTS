<?php
declare(strict_types=1);
require_once __DIR__.'/auto_paper.php';
require_once __DIR__.'/paper_risk_rules.php';

// Owner-scoped bounded read-only evidence. No strategy evaluation against
// current market, no remote calls and no mutating/scheduler action.
function acts_paper_decision_report($db,array $session,?int $eventId=null,?array $filters=null):?array
{
    $owner=$session['acts_user_id']??null;
    if(!is_int($owner)||$owner<1||!acts_can($db,$session,'strategy.enable')||($eventId!==null&&$eventId<1)){return null;}
    $days=$filters['days']??7;$pair=$filters['pair']??'';$strategy=$filters['strategy']??0;
    if(!is_int($days)||!in_array($days,[1,7,15],true)||!is_string($pair)||($pair!==''&&!acts_market_pair_valid($pair))||
        !is_int($strategy)||$strategy<0){throw new InvalidArgumentException('Invalid decision filter.');}
    mysqli_begin_transaction($db,MYSQLI_TRANS_START_READ_ONLY|MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
    try{
        if(!acts_can($db,$session,'strategy.enable')){mysqli_rollback($db);return null;}
        $sql='SELECT id,plan_id,strategy_id,pair,bucket_kind,bucket_ms,outcome,reason,side,fill_id,created_at,
            CASE WHEN OCTET_LENGTH(decision_body)<=8192 THEN decision_body ELSE NULL END AS decision_body,decision_sha256
            FROM app_auto_paper_event WHERE user=? AND status=4';
        $args=[$owner];
        $choices=['pairs'=>[],'strategies'=>[]];
        if($eventId!==null){$sql.=' AND id=?';$args[]=$eventId;}
        else{
            // Filter recorded UTC timestamps, not simulated candle dates.
            $end=time()+1;$start=$end-$days*86400;
            $sql.=' AND created_at>=? AND created_at<?';array_push($args,$start,$end);
            if($pair!==''){$sql.=' AND pair=?';$args[]=$pair;}
            if($strategy>0){$sql.=' AND strategy_id=?';$args[]=$strategy;}
            $choices['pairs']=array_column(mysqli_fetch_all(mysqli_execute_query($db,'SELECT DISTINCT pair FROM app_auto_paper_event WHERE user=? AND status=4 ORDER BY pair LIMIT 100',[$owner]),MYSQLI_ASSOC),'pair');
            $choices['strategies']=array_column(mysqli_fetch_all(mysqli_execute_query($db,'SELECT DISTINCT strategy_id FROM app_auto_paper_event WHERE user=? AND status=4 ORDER BY strategy_id LIMIT 100',[$owner]),MYSQLI_ASSOC),'strategy_id');
        }
        $events=mysqli_fetch_all(mysqli_execute_query($db,$sql.' ORDER BY id DESC LIMIT 501',$args),MYSQLI_ASSOC);
        if($eventId!==null&&$events===[]){mysqli_rollback($db);return null;}
        $out=[];$complete=count($events)<=500;
        $wallets=PricedWallets($db,['owner'=>$owner,'summary'=>true]);$walletMatched=[];
        // A bounded current wallet snapshot, never a retrospective economic
        // or profit claim. If overflow/missing receipt, no reconciliation claim.
        if(count($wallets)<=50){foreach($wallets as $w){
            $policy=acts_priced_market_policy($w['pair']);
            $walletMatched[$w['pair']]=$policy!==null&&acts_priced_wallet_snapshot_issues($w,$policy)===[];
        }}
        $summary=['complete'=>$complete,'recorded_events'=>0,'evidence_counts'=>[],'verified_reason_counts'=>[],
            'verified_data_checks'=>[],'verified_setup_counts'=>[],'verified_mode_counts'=>[],
            'unique_verified_new_fills'=>0,'unique_current_wallet_matched_fills'=>0,
            'legacy_fill_links'=>0,'verified_replay_events'=>0,'fill_link_review_events'=>0,'groups'=>[]];
        $unique=[];$groups=[];
        foreach(array_slice($events,0,$complete?500:50) as $e){
            $proof=acts_paper_decision_verify($e,$owner);
            $state=$proof!==null?'SAVED_DECISION_EVIDENCE':(($e['decision_body']===null&&$e['decision_sha256']===null)?'LEGACY_INPUTS_NOT_RECORDED':'DECISION_EVIDENCE_REVIEW_REQUIRED');
            $fill=null;$fillState='NO_NEW_FILL';
            $isDup=$e['reason']==='ALREADY_SIMULATED'&&$e['outcome']==='no_trade';
            if($e['outcome']==='fill'||$isDup){
                $key=substr(hash('sha256','acts:paper:auto:'.$e['plan_id'].':'.$e['bucket_ms']),0,32);
                $row=mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT id,pair,side,strategy_id,auto_plan_id,priced_order_id,lots,
                    close_micros,candle_open_ms,observed_ms,notional_minor,fee_minor,released_cost_minor,created_at
                    FROM app_priced_fill WHERE user=? AND status=4 AND request_key=?',[$owner,$key]));
                $ok=$row!==null&&$e['bucket_kind']==='candle'&&$row['pair']===$e['pair']&&$row['side']===$e['side']&&
                    (int)$row['strategy_id']===(int)$e['strategy_id']&&(int)$row['auto_plan_id']===(int)$e['plan_id']&&
                    (int)$row['candle_open_ms']===(int)$e['bucket_ms']&&(int)$row['lots']===1&&$row['priced_order_id']===null&&
                    ($isDup?$e['fill_id']===null:(int)$row['id']===(int)$e['fill_id']);
                if($ok&&$proof!==null&&$e['outcome']==='fill'){
                    $s=$proof['context']['settlement']??[];
                    $quote=str_ends_with($e['pair'],'_INR')?'INR':'USDT';
                    $ok=($s['close_micros']??null)===(int)$row['close_micros']&&($s['observed_ms']??null)===(int)$row['observed_ms']&&
                        ($s['notional_minor']??null)===(int)$row['notional_minor']&&($s['fee_minor']??null)===(int)$row['fee_minor']&&
                        ($proof['context']['market']['closes'][0]['close_micros']??null)===(int)$row['close_micros']&&
                        is_array($s['risk_rules']??null)&&acts_paper_rule_validate($s['risk_rules'],$quote)===$s['risk_rules'];
                    if(!$ok){$state='DECISION_EVIDENCE_REVIEW_REQUIRED';$proof=null;}
                }
                if($ok&&$state!=='DECISION_EVIDENCE_REVIEW_REQUIRED'){
                    $fill=$row;$fillState=$isDup?'EXISTING_SIMULATED_FILL_NO_NEW_ORDER':'VERIFIED_SIMULATED_FILL_LINK';
                }else{$fillState='FILL_LINK_REVIEW_REQUIRED';}
            }
            // Raw body/hash and internal key never leave the service.
            unset($e['decision_body'],$e['decision_sha256'],$e['fill_id']);
            if($complete){
                $summary['recorded_events']++;
                $summary['evidence_counts'][$state]=($summary['evidence_counts'][$state]??0)+1;
                $groupKey=$e['pair'].'#'.$e['strategy_id'];
                $g=$groups[$groupKey]??['pair'=>$e['pair'],'strategy_id'=>(int)$e['strategy_id'],'recorded_events'=>0,
                    'verified_events'=>0,'verified_new_fills'=>0,'current_wallet_matched_fills'=>0,'replays'=>0,'review_events'=>0];
                $g['recorded_events']++;
                if($state==='SAVED_DECISION_EVIDENCE'){
                    $g['verified_events']++;
                    $summary['verified_reason_counts'][$e['reason']]=($summary['verified_reason_counts'][$e['reason']]??0)+1;
                    $data=$proof['data_check'];$summary['verified_data_checks'][$data]=($summary['verified_data_checks'][$data]??0)+1;
                    $mode=$proof['context']['mode'];$summary['verified_mode_counts'][$mode]=($summary['verified_mode_counts'][$mode]??0)+1;
                    $setup=$proof['context']['setup']??null;
                    if($setup!==null){$label='Strategy #'.$e['strategy_id'].' v'.$setup['version'].' '.$setup['signal_rule'];
                        $summary['verified_setup_counts'][$label]=($summary['verified_setup_counts'][$label]??0)+1;}
                    if($fillState==='VERIFIED_SIMULATED_FILL_LINK'&&!isset($unique[(int)$fill['id']])){
                        $unique[(int)$fill['id']]=true;$summary['unique_verified_new_fills']++;$g['verified_new_fills']++;
                        if($walletMatched[$e['pair']]??false){$summary['unique_current_wallet_matched_fills']++;$g['current_wallet_matched_fills']++;}
                    }
                    if($fillState==='EXISTING_SIMULATED_FILL_NO_NEW_ORDER'){$summary['verified_replay_events']++;$g['replays']++;}
                }else{$g['review_events']++;if($state==='LEGACY_INPUTS_NOT_RECORDED'&&$fillState==='VERIFIED_SIMULATED_FILL_LINK'){$summary['legacy_fill_links']++;}}
                if($fillState==='FILL_LINK_REVIEW_REQUIRED'){$summary['fill_link_review_events']++;}
                $groups[$groupKey]=$g;
            }
            if(count($out)<50){$out[]=$e+['evidence_state'=>$state,'data_check'=>$proof['data_check']??'NOT_ATTESTED',
                'decision_context'=>$proof['context']??null,'fill_state'=>$fillState,'verified_simulated_fill'=>$fill];}
        }
        $summary['groups']=array_values($groups);
        mysqli_commit($db);
        return ['events'=>$out,'truncated'=>count($events)>50,'summary'=>$complete?$summary:null,
            'summary_over_capacity'=>!$complete,'choices'=>$choices,'filters'=>['days'=>$days,'pair'=>$pair,'strategy'=>$strategy],'external_requests'=>0,'execution_allowed'=>false,'live'=>false];
    }catch(Throwable $e){mysqli_rollback($db);throw $e;}
}
