<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('GITHUB_ACTIONS')!=='true'||getenv('ACTS_ENV')!=='test'||getenv('ACTS_DB_HOST')!=='127.0.0.1'||
    !in_array(getenv('ACTS_DB_NAME'),['acts_test','acts_test_demo_restore'],true)){exit(64);}
require __DIR__.'/../private/services/demo_protection_audit.php';
putenv('ACTS_API_SETTINGS_SOURCE=database');putenv('ACTS_API_MASTER_KEY='.str_repeat('12',32));
$db=acts_app_db();
try{
    $owner=(int)mysqli_fetch_row(mysqli_query($db,"SELECT id FROM app_user WHERE email='c@example.invalid'"))[0];
    $tables=['app_api_profile','app_demo_exchange_order','app_demo_fill_reconciliation','app_demo_wallet_baseline','app_demo_instrument_evidence',
        'app_demo_exit_observation','app_demo_protection_control','app_demo_protection_reservation','app_demo_execution_control','app_demo_protection_consumption',
        'app_demo_protection_fixture_submit','app_demo_fixture_job','app_demo_fixture_job_event','app_demo_trailing_rule','app_demo_trailing_sample',
        'app_demo_trailing_head','app_demo_fixture_monitor','app_demo_fixture_monitor_event','app_demo_capability_receipt'];
    $hash=hash_init('sha256');
    foreach($tables as $table){
        $rows=mysqli_fetch_all(mysqli_query($db,"SELECT * FROM $table ORDER BY id"),MYSQLI_ASSOC);
        hash_update($hash,$table.json_encode($rows,JSON_THROW_ON_ERROR));
    }
    // Permission change only in disposable transaction to read the same
    // operator audit; rolled back, never persists or enables execution.
    mysqli_begin_transaction($db);
    try{
        mysqli_query($db,"UPDATE app_role_permission SET status=1 WHERE user=0 AND role='admin' AND permission_key='admin.status.view'");
        $session=['acts_user_id'=>$owner];$r=acts_demo_protection_audit($db,$session);
        if($r===null||$r['external_requests']!==0||$r['execution_allowed']||$r['actual_protection_execution_verified']){exit(1);}
        $stable=[];
        foreach($r['providers'] as $p){
            $s=array_values(array_filter($p['symbols'],static fn($v)=>$v['symbol']==='BTCUSDT'))[0]??null;
            if($s===null||$s['position']!=='PROTECTION_LOTS_VERIFIED'||$s['trailing']['state']!=='SAMPLED_PEAK_VERIFIED_NOT_CONTINUOUS'||
                $s['monitors'][0]['state']!=='QUEUED'||$s['queue'][0]['submit_count']!==0){exit(1);}
            $stable[]=['provider'=>$p['provider'],'profile_revision'=>$p['profile_revision'],'lot'=>$s['lot'],'trailing'=>$s['trailing'],
                'reservations'=>array_map(static fn($a)=>[$a['reservation_id'],$a['trigger'],$a['generation'],$a['journal_state']],$s['reservations']),
                'queue'=>array_map(static fn($a)=>[$a['id'],$a['generation'],$a['phase'],$a['submit_count'],$a['cancel_count']],$s['queue']),
                'monitors'=>array_map(static fn($a)=>[$a['id'],$a['cycles'],$a['gap'],$a['state']],$s['monitors'])];
        }
        if(getenv('ACTS_DB_NAME')==='acts_test_demo_restore'){
            $never=static function(){throw new RuntimeException('No fixture/HTTP allowed in restored DB.');};
            if(acts_demo_fixture_scheduler_tick($db,$session,$never)['state']!=='FIXTURE_ONLY_DISABLED'||
                acts_demo_fixture_monitor_tick($db,$session,$never)['state']!=='FIXTURE_ONLY_DISABLED'){exit(1);}
        }
        hash_update($hash,json_encode($stable,JSON_THROW_ON_ERROR));
    }finally{mysqli_rollback($db);}
    echo hash_final($hash).PHP_EOL;
}finally{mysqli_close($db);}
