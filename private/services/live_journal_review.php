<?php
declare(strict_types=1);
require_once __DIR__.'/rbac.php';
require_once __DIR__.'/live_order_contract.php';

/* Read-only review of synthetic journal evidence. Never enables execution or retry. */
function acts_live_review_decimal(string $value): string
{
    $whole=ltrim(substr($value,0,16),'0');
    return ($whole===''?'0':$whole).'.'.substr($value,16);
}
function acts_live_review_observation(array $o): ?array
{
    foreach(['total','limit_price','remaining'] as $k){
        if(!is_string($o[$k]??null)||preg_match('/\A[0-9]{24}\z/',$o[$k])!==1){return null;}
    }
    return ['client_order_id'=>$o['client_order_id']??null,'id'=>$o['id']??null,
        'market'=>$o['market']??null,'side'=>$o['side']??null,'status'=>$o['status']??null,
        'order_type'=>'limit_order','total_quantity'=>acts_live_review_decimal($o['total']),
        'price_per_unit'=>acts_live_review_decimal($o['limit_price']),
        'remaining_quantity'=>acts_live_review_decimal($o['remaining']),'updated_at'=>$o['updated_at']??null];
}
function acts_live_review_history(array $intent,array $events): bool
{
    if(($intent['source']??null)!=='fixture'||(int)($intent['status']??0)!==1||$events===[]){return false;}
    $previous=null;$state='DRAFT';
    // Even draft-only records must contain a valid immutable intent.
    $probe=array_replace($intent,['id'=>'1','order_type'=>'limit_order','status'=>'init','remaining_quantity'=>$intent['total_quantity']??null,'updated_at'=>1]);
    if(acts_live_contract_observation($intent,$probe)===null){return false;}
    try {
        foreach($events as $i=>$event){
            if((string)$event['revision']!==(string)$i||(string)$event['user']!==(string)$intent['user']||
                (string)$event['intent_id']!==(string)$intent['id']||$event['source']!=='fixture'||(int)$event['status']!==1){return false;}
            $next=$event['observation_json']===null?null:json_decode($event['observation_json'],true,16,JSON_THROW_ON_ERROR);
            if($event['observation_json']!==null&&!is_array($next)){return false;}
            if($i===0){
                if($event['recovery_state']!=='DRAFT'||$next!==null){return false;}
                continue;
            }
            if($event['recovery_state']==='REVIEW_REQUIRED'){
                if($next!==$previous){return false;}
                $result=acts_live_contract_reconcile($intent,$previous,null);
            }else{
                if($next===null||($raw=acts_live_review_observation($next))===null){return false;}
                $result=acts_live_contract_reconcile($intent,$previous,$raw);
            }
            if($result['state']!==$event['recovery_state']||$result['observation']!==$next||
                ($state===$result['state']&&$previous===$next)){return false;}
            $previous=$next;$state=$result['state'];
        }
        $snapshot=$intent['observation_json']===null?null:json_decode($intent['observation_json'],true,16,JSON_THROW_ON_ERROR);
        return (string)$intent['revision']===(string)(count($events)-1)&&$intent['recovery_state']===$state&&
            $snapshot===$previous&&($intent['observation_json']===null||is_array($snapshot));
    }catch(Throwable $e){return false;}
}
function acts_live_journal_review($db,array $session): ?array
{
    mysqli_begin_transaction($db,MYSQLI_TRANS_START_READ_ONLY|MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
    try {
        if(!acts_can($db,$session,'admin.status.view')||!acts_can($db,$session,'risk.control')){
            mysqli_rollback($db);return null;
        }
        $owner=$session['acts_user_id'];
        $result=['mode'=>'FIXTURE_ONLY','execution_allowed'=>false,'retry_allowed'=>false,
            'state'=>'no_fixture_evidence','intents'=>0,'inconsistent'=>0,'review_required'=>0];
        $intents=mysqli_fetch_all(mysqli_execute_query($db,'SELECT * FROM app_live_order_intent WHERE user=? ORDER BY id LIMIT 101',[$owner]),MYSQLI_ASSOC);
        $events=mysqli_fetch_all(mysqli_execute_query($db,'SELECT * FROM app_live_order_event WHERE user=? ORDER BY intent_id,revision LIMIT 1001',[$owner]),MYSQLI_ASSOC);
        if(count($intents)>100||count($events)>1000){
            $result['state']='review_limit_exceeded';
        }else{
            $groups=[];
            foreach($events as $event){$groups[$event['intent_id']][]=$event;}
            $result['intents']=count($intents);
            foreach($intents as $intent){
                $id=$intent['id'];
                if(!acts_live_review_history($intent,$groups[$id]??[])){$result['inconsistent']++;}
                if($intent['recovery_state']!=='DRAFT'){$result['review_required']++;}
                unset($groups[$id]);
            }
            $result['inconsistent']+=count($groups);
            $result['state']=$result['inconsistent']>0?'inconsistent_history_review_required':
                ($intents===[]?'no_fixture_evidence':'fixture_history_consistent_review_required');
        }
        mysqli_commit($db);
        return $result;
    }catch(Throwable $e){mysqli_rollback($db);throw $e;}
}
