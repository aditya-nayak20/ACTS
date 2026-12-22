<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='local') { exit(64); }
require __DIR__.'/../private/services/demo_pilot.php';
$action=$argv[1]??'';$raw=$argv[2]??'';
if (!preg_match('/\A[1-9][0-9]{0,9}\z/',$raw)) { exit(64); }
$session=['acts_user_id'=>(int)$raw];
try {
    $db=acts_app_db();
    if (!acts_can($db,$session,'admin.status.view')||!acts_can($db,$session,'risk.control')) { exit(2); }
    if ($action==='tick-all'&&$argc===3) {
        $plans=DemoAutoPlans($db,$session['acts_user_id'],true);
        if (count($plans)>12) { fwrite(STDERR,"More than 12 enabled plans; review configuration.\n");exit(2); }
        $out=['results'=>[],'live'=>false];
        foreach ($plans as $plan) { $out['results'][]=['id'=>(int)$plan['id']]+acts_demo_auto_tick_logged($db,$session,(int)$plan['id']); }
    } elseif ($action==='list'&&$argc===3) {
        $out=['plans'=>DemoAutoPlans($db,$session['acts_user_id']),'live'=>false];
    } elseif ($action==='enable'&&$argc===9&&preg_match('/\A[1-9][0-9]{0,9}\z/',$argv[5])&&preg_match('/\A[1-5]\z/',$argv[7])) {
        $f=['provider'=>$argv[3],'symbol'=>$argv[4],'strategy_id'=>(int)$argv[5],'quantity'=>$argv[6],'max_daily_attempts'=>(int)$argv[7]];
        $out=['enabled'=>acts_demo_auto_enable($db,$session,$f,$argv[8]),'live'=>false];
    } elseif (in_array($action,['tick','disable'],true)&&$argc===4&&preg_match('/\A[1-9][0-9]{0,9}\z/',$argv[3])) {
        $out=$action==='tick'?acts_demo_auto_tick_logged($db,$session,(int)$argv[3]):
            ['disabled'=>acts_demo_auto_control($db,$session,'off',[],(int)$argv[3]),'live'=>false];
    } else {
        fwrite(STDERR,"Usage: demo-auto.php list ADMIN_ID | enable ADMIN_ID PROVIDER SYMBOL STRATEGY_ID QTY DAILY_MAX 'ENABLE DEMO AUTO' | tick ADMIN_ID PLAN_ID | tick-all ADMIN_ID | disable ADMIN_ID PLAN_ID\n");
        exit(64);
    }
    mysqli_close($db);
    echo json_encode($out,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT).PHP_EOL;
    $ticks=$action==='tick-all'?($out['results']??[]):($action==='tick'?[$out]:[]);
    foreach($ticks as $tick){if(($tick['pilot_recorded']??false)!==true){exit(2);}}
    exit(0);
} catch(Throwable $e) { fwrite(STDERR,"Demo auto unavailable; no live orders.\n");exit(1); }
