<?php
declare(strict_types=1);
require_once __DIR__.'/demo_protection_fixture_scheduler.php';
require_once __DIR__.'/demo_trailing_admission.php';
require_once __DIR__.'/../models/demo_fixture_monitor.php';
require_once __DIR__.'/../models/demo_fixture_monitor_event.php';

function acts_demo_fixture_monitor_body(array $m,int $owner):?array
{
    if((int)$m['user']!==$owner||(int)$m['by']!==$owner||(int)$m['status']!==1||
        !hash_equals($m['evidence_sha256'],hash('sha256',$m['evidence_body']))){return null;}
    $x=json_decode($m['evidence_body'],true,32,JSON_THROW_ON_ERROR);
    if(($x['version']??null)!=='demo_fixture_monitor_v1'||($x['owner']??null)!==$owner||($x['provider']??null)!==$m['provider']||
        ($x['symbol']??null)!==$m['symbol']||($x['due_ms']??null)!==(int)$m['due_ms']||!is_array($x['scope']??null)||
        !is_int($x['interval_seconds']??null)||$x['interval_seconds']<1||$x['interval_seconds']>300||
        !is_int($x['lag_seconds']??null)||$x['lag_seconds']<1||$x['lag_seconds']>300||
        !is_int($x['max_cycles']??null)||$x['max_cycles']<1||$x['max_cycles']>100||
        !is_int($x['poll_seconds']??null)||$x['poll_seconds']<1||$x['poll_seconds']>30||
        !is_int($x['cancel_after_seconds']??null)||$x['cancel_after_seconds']<0||$x['cancel_after_seconds']>3600||
        !is_bool($x['queue_one']??null)||($x['authorization']??null)!==($x['queue_one']?'MONITOR AND QUEUE ONE PROTECTIVE FIXTURE':'MONITOR PROTECTIVE FIXTURE ONLY')||
        ($x['queue_one']&&!is_array($x['controls']??null))){return null;}
    return $x;
}
function acts_demo_fixture_monitor_controls($db,int $owner,string $provider,string $symbol,array $scope):?array
{
    $r=acts_demo_protection_control_chain($db,$owner,$provider,$symbol,$scope);
    if($r===null||!$r['enabled']){return null;}
    $es=$scope+['reservation_control_id'=>(int)$r['latest']['id'],'reservation_control_sha256'=>$r['latest']['evidence_sha256']];
    $e=acts_demo_execution_control_chain($db,$owner,$provider,$symbol,$es);
    if($e===null||!$e['enabled']){return null;}
    return ['reservation_id'=>(int)$r['latest']['id'],'reservation_sha256'=>$r['latest']['evidence_sha256'],
        'preparation_id'=>(int)$e['latest']['id'],'preparation_sha256'=>$e['latest']['evidence_sha256']];
}
function acts_demo_fixture_monitor_start($db,array $session,string $provider,string $symbol,int $interval,int $lag,int $cycles,int $poll,int $cancel,string $confirm):array
{
    $deny=static fn(string $s):array=>['state'=>$s,'fixture_only'=>true,'live'=>false];
    if(!acts_demo_fixture_scheduler_allowed($db,$session)||!acts_demo_provider($provider)||!acts_demo_symbol($symbol)||
        !in_array($confirm,['MONITOR PROTECTIVE FIXTURE ONLY','MONITOR AND QUEUE ONE PROTECTIVE FIXTURE'],true)){
        return $deny('DISABLED_OR_CONFIRMATION_REQUIRED');}
    if($interval<1||$interval>300||$lag<1||$lag>300||$cycles<1||$cycles>100||$poll<1||$poll>30||$cancel<0||$cancel>3600){
        return $deny('MONITOR_RANGE');}
    $owner=$session['acts_user_id'];$lock='acts_demo_'.substr(hash('sha256','acts_test:'.$provider),0,40);
    if((int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT GET_LOCK(?,0)',[$lock]))[0]!==1){return $deny('BUSY');}
    try{
        $scope=acts_demo_protection_scope($db,$provider);
        if($scope===null||!acts_demo_wallet_scope_exclusive($db,$owner,$provider,$scope['key_digest'])){return $deny('PROFILE_OR_OWNER_REVIEW_REQUIRED');}
        $active=(int)mysqli_fetch_row(mysqli_execute_query($db,"SELECT COUNT(*) FROM app_demo_fixture_monitor m LEFT JOIN app_demo_fixture_monitor_event e
          ON e.monitor_id=m.id AND e.sequence_no=(SELECT MAX(x.sequence_no) FROM app_demo_fixture_monitor_event x WHERE x.monitor_id=m.id)
          WHERE m.user=? AND m.provider=? AND m.symbol=? AND (e.terminal IS NULL OR e.terminal=0)",[$owner,$provider,$symbol]))[0];
        if($active!==0){return $deny('MONITOR_ALREADY_ACTIVE');}
        $pos=acts_demo_protection_positions($db,$session,$provider,$symbol);
        if($pos['state']!=='PROTECTION_LOTS_VERIFIED'){return $deny($pos['state']);}
        $queue=$confirm==='MONITOR AND QUEUE ONE PROTECTIVE FIXTURE';$controls=$queue?acts_demo_fixture_monitor_controls($db,$owner,$provider,$symbol,$scope):null;
        if($queue&&$controls===null){return $deny('PREPARATION_CONTROLS_OFF');}
        $at=(int)floor(microtime(true)*1000);
        $body=json_encode(['version'=>'demo_fixture_monitor_v1','owner'=>$owner,'provider'=>$provider,'symbol'=>$symbol,'scope'=>$scope,
            'due_ms'=>$at,'interval_seconds'=>$interval,'lag_seconds'=>$lag,'max_cycles'=>$cycles,'poll_seconds'=>$poll,'cancel_after_seconds'=>$cancel,
            'queue_one'=>$queue,'controls'=>$controls,'authorization'=>$confirm],JSON_THROW_ON_ERROR);
        $id=DemoFixtureMonitorNew($db,$owner,$provider,$symbol,$at,$body,hash('sha256',$body));
        return $id>0&&acts_demo_fixture_monitor_body(DemoFixtureMonitor($db,$owner,$id),$owner)!==null?$deny('MONITOR_SAVED')+['monitor_id'=>$id]:$deny('MONITOR_REVIEW_REQUIRED');
    }catch(Throwable $e){return $deny('MONITOR_REVIEW_REQUIRED');}
    finally{mysqli_execute_query($db,'SELECT RELEASE_LOCK(?)',[$lock]);}
}
function acts_demo_fixture_monitor_observation_link($db,array $m,array $plan,array $link):bool
{
    $row=DemoExitObservation($db,(int)$m['user'],(int)$link['observation_id']);
    if($row===null||($link['key_digest']??null)!==$plan['scope']['key_digest']||$row['evidence_sha256']!==$link['observation_sha256']||
        !is_int($link['checked_ms']??null)||acts_demo_exit_observation_verify($row,(int)$m['user'],$m['provider'],$m['symbol'],$link['key_digest'],$link['checked_ms'],true)===null){
        return false;}
    $o=json_decode($row['evidence_body'],true,32,JSON_THROW_ON_ERROR);
    if(($o['version']??null)!=='demo_exit_observation_v3'||$o['profile_id']!==$plan['scope']['profile_id']||
        $o['profile_revision']!==$plan['scope']['profile_revision']||$o['profile_seal_sha256']!==$plan['scope']['profile_seal_sha256']){return false;}
    if(isset($link['sample_id'])){
        $sample=mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT * FROM app_demo_trailing_sample WHERE id=? AND user=?',[$link['sample_id'],$m['user']]));
        if($sample===null||(int)$sample['observation_id']!==(int)$row['id']||$sample['evidence_sha256']!==$link['sample_sha256']||
            !hash_equals($sample['evidence_sha256'],hash('sha256',$sample['evidence_body']))){return false;}
    }
    return true;
}
function acts_demo_fixture_monitor_chain($db,array $m,array $plan):?array
{
    $rows=DemoFixtureMonitorEvents($db,(int)$m['id']);
    if(count($rows)>201){return null;}
    $seq=0;$cycles=0;$prev='';$lastMs=0;$last=null;$terminal=false;$gap=false;$due=$plan['due_ms'];
    foreach($rows as $row){
        $seq++;
        if($terminal||(int)$row['user']!==(int)$m['user']||(int)$row['by']!==(int)$m['user']||(int)$row['status']!==1||
            (int)$row['sequence_no']!==$seq||!hash_equals($row['evidence_sha256'],hash('sha256',$row['evidence_body']))){return null;}
        $x=json_decode($row['evidence_body'],true,32,JSON_THROW_ON_ERROR);$at=(int)$row['event_ms'];$phase=$row['phase'];
        if(($x['version']??null)!=='demo_fixture_monitor_event_v1'||($x['monitor']??null)!==(int)$m['id']||
            ($x['monitor_sha256']??null)!==$m['evidence_sha256']||($x['sequence']??null)!==$seq||($x['previous_sha256']??null)!==$prev||
            ($x['event_ms']??null)!==$at||($x['phase']??null)!==$phase||($x['terminal']??null)!==(int)$row['terminal']||
            !is_array($x['result']??null)||$at<$lastMs||$at>(int)floor(microtime(true)*1000)){return null;}
        $r=$x['result'];
        if($phase==='START'){
            if($last==='START'||$cycles>=$plan['max_cycles']||$at<$due||$row['terminal']!=0||
                ($r['due_ms']??null)!==$due||($r['late']??null)!==($at>$due+$plan['lag_seconds']*1000)){return null;}
            $cycles++;$gap=$gap||$r['late'];
        }elseif($phase==='RESULT'){
            if($last!=='START'||!is_bool($r['gap']??null)||!is_string($r['state']??null)){return null;}
            $gap=$gap||$r['gap'];
            foreach($r['observations']??[] as $link){if(!acts_demo_fixture_monitor_observation_link($db,$m,$plan,$link)){return null;}}
            if(isset($r['job_id'])){
                $job=DemoFixtureJob($db,(int)$m['user'],$r['job_id']);
                if(!$plan['queue_one']||$gap||$job===null||$job['provider']!==$m['provider']||$job['symbol']!==$m['symbol']||
                    (int)$job['reservation_id']!==($r['reservation_id']??null)||(int)$job['consumption_id']!==($r['consumption_id']??null)||
                    $job['evidence_sha256']!==($r['job_sha256']??null)||acts_demo_fixture_job_body($job,(int)$m['user'])===null||$row['terminal']!=1){return null;}
            }
            $due=$at+$plan['interval_seconds']*1000;
            if($cycles===$plan['max_cycles']&&$row['terminal']!=1){return null;}
        }elseif($phase==='STOP'){
            if($row['terminal']!=1){return null;}
        }else{return null;}
        $terminal=(int)$row['terminal']===1;$last=$phase;$prev=$row['evidence_sha256'];$lastMs=$at;
    }
    return ['sequence'=>$seq,'cycles'=>$cycles,'sha'=>$prev,'last'=>$last,'terminal'=>$terminal,'gap'=>$gap,'due_ms'=>$due];
}
function acts_demo_fixture_monitor_append($db,array $m,array $plan,array $chain,string $phase,array $result,bool $terminal=false):bool
{
    $at=(int)floor(microtime(true)*1000);$seq=$chain['sequence']+1;
    if($seq>201){return false;}
    if($phase==='START'){$result['late']=$at>$chain['due_ms']+$plan['lag_seconds']*1000;}
    $body=json_encode(['version'=>'demo_fixture_monitor_event_v1','monitor'=>(int)$m['id'],'monitor_sha256'=>$m['evidence_sha256'],
        'sequence'=>$seq,'previous_sha256'=>$chain['sha'],'event_ms'=>$at,'phase'=>$phase,'terminal'=>$terminal?1:0,'result'=>$result],JSON_THROW_ON_ERROR);
    $id=DemoFixtureMonitorEventNew($db,(int)$m['user'],(int)$m['id'],$seq,$phase,$at,$terminal?1:0,$body,hash('sha256',$body));
    $after=acts_demo_fixture_monitor_chain($db,$m,$plan);
    return $id>0&&$after!==null&&$after['sequence']===$seq&&$after['last']===$phase;
}
// Read-only market/position observation and sampled trailing capture. No
// price is synthesized on gap; fixed SL/TP are prioritized over trailing.
function acts_demo_fixture_monitor_observe($db,array $session,array $m,array $plan,callable $fixture):array
{
    $owner=$session['acts_user_id'];$p=$m['provider'];$symbol=$m['symbol'];
    $o=acts_demo_exit_observe($db,$session,$p,$symbol,$fixture);
    if(!isset($o['observation_id'])){return ['state'=>$o['state'],'gap'=>true,'observations'=>[]];}
    $row=DemoExitObservation($db,$owner,$o['observation_id']);$now=(int)floor(microtime(true)*1000);
    if($row===null||acts_demo_exit_observation_verify($row,$owner,$p,$symbol,$plan['scope']['key_digest'],$now,true)===null){
        return ['state'=>'OBSERVATION_REVIEW_REQUIRED','gap'=>true,'observations'=>[]];}
    $link=['observation_id'=>(int)$row['id'],'observation_sha256'=>$row['evidence_sha256'],'key_digest'=>$plan['scope']['key_digest'],'checked_ms'=>$now];
    $x=json_decode($row['evidence_body'],true,32,JSON_THROW_ON_ERROR);
    $trigger=in_array($o['state'],['STOP_LOSS_THRESHOLD','TAKE_PROFIT_THRESHOLD'],true)?$o['state']:null;
    if(($x['lot']['frozen_rule']['trailing']['trailing_bps']??0)>0){
        $t=acts_demo_trailing_record($db,$session,$p,$symbol,$o['observation_id']);
        if(!in_array($t['state'],['TRAILING_HOLD','TRAILING_THRESHOLD'],true)){
            return ['state'=>$t['state'],'gap'=>true,'observations'=>[$link]];}
        $s=DemoTrailingSample($db,$t['buy_order_id'],$t['sample_count']);
        if($s===null){return ['state'=>'TRAILING_HISTORY_REVIEW_REQUIRED','gap'=>true,'observations'=>[$link]];}
        $link+=['sample_id'=>(int)$s['id'],'sample_sha256'=>$s['evidence_sha256']];
        if($trigger===null&&$t['state']==='TRAILING_THRESHOLD'){$trigger='TRAILING_THRESHOLD';}
    }
    return ['state'=>$trigger??'HOLD','trigger'=>$trigger,'gap'=>false,'observations'=>[$link]];
}
function acts_demo_fixture_monitor_one($db,array $session,int $id,callable $fixture,bool $stop=false):array
{
    $deny=static fn(string $s):array=>['monitor_id'=>$id,'state'=>$s,'fixture_only'=>true,'live'=>false];
    if(!acts_demo_fixture_scheduler_allowed($db,$session)){return $deny('FIXTURE_ONLY_DISABLED');}
    $owner=$session['acts_user_id'];$m=DemoFixtureMonitor($db,$owner,$id);
    if($m===null){return $deny('MONITOR_NOT_FOUND');}
    $p=$m['provider'];$symbol=$m['symbol'];$lock='acts_demo_'.substr(hash('sha256','acts_test:'.$p),0,40);
    if((int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT GET_LOCK(?,0)',[$lock]))[0]!==1){return $deny('BUSY');}
    try{
        $m=DemoFixtureMonitor($db,$owner,$id);$plan=$m===null?null:acts_demo_fixture_monitor_body($m,$owner);
        $chain=$plan===null?null:acts_demo_fixture_monitor_chain($db,$m,$plan);
        if($chain===null){return $deny('MONITOR_EVIDENCE_REVIEW_REQUIRED');}
        if($chain['terminal']){return $deny('MONITOR_CLOSED');}
        if($stop||$chain['last']==='START'||acts_demo_protection_scope($db,$p)!==$plan['scope']||
            ($plan['queue_one']&&acts_demo_fixture_monitor_controls($db,$owner,$p,$symbol,$plan['scope'])!==$plan['controls'])){
            $state=$stop?'MONITOR_STOPPED':($chain['last']==='START'?'INTERRUPTED_REVIEW_REQUIRED':'PROFILE_OR_CONTROL_CHANGED');
            return $deny(acts_demo_fixture_monitor_append($db,$m,$plan,$chain,'STOP',['state'=>$state],true)?$state:'MONITOR_EVIDENCE_REVIEW_REQUIRED');}
        if(getenv('ACTS_ENABLE_DEMO_EXCHANGES')!=='1'){return $deny('DEMO_STOPPED');}
        $now=(int)floor(microtime(true)*1000);
        if($now<$chain['due_ms']){return $deny('NOT_DUE');}
        $late=$now>$chain['due_ms']+$plan['lag_seconds']*1000;
        if(!acts_demo_fixture_monitor_append($db,$m,$plan,$chain,'START',['due_ms'=>$chain['due_ms'],'late'=>$late])){
            return $deny('MONITOR_EVIDENCE_REVIEW_REQUIRED');}
        $chain=acts_demo_fixture_monitor_chain($db,$m,$plan);
        if($chain===null){return $deny('MONITOR_EVIDENCE_REVIEW_REQUIRED');}
        $r=acts_demo_fixture_monitor_observe($db,$session,$m,$plan,$fixture);
        $terminal=$chain['cycles']>=$plan['max_cycles']||$r['state']==='NO_POSITION';
        // A late/missing sample is a coverage gap, never an inferred peak.
        // Even a later fresh sample cannot restore this plan's queue grant.
        if($plan['queue_one']&&!$chain['gap']&&!$r['gap']&&$r['trigger']!==null&&getenv('ACTS_ENABLE_DEMO_ORDERS')==='1'){
            $res=acts_demo_protection_reserve($db,$session,$p,$symbol,$r['observations'][0]['observation_id'],$r['trigger']==='TRAILING_THRESHOLD');
            $terminal=true;$r['state']='RESERVATION_'.$res['state'];
            if($res['state']==='RESERVED_NOT_AUTHORIZED'){
                $r['reservation_id']=$res['reservation_id'];
                // A second fresh observation after reservation is mandatory;
                // no synthetic time/price and no reuse of the first sample.
                usleep(3000);
                $fresh=acts_demo_fixture_monitor_observe($db,$session,$m,$plan,$fixture);
                $r['observations']=array_merge($r['observations'],$fresh['observations']);$r['gap']=$fresh['gap'];
                if(!$fresh['gap']&&$fresh['trigger']===$r['trigger']){
                    $cons=acts_demo_protection_consume($db,$session,$p,$symbol,$res['reservation_id'],$fresh['observations'][0]['observation_id']);
                    $r['state']='CONSUMPTION_'.$cons['state'];
                    if($cons['state']==='CONSUMED_NOT_SUBMITTED'){
                        $r['consumption_id']=$cons['consumption_id'];
                        $queued=acts_demo_fixture_schedule($db,$session,$p,$symbol,$res['reservation_id'],0,$plan['poll_seconds'],$plan['cancel_after_seconds'],'SCHEDULE ONE PROTECTIVE SELL FIXTURE');
                        $r['state']=$queued['state'];
                        if($queued['state']==='QUEUED'){
                            $r['job_id']=$queued['job_id'];$r['job_sha256']=DemoFixtureJob($db,$owner,$queued['job_id'])['evidence_sha256'];
                        }
                    }
                }else{$r['state']='FRESH_TRIGGER_REVIEW_REQUIRED';}
            }
        }
        $r['coverage_gap']=$chain['gap']||$r['gap'];
        return acts_demo_fixture_monitor_append($db,$m,$plan,$chain,'RESULT',$r,$terminal)?
            $deny($r['state'])+['coverage_gap'=>$r['coverage_gap'],'closed'=>$terminal,'job_id'=>$r['job_id']??null]:$deny('MONITOR_EVIDENCE_REVIEW_REQUIRED');
    }catch(Throwable $e){return $deny('MONITOR_EVIDENCE_REVIEW_REQUIRED');}
    finally{mysqli_execute_query($db,'SELECT RELEASE_LOCK(?)',[$lock]);}
}
function acts_demo_fixture_monitor_tick($db,array $session,callable $fixture,int $limit=8):array
{
    if(!acts_demo_fixture_scheduler_allowed($db,$session)||$limit<1||$limit>8){return ['state'=>'FIXTURE_ONLY_DISABLED','monitors'=>[],'live'=>false];}
    $rows=DemoFixtureMonitors($db,$session['acts_user_id'],$limit);$out=[];
    foreach($rows as $m){$out[]=acts_demo_fixture_monitor_one($db,$session,(int)$m['id'],$fixture);}
    return ['state'=>'FIXTURE_MONITOR_TICK','monitors'=>$out,'live'=>false];
}
