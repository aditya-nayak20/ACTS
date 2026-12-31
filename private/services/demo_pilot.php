<?php
declare(strict_types=1);
require_once __DIR__.'/demo_auto.php';
require_once __DIR__.'/../models/demo_pilot_run.php';

// Exact observed configuration identity, not provider account attestation.
// No key decryption; only hash the locally stored encrypted seal in SQL.
// Runtime last-candle fields intentionally excluded from plan identity.
function acts_demo_pilot_scope($db,array $session,array $plan):?string
{
    $owner=$session['acts_user_id']??0;$env=getenv('ACTS_ENV');
    if(!is_int($owner)||$owner<1||(int)$plan['user']!==$owner||(int)$plan['status']!==1||
        (int)($plan['plan_revision']??0)<1||!in_array($env,['local','test'],true)||acts_api_source()!=='database'||
        !acts_demo_provider($plan['provider'])||!acts_demo_symbol($plan['symbol'])){return null;}
    $version=acts_demo_auto_version($db,$session,(int)$plan['strategy_id']);
    if($version===null){return null;}
    $profile=mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT id,status,profile_revision,SHA2(encrypted_credentials,256) AS seal
        FROM app_api_profile WHERE user=0 AND provider=?',[$plan['provider']]));
    if(!$profile||(int)$profile['status']!==1||(int)$profile['profile_revision']<1||!preg_match('/\A[a-f0-9]{64}\z/',$profile['seal']??'')){return null;}
    ksort($version,SORT_STRING);
    return json_encode(['version'=>'demo_pilot_scope_v1','mode'=>$env==='test'?'TEST_FIXTURE_ONLY':'LOCAL_SCHEDULER',
        'owner'=>$owner,'plan_id'=>(int)$plan['id'],'plan_revision'=>(int)$plan['plan_revision'],
        'provider'=>$plan['provider'],'symbol'=>$plan['symbol'],'strategy_id'=>(int)$plan['strategy_id'],
        'quantity'=>$plan['quantity'],'max_daily_attempts'=>(int)$plan['max_daily_attempts'],
        'strategy_configuration_sha256'=>hash('sha256',json_encode($version,JSON_THROW_ON_ERROR)),
        'profile_id'=>(int)$profile['id'],'profile_revision'=>(int)$profile['profile_revision'],'profile_seal_sha256'=>$profile['seal']],JSON_THROW_ON_ERROR);
}

