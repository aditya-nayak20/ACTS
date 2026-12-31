<?php
declare(strict_types=1);
require_once __DIR__.'/demo_protection_fixture_execute.php';
require_once __DIR__.'/../models/demo_fixture_job.php';
require_once __DIR__.'/../models/demo_fixture_job_event.php';

function acts_demo_fixture_scheduler_allowed($db,array $session):bool
{
    return PHP_SAPI==='cli'&&getenv('ACTS_ENV')==='test'&&getenv('ACTS_DB_NAME')==='acts_test'&&
        mysqli_fetch_row(mysqli_query($db,'SELECT DATABASE()'))[0]==='acts_test'&&acts_api_source()==='database'&&
        is_int($session['acts_user_id']??null)&&$session['acts_user_id']>0&&
        acts_can($db,$session,'admin.status.view')&&acts_can($db,$session,'risk.control');
}
function acts_demo_fixture_job_body(array $j,int $owner):?array
{
    if((int)$j['user']!==$owner||(int)$j['by']!==$owner||(int)$j['status']!==1||
        !hash_equals($j['evidence_sha256'],hash('sha256',$j['evidence_body']))){return null;}
    try{$x=json_decode($j['evidence_body'],true,32,JSON_THROW_ON_ERROR);}catch(Throwable $e){return null;}
    if(($x['version']??null)!=='demo_fixture_job_v1'||($x['owner']??null)!==$owner||($x['provider']??null)!==$j['provider']||
        ($x['symbol']??null)!==$j['symbol']||($x['reservation']??null)!==(int)$j['reservation_id']||
        ($x['consumption']??null)!==(int)$j['consumption_id']||($x['due_ms']??null)!==(int)$j['due_ms']||
        !is_int($x['queued_ms']??null)||$x['due_ms']<$x['queued_ms']||$x['due_ms']-$x['queued_ms']>15000||
        !is_int($x['poll_seconds']??null)||$x['poll_seconds']<1||$x['poll_seconds']>30||
        !is_int($x['cancel_after_seconds']??null)||$x['cancel_after_seconds']<0||$x['cancel_after_seconds']>3600||
        !is_int($x['expires_ms']??null)||$x['expires_ms']<$x['due_ms']||
        ($x['authorization']??null)!=='SCHEDULE ONE PROTECTIVE SELL FIXTURE'){return null;}
    return $x;
}
// Job is a one-shot explicit test-only grant, scoped to an already consumed
// reservation. No standing grant or renewal; no local or production route.
function acts_demo_fixture_schedule($db,array $session,string $provider,string $symbol,int $reservation,int $delaySeconds,int $pollSeconds,int $cancelAfterSeconds,string $confirm):array
{
    $deny=static fn(string $s):array=>['state'=>$s,'fixture_only'=>true,'live'=>false];
    if(!acts_demo_fixture_scheduler_allowed($db,$session)||!acts_demo_provider($provider)||!acts_demo_symbol($symbol)||$reservation<1){
        return $deny('FIXTURE_ONLY_DISABLED');}
    if($confirm!=='SCHEDULE ONE PROTECTIVE SELL FIXTURE'){return $deny('CONFIRMATION_REQUIRED');}
    if($delaySeconds<0||$delaySeconds>15||$pollSeconds<1||$pollSeconds>30||$cancelAfterSeconds<0||$cancelAfterSeconds>3600){return $deny('SCHEDULE_RANGE');}
    $owner=$session['acts_user_id'];$lock='acts_demo_'.substr(hash('sha256','acts_test:'.$provider),0,40);
    if((int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT GET_LOCK(?,0)',[$lock]))[0]!==1){return $deny('BUSY');}
    try{
        $p=acts_demo_protection_reservation_read($db,$owner,$provider,$symbol,$reservation);
        $c=DemoProtectionConsumption($db,$owner,$reservation);
        if($p===null||$c===null||$c['state']!=='CONSUMED_NOT_SUBMITTED'||!acts_demo_protection_consumption_verified($c,$owner,$reservation)){
            return $deny('CONSUMPTION_REVIEW_REQUIRED');}
        $x=$p['body'];$r=$p['row'];$scope=acts_demo_protection_scope($db,$provider);
        if($scope===null||$scope!==$x['scope']){return $deny('PROFILE_REVIEW_REQUIRED');}
        $rc=acts_demo_protection_control_chain($db,$owner,$provider,$symbol,$scope);
        if($rc===null||!$rc['enabled']||(int)$rc['latest']['id']!==(int)$r['control_id']||$rc['latest']['evidence_sha256']!==$x['control_sha256']){
            return $deny('RESERVATION_CONTROL_CHANGED_REVIEW_REQUIRED');}
        $es=$scope+['reservation_control_id'=>(int)$r['control_id'],'reservation_control_sha256'=>$x['control_sha256']];
        $ec=acts_demo_execution_control_chain($db,$owner,$provider,$symbol,$es);
        if($ec===null||!$ec['enabled']||(int)$ec['latest']['id']!==(int)$c['execution_control_id']){return $deny('PREPARATION_OFF_OR_CHANGED');}
        $prior=(int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT COUNT(*) FROM app_demo_fixture_job WHERE reservation_id=? OR consumption_id=?',[$reservation,$c['id']]))[0];
        if($prior!==0||DemoProtectionFixtureSubmit($db,$owner,(int)$c['id'])!==null||DemoExchangeOrder($db,$owner,$provider,$r['client_id'])!==null){
            return $deny('ALREADY_SCHEDULED_OR_JOURNALED');}
        $at=(int)floor(microtime(true)*1000);$due=$at+$delaySeconds*1000;$expires=$x['reserved_ms']+60000;
        if($due>=$expires){return $deny('RESERVATION_EXPIRED');}
        $body=json_encode(['version'=>'demo_fixture_job_v1','owner'=>$owner,'provider'=>$provider,'symbol'=>$symbol,'scope'=>$scope,
            'reservation'=>$reservation,'reservation_sha256'=>$r['evidence_sha256'],'consumption'=>(int)$c['id'],'consumption_sha256'=>$c['evidence_sha256'],
            'client_id'=>$r['client_id'],'queued_ms'=>$at,'due_ms'=>$due,'expires_ms'=>$expires,'poll_seconds'=>$pollSeconds,
            'cancel_after_seconds'=>$cancelAfterSeconds,'authorization'=>$confirm],JSON_THROW_ON_ERROR);
        $id=DemoFixtureJobNew($db,$owner,$provider,$symbol,$reservation,(int)$c['id'],$due,$body,hash('sha256',$body));
        $saved=DemoFixtureJob($db,$owner,$id);
        return $saved!==null&&acts_demo_fixture_job_body($saved,$owner)!==null?$deny('QUEUED')+['job_id'=>$id]:$deny('QUEUE_REVIEW_REQUIRED');
    }catch(Throwable $e){return $deny('QUEUE_REVIEW_REQUIRED');}
    finally{mysqli_execute_query($db,'SELECT RELEASE_LOCK(?)',[$lock]);}
}
function acts_demo_fixture_job_chain($db,array $j):?array
{
    $rows=DemoFixtureJobEvents($db,(int)$j['id']);
    if(count($rows)>500){return null;}
    $seq=0;$prev='';$time=0;$last=null;$lastResult=[];$submit=0;$cancel=0;$startAt=0;
    foreach($rows as $r){
        $seq++;
        if((int)$r['user']!==(int)$j['user']||(int)$r['by']!==(int)$j['user']||(int)$r['status']!==1||
            (int)$r['job_id']!==(int)$j['id']||(int)$r['sequence_no']!==$seq||!hash_equals($r['evidence_sha256'],hash('sha256',$r['evidence_body']))){return null;}
        try{$x=json_decode($r['evidence_body'],true,32,JSON_THROW_ON_ERROR);}catch(Throwable $e){return null;}
        $phase=$r['phase'];$at=(int)$r['event_ms'];
        if(($x['version']??null)!=='demo_fixture_job_event_v1'||($x['job']??null)!==(int)$j['id']||
            ($x['job_sha256']??null)!==$j['evidence_sha256']||($x['sequence']??null)!==$seq||
            ($x['previous_sha256']??null)!==$prev||($x['event_ms']??null)!==$at||($x['phase']??null)!==$phase||
            !is_array($x['result']??null)||$at<$time||$at<(int)$j['due_ms']||$at>(int)floor(microtime(true)*1000)){return null;}
        if(in_array($last,['REVIEW_NO_JOURNAL','EXPIRED','RECONCILED'],true)){return null;}
        if($phase==='SUBMIT_STARTED'){
            if($seq!==1||$submit++!==0){return null;}$startAt=$at;
        }elseif($phase==='SUBMIT_RESULT'){
            if($last!=='SUBMIT_STARTED'){return null;}
        }elseif($phase==='EXPIRED'){
            if($seq!==1){return null;}
        }elseif($phase==='REVIEW_NO_JOURNAL'){
            if($last!==null&&!in_array($last,['SUBMIT_STARTED','SUBMIT_RESULT'],true)){return null;}
        }elseif(in_array($phase,['STATUS_STARTED','FILL_STARTED'],true)){
            if($submit!==1){return null;}
        }elseif($phase==='STATUS_RESULT'){
            if($last!=='STATUS_STARTED'){return null;}
        }elseif($phase==='CANCEL_STARTED'){
            if($last!=='STATUS_RESULT'||($lastResult['state']??null)!=='OPEN'||$cancel++!==0){return null;}
        }elseif($phase==='CANCEL_RESULT'){
            if($last!=='CANCEL_STARTED'){return null;}
        }elseif($phase==='FILL_RESULT'||$phase==='RECONCILED'){
            if($last!=='FILL_STARTED'){return null;}
        }else{return null;}
        $last=$phase;$lastResult=$x['result'];$prev=$r['evidence_sha256'];$time=$at;
    }
    return ['sequence'=>$seq,'sha'=>$prev,'ms'=>$time,'phase'=>$last,'submit'=>$submit,'cancel'=>$cancel,'started_ms'=>$startAt];
}
function acts_demo_fixture_job_append($db,array $j,array $chain,string $phase,array $result=[]):bool
{
    if($chain['sequence']>=500){return false;}
    $at=(int)floor(microtime(true)*1000);$seq=$chain['sequence']+1;
    $body=json_encode(['version'=>'demo_fixture_job_event_v1','job'=>(int)$j['id'],'job_sha256'=>$j['evidence_sha256'],
        'sequence'=>$seq,'previous_sha256'=>$chain['sha'],'event_ms'=>$at,'phase'=>$phase,'result'=>$result],JSON_THROW_ON_ERROR);
    $id=DemoFixtureJobEventNew($db,(int)$j['user'],(int)$j['id'],$seq,$at,$phase,$body,hash('sha256',$body));
    $after=acts_demo_fixture_job_chain($db,$j);
    return $id>0&&$after!==null&&$after['sequence']===$seq&&$after['phase']===$phase;
}
function acts_demo_fixture_scheduler_order($db,array $j,array $x):?array
{
    $owner=(int)$j['user'];$provider=$j['provider'];$client=$x['client_id'];
    $r=DemoExchangeOrder($db,$owner,$provider,$client);$link=DemoProtectionFixtureSubmit($db,$owner,(int)$j['consumption_id']);
    if($r===null||$link===null||(int)$link['status']!==1||(int)$link['by']!==$owner||
        (int)$link['order_id']!==(int)$r['id']||(int)$link['reservation_id']!==(int)$j['reservation_id']||
        $link['provider']!==$provider||$link['symbol']!==$j['symbol']||$link['client_id']!==$client||
        !hash_equals($link['evidence_sha256'],hash('sha256',$link['evidence_body']))){return null;}
    $b=json_decode($link['evidence_body'],true,32,JSON_THROW_ON_ERROR);
    if(($b['mode']??null)!=='TEST_FIXTURE_ONLY'||($b['owner']??null)!==$owner||($b['provider']??null)!==$provider||
        ($b['reservation_sha256']??null)!==$x['reservation_sha256']||($b['consumption_sha256']??null)!==$x['consumption_sha256']||
        ($b['order_id']??null)!==(int)$r['id']||($b['intent']['client_id']??null)!==$client||($b['intent']['symbol']??null)!==$j['symbol']||
        ($b['intent']['side']??null)!=='sell'||$r['side']!=='sell'||$r['symbol']!==$j['symbol']||
        ($b['intent']['quantity']??null)!==$r['quantity']||($b['intent']['limit_price']??null)!==$r['limit_price']||
        ($b['sell_admission_sha256']??null)!==$r['sell_admission_sha256']){return null;}
    return $r;
}

// One durable action per job per tick, except a status-confirmed one-time
// cancel (two calls maximum). Unknown is status only; crash leaves STARTED
// and cannot re-submit. Recovery does not depend on entry/submit toggle.
function acts_demo_fixture_scheduler_one($db,array $session,int $job,callable $fixture):array
{
    $deny=static fn(string $state):array=>['job_id'=>$job,'state'=>$state,'fixture_only'=>true,'live'=>false];
    if(!acts_demo_fixture_scheduler_allowed($db,$session)||getenv('ACTS_ENABLE_DEMO_EXCHANGES')!=='1'){return $deny('FIXTURE_ONLY_DISABLED');}
    $owner=$session['acts_user_id'];$j=DemoFixtureJob($db,$owner,$job);
    if($j===null){return $deny('JOB_NOT_FOUND');}
    $lock='acts_demo_'.substr(hash('sha256','acts_test:'.$j['provider']),0,40);
    if((int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT GET_LOCK(?,0)',[$lock]))[0]!==1){return $deny('BUSY');}
    try{
        $j=DemoFixtureJob($db,$owner,$job);$x=$j===null?null:acts_demo_fixture_job_body($j,$owner);
        $c=$x===null?null:acts_demo_fixture_job_chain($db,$j);
        if($c===null){return $deny('JOB_EVIDENCE_REVIEW_REQUIRED');}
        if(in_array($c['phase'],['RECONCILED','REVIEW_NO_JOURNAL','EXPIRED'],true)){return $deny($c['phase']);}
        $now=(int)floor(microtime(true)*1000);
        if($now<$x['due_ms']||($c['sequence']>0&&$now-$c['ms']<$x['poll_seconds']*1000)){return $deny('NOT_DUE');}
        // Enough event capacity for both START and RESULT (and cancel).
        if($c['sequence']>496){return $deny('JOB_HISTORY_LIMIT_REVIEW_REQUIRED');}
        $provider=$j['provider'];$symbol=$j['symbol'];$client=$x['client_id'];$reservation=(int)$j['reservation_id'];
        if($c['submit']===0){
            if($now>=$x['expires_ms']){
                return $deny(acts_demo_fixture_job_append($db,$j,$c,'EXPIRED')?'EXPIRED':'JOB_EVIDENCE_REVIEW_REQUIRED');}
            if(getenv('ACTS_ENABLE_DEMO_ORDERS')!=='1'){return $deny('DEMO_STOPPED');}
            $p=acts_demo_protection_reservation_read($db,$owner,$provider,$symbol,$reservation);
            $cons=DemoProtectionConsumption($db,$owner,$reservation);
            if($p===null||$cons===null||$p['row']['evidence_sha256']!==$x['reservation_sha256']||
                $cons['evidence_sha256']!==$x['consumption_sha256']||(int)$cons['id']!==$x['consumption']||
                $p['body']['scope']!==$x['scope']){
                return $deny('JOB_EVIDENCE_REVIEW_REQUIRED');}
            if(!acts_demo_fixture_job_append($db,$j,$c,'SUBMIT_STARTED')){return $deny('JOB_EVIDENCE_REVIEW_REQUIRED');}
            $result=acts_demo_protection_fixture_execute($db,$session,$provider,$symbol,$reservation,'EXECUTE ONE PROTECTIVE SELL FIXTURE',$fixture);
            $chain=acts_demo_fixture_job_chain($db,$j);
            if($chain===null||!acts_demo_fixture_job_append($db,$j,$chain,'SUBMIT_RESULT',['state'=>$result['state'],'submit_attempted'=>$result['submit_attempted']??false])){
                return $deny('JOB_EVIDENCE_REVIEW_REQUIRED');}
            return $deny($result['state']);
        }
        $order=acts_demo_fixture_scheduler_order($db,$j,$x);
        if($order===null){
            if(DemoExchangeOrder($db,$owner,$provider,$client)!==null||DemoProtectionFixtureSubmit($db,$owner,(int)$j['consumption_id'])!==null){return $deny('JOURNAL_LINK_REVIEW_REQUIRED');}
            // Crash before journal or denied fresh trigger: no automatic retry.
            if(!in_array($c['phase'],['SUBMIT_STARTED','SUBMIT_RESULT'],true)){return $deny('JOURNAL_LINK_REVIEW_REQUIRED');}
            return $deny(acts_demo_fixture_job_append($db,$j,$c,'REVIEW_NO_JOURNAL')?'REVIEW_NO_JOURNAL':'JOB_EVIDENCE_REVIEW_REQUIRED');
        }
        if($order['state']==='TERMINAL'){
            if(!acts_demo_fixture_job_append($db,$j,$c,'FILL_STARTED')){return $deny('JOB_EVIDENCE_REVIEW_REQUIRED');}
            $result=acts_demo_reconcile_fills($db,$session,$provider,$client,$fixture);
            $after=acts_demo_fixture_job_chain($db,$j);
            $phase=$result['state']==='FILL_EVIDENCE_MATCHED'?'RECONCILED':'FILL_RESULT';
            return $deny($after!==null&&acts_demo_fixture_job_append($db,$j,$after,$phase,['state'=>$result['state']])?$phase:'JOB_EVIDENCE_REVIEW_REQUIRED');
        }
        if(!acts_demo_fixture_job_append($db,$j,$c,'STATUS_STARTED')){return $deny('JOB_EVIDENCE_REVIEW_REQUIRED');}
        $status=acts_demo_gateway($db,$session,$provider,'status',$order,$fixture);
        $after=acts_demo_fixture_job_chain($db,$j);
        if($after===null||!acts_demo_fixture_job_append($db,$j,$after,'STATUS_RESULT',['state'=>$status['state']])){
            return $deny('JOB_EVIDENCE_REVIEW_REQUIRED');}
        $after=acts_demo_fixture_job_chain($db,$j);
        if($after!==null&&$after['cancel']===0&&$x['cancel_after_seconds']>0&&$status['state']==='OPEN'&&
            $now-$after['started_ms']>=$x['cancel_after_seconds']*1000){
            if(!acts_demo_fixture_job_append($db,$j,$after,'CANCEL_STARTED')){return $deny('JOB_EVIDENCE_REVIEW_REQUIRED');}
            $result=acts_demo_gateway($db,$session,$provider,'cancel',$order,$fixture);
            $after=acts_demo_fixture_job_chain($db,$j);
            return $deny($after!==null&&acts_demo_fixture_job_append($db,$j,$after,'CANCEL_RESULT',['state'=>$result['state']])?$result['state']:'JOB_EVIDENCE_REVIEW_REQUIRED');
        }
        return $deny($status['state']);
    }catch(Throwable $e){return $deny('JOB_EVIDENCE_REVIEW_REQUIRED');}
    finally{mysqli_execute_query($db,'SELECT RELEASE_LOCK(?)',[$lock]);}
}
function acts_demo_fixture_scheduler_tick($db,array $session,callable $fixture,int $limit=8):array
{
    if(!acts_demo_fixture_scheduler_allowed($db,$session)||$limit<1||$limit>8||getenv('ACTS_ENABLE_DEMO_EXCHANGES')!=='1'){
        return ['state'=>'FIXTURE_ONLY_DISABLED','jobs'=>[],'live'=>false];}
    $rows=DemoFixtureJobs($db,$session['acts_user_id'],(int)floor(microtime(true)*1000),$limit);
    $results=[];
    foreach($rows as $j){$results[]=acts_demo_fixture_scheduler_one($db,$session,(int)$j['id'],$fixture);}
    return ['state'=>'FIXTURE_TICK','jobs'=>$results,'live'=>false];
}
