<?php
declare(strict_types=1);
require_once __DIR__.'/../models/demo_trailing_rule.php';

// Missing rule is OFF; corrupt append chain denies new BUY. Settings only
// affect future BUY admission, never an existing lot.
function acts_demo_trailing_rule_chain($db,int $owner,string $provider,string $symbol):?array
{
    $rows=DemoTrailingRules($db,$owner,$provider,$symbol);
    if(count($rows)>500){return null;}
    $seq=0;$prev='';$at=0;$events=[];
    foreach($rows as $row){
        $seq++;
        if((int)$row['user']!==$owner||(int)$row['by']!==$owner||(int)$row['status']!==1||(int)$row['sequence_no']!==$seq||
            !hash_equals($row['evidence_sha256'],hash('sha256',$row['evidence_body']))){return null;}
        try{$r=json_decode($row['evidence_body'],true,16,JSON_THROW_ON_ERROR);}catch(Throwable $e){return null;}
        if(($r['version']??null)!=='demo_trailing_rule_v1'||($r['owner']??null)!==$owner||($r['provider']??null)!==$provider||
            ($r['symbol']??null)!==$symbol||($r['sequence']??null)!==$seq||($r['previous_sha256']??null)!==$prev||
            ($r['trailing_bps']??null)!==(int)$row['trailing_bps']||$r['trailing_bps']<0||$r['trailing_bps']>=10000||
            !is_int($r['event_ms']??null)||$r['event_ms']<$at||$r['event_ms']>(int)floor(microtime(true)*1000)||
            ($r['authorization']??null)!=='SET FUTURE DEMO TRAILING RULE'){return null;}
        $at=$r['event_ms'];$prev=$row['evidence_sha256'];
        $events[(int)$row['id']]=['rule_id'=>(int)$row['id'],'rule_sha256'=>$prev,'trailing_bps'=>$r['trailing_bps']];
    }
    return ['sequence'=>$seq,'last_sha256'=>$prev,'last_ms'=>$at,'events'=>$events,'latest'=>$events===[]?null:end($events)];
}
function acts_demo_trailing_rule_save($db,array $session,string $provider,string $symbol,int $bps,string $confirm):array
{
    $deny=static fn(string $s):array=>['state'=>$s,'execution_allowed'=>false,'live'=>false];
    if(PHP_SAPI!=='cli'||!in_array(getenv('ACTS_ENV'),['local','test'],true)||!is_int($session['acts_user_id']??null)||
        $session['acts_user_id']<1||!acts_demo_provider($provider)||!acts_demo_symbol($symbol)||$bps<0||$bps>=10000||
        !acts_can($db,$session,'admin.status.view')||!acts_can($db,$session,'risk.control')||acts_api_source()!=='database'){
        return $deny('DISABLED_OR_DENIED');}
    if($confirm!=='SET FUTURE DEMO TRAILING RULE'){return $deny('CONFIRMATION_REQUIRED');}
    $owner=$session['acts_user_id'];$name=(string)mysqli_fetch_row(mysqli_query($db,'SELECT DATABASE()'))[0];
    $lock='acts_demo_'.substr(hash('sha256',$name.':'.$provider),0,40);
    if((int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT GET_LOCK(?,0)',[$lock]))[0]!==1){return $deny('BUSY');}
    try{
        if((int)(RiskControl($db,'paper_entries')['status']??-1)!==0){return $deny('ENTRY_PAUSE_REQUIRED');}
        $chain=acts_demo_trailing_rule_chain($db,$owner,$provider,$symbol);
        if($chain===null||$chain['sequence']>=500){return $deny('RULE_EVIDENCE_REVIEW_REQUIRED');}
        $at=(int)floor(microtime(true)*1000);$seq=$chain['sequence']+1;
        $body=json_encode(['version'=>'demo_trailing_rule_v1','owner'=>$owner,'provider'=>$provider,'symbol'=>$symbol,
            'sequence'=>$seq,'previous_sha256'=>$chain['last_sha256'],'trailing_bps'=>$bps,'event_ms'=>$at,'authorization'=>$confirm],JSON_THROW_ON_ERROR);
        $id=DemoTrailingRuleNew($db,$owner,$provider,$symbol,$seq,$bps,$body,hash('sha256',$body));
        $after=acts_demo_trailing_rule_chain($db,$owner,$provider,$symbol);
        return $id>0&&($after['latest']['rule_id']??null)===$id?$deny('FUTURE_RULE_SAVED')+['trailing_bps'=>$bps]:$deny('RULE_EVIDENCE_REVIEW_REQUIRED');
    }catch(Throwable $e){return $deny('RULE_EVIDENCE_REVIEW_REQUIRED');}
    finally{mysqli_execute_query($db,'SELECT RELEASE_LOCK(?)',[$lock]);}
}
