<?php
declare(strict_types=1);
require_once __DIR__.'/auto_paper.php';
require_once __DIR__.'/paper_risk_rules.php';

// Owner-scoped bounded read-only evidence. No strategy evaluation against
// current market, no remote calls and no mutating/scheduler action.
function acts_paper_decision_report($db,array $session,?int $eventId=null):?array
{
    $owner=$session['acts_user_id']??null;
    if(!is_int($owner)||$owner<1||!acts_can($db,$session,'strategy.enable')||($eventId!==null&&$eventId<1)){return null;}
    mysqli_begin_transaction($db,MYSQLI_TRANS_START_READ_ONLY|MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
    try{
        if(!acts_can($db,$session,'strategy.enable')){mysqli_rollback($db);return null;}
        $sql='SELECT id,plan_id,strategy_id,pair,bucket_kind,bucket_ms,outcome,reason,side,fill_id,created_at,
            CASE WHEN OCTET_LENGTH(decision_body)<=8192 THEN decision_body ELSE NULL END AS decision_body,decision_sha256
            FROM app_auto_paper_event WHERE user=? AND status=4';
        $args=[$owner];
        if($eventId!==null){$sql.=' AND id=?';$args[]=$eventId;}
        $events=mysqli_fetch_all(mysqli_execute_query($db,$sql.' ORDER BY id DESC LIMIT 51',$args),MYSQLI_ASSOC);
        if($eventId!==null&&$events===[]){mysqli_rollback($db);return null;}
        $out=[];
        foreach(array_slice($events,0,50) as $e){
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
            $out[]=$e+['evidence_state'=>$state,'data_check'=>$proof['data_check']??'NOT_ATTESTED',
                'decision_context'=>$proof['context']??null,'fill_state'=>$fillState,'verified_simulated_fill'=>$fill];
        }
        mysqli_commit($db);
        return ['events'=>$out,'truncated'=>count($events)>50,'external_requests'=>0,'execution_allowed'=>false,'live'=>false];
    }catch(Throwable $e){mysqli_rollback($db);throw $e;}
}