// Journal the scheduler entry point before doing any work. If recording the
// start fails, no exchange request is made. Incomplete starts stay visible.
function acts_demo_auto_tick_logged($db,array $session,int $id,?callable $marketFixture=null,?callable $orderFixture=null,?int $fixtureNow=null):array
{
    $deny=static fn(string $s):array=>['state'=>$s,'requested'=>false,'demo_only'=>true,'live'=>false];
    $owner=$session['acts_user_id']??0;$env=getenv('ACTS_ENV');
    if(PHP_SAPI!=='cli'||!is_int($owner)||$owner<1||!in_array($env,['local','test'],true)||
        ($env==='test'&&($marketFixture===null||$orderFixture===null))||
        ($env==='local'&&($marketFixture!==null||$orderFixture!==null||$fixtureNow!==null))||
        !acts_can($db,$session,'admin.status.view')||!acts_can($db,$session,'risk.control')){return $deny('PILOT_ACCESS_DENIED');}
    $lock=null;
    try{
        $plan=DemoAutoPlan($db,$id);
        if($plan===null||(int)$plan['user']!==$owner||!acts_demo_provider($plan['provider'])){return $deny('PLAN_DISABLED');}
        $name=(string)mysqli_fetch_row(mysqli_query($db,'SELECT DATABASE()'))[0];
        $candidate='acts_demo_'.substr(hash('sha256',$name.':'.$plan['provider']),0,40);
        if((int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT GET_LOCK(?,0)',[$candidate]))[0]!==1){return $deny('PILOT_PROVIDER_BUSY');}
        $lock=$candidate;
        $plan=DemoAutoPlan($db,$id);
        if($plan===null||(int)$plan['user']!==$owner){return $deny('PLAN_DISABLED');}
        // Missing metadata remains UNATTESTED, without blocking existing
        // status-only recovery. No order permissions derive from the journal.
        $scope=acts_demo_pilot_scope($db,$session,$plan);
        $run=DemoPilotRunNew($db,$owner,$plan,$scope);
        if($run<1){return $deny('PILOT_LOG_UNAVAILABLE');}
        try{$r=acts_demo_auto_tick($db,$session,$id,$marketFixture,$orderFixture,$fixtureNow);}
        catch(Throwable $e){$r=$deny('AUTO_REVIEW_REQUIRED');}
        $state=$r['state']??'AUTO_REVIEW_REQUIRED';
        if(!is_string($state)||!preg_match('/\A[A-Z_]{1,64}\z/',$state)||$state==='RUNNING'){$state='AUTO_REVIEW_REQUIRED';}
        try{
            $after=DemoAutoPlan($db,$id);
            $same=$after===null?null:acts_demo_pilot_scope($db,$session,$after);
            if(!DemoPilotRunUpdate($db,$owner,$run,$state,($r['requested']??false)===true,($r['auto_recovery']??false)===true,$same)){
                return $r+['pilot_recorded'=>false,'pilot_run_id'=>$run];
            }
        }catch(Throwable $e){return $r+['pilot_recorded'=>false,'pilot_run_id'=>$run];}
        return $r+['pilot_recorded'=>true,'pilot_run_id'=>$run];
    }catch(Throwable $e){return $deny('PILOT_LOG_UNAVAILABLE');}
    finally{if($lock!==null){try{mysqli_execute_query($db,'SELECT RELEASE_LOCK(?)',[$lock]);}catch(Throwable $e){}}}

}

function acts_demo_pilot_report($db,array $session,int $plan,int $days=15,?int $fixtureNow=null):?array
{
    if($days<1||$days>15||($fixtureNow!==null&&getenv('ACTS_ENV')!=='test')||
        !acts_can($db,$session,'admin.status.view')||!acts_can($db,$session,'risk.control')){return null;}
    $owner=$session['acts_user_id'];$p=DemoAutoPlan($db,$plan);
    if($p===null||(int)$p['user']!==$owner){return null;}
    $now=$fixtureNow??time();$end=intdiv($now,86400)*86400;$start=$end-$days*86400;
    if($start<0){return null;}
    // Counts use distinct UTC start minutes; overlapping invocations never
    // inflate coverage. Outcome counts are run counts rather than minutes.
    $rows=mysqli_fetch_all(mysqli_execute_query($db,"SELECT FLOOR(created_at/86400) AS day_key,
        COUNT(DISTINCT FLOOR(created_at/60)) AS started_minutes,
        COUNT(DISTINCT CASE WHEN status=4 THEN FLOOR(created_at/60) END) AS finished_minutes,
        SUM(status=3) AS incomplete_runs,SUM(status=4 AND request_attempted=1) AS request_runs,
        SUM(status=4 AND recovery_only=1) AS recovery_runs,SUM(status=4 AND result_state='NO_SIGNAL') AS no_signal_runs,
        SUM(status=4 AND result_state='ACKNOWLEDGED_CHECK_STATUS' AND recovery_only=0) AS acknowledged_runs,
        SUM(status=4 AND result_state NOT IN ('NO_SIGNAL','ACKNOWLEDGED_CHECK_STATUS','DUPLICATE_CANDLE','OPEN','TERMINAL')) AS review_runs
        FROM app_demo_pilot_run WHERE user=? AND plan_id=? AND created_at>=? AND created_at<? GROUP BY FLOOR(created_at/86400)",
        [$owner,$plan,$start,$end]),MYSQLI_ASSOC);
    $by=array_column($rows,null,'day_key');$daily=[];
    $scope=acts_demo_pilot_scope($db,$session,$p);$scoped=[];
    if($scope!==null){
        $scoped=array_column(mysqli_fetch_all(mysqli_execute_query($db,"SELECT FLOOR(created_at/86400) AS day_key,
            COUNT(DISTINCT FLOOR(created_at/60)) AS current_started_minutes,
            COUNT(DISTINCT CASE WHEN status=4 AND scope_state='MATCHED' THEN FLOOR(created_at/60) END) AS current_finished_minutes,
            COUNT(*) AS scope_runs, SUM(status<>4 OR scope_state<>'MATCHED') AS scope_review_runs
            FROM app_demo_pilot_run WHERE user=? AND plan_id=? AND provider=? AND symbol=? AND `by`=?
            AND created_at>=? AND created_at<? AND scope_body=? AND scope_sha256=SHA2(scope_body,256) GROUP BY FLOOR(created_at/86400)",
            [$owner,$plan,$p['provider'],$p['symbol'],$owner,$start,$end,$scope]),MYSQLI_ASSOC),null,'day_key');
    }
    // Count every historical run not matching current provenance separately.
    $all=array_column(mysqli_fetch_all(mysqli_execute_query($db,"SELECT FLOOR(created_at/86400) AS day_key, COUNT(*) AS total
        FROM app_demo_pilot_run WHERE user=? AND plan_id=? AND created_at>=? AND created_at<? GROUP BY FLOOR(created_at/86400)",
        [$owner,$plan,$start,$end]),MYSQLI_ASSOC),null,'day_key');
    for($t=$start;$t<$end;$t+=86400){
        $row=$by[intdiv($t,86400)]??[];$v=['date'=>gmdate('Y-m-d',$t)];
        foreach(['started_minutes','finished_minutes','incomplete_runs','request_runs','recovery_runs','no_signal_runs','acknowledged_runs','review_runs'] as $k){$v[$k]=(int)($row[$k]??0);}
        $v['missing_finished_minutes']=1440-$v['finished_minutes'];
        $scopeDay=$scoped[intdiv($t,86400)]??[];
        $v['current_started_minutes']=(int)($scopeDay['current_started_minutes']??0);
        $v['current_finished_minutes']=(int)($scopeDay['current_finished_minutes']??0);
        $v['current_scope_review_runs']=(int)($scopeDay['scope_review_runs']??0);
        $v['other_or_unattested_runs']=(int)($all[intdiv($t,86400)]['total']??0)-(int)($scopeDay['scope_runs']??0);
        $daily[]=$v;
    }
    return ['plan_id'=>$plan,'provider'=>$p['provider'],'symbol'=>$p['symbol'],'enabled'=>(int)$p['status']===1,
        'daily'=>$daily,'current_scope_mode'=>$scope===null?'UNATTESTED':(getenv('ACTS_ENV')==='test'?'TEST_FIXTURE_ONLY':'LOCAL_SCHEDULER'),'recent'=>DemoPilotRuns($db,$owner,$plan),'demo_only'=>true,'live'=>false,'proves_uptime'=>false,'proves_profit'=>false];
}
