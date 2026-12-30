<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='test'||getenv('ACTS_DB_NAME')!=='acts_test') { exit(1); }
require __DIR__.'/../private/config/db.php';
require __DIR__.'/../private/services/live_readiness.php';
require __DIR__.'/../private/services/live_order_preview.php';
require_once __DIR__.'/../private/services/live_order_journal.php';
function controls_expect(bool $ok,string $message): void { if (!$ok) { throw new RuntimeException($message); } }
$full=['expected_minutes'=>1440,'paper_completed_minutes'=>1440,'missing_paper_minutes'=>0,'paper_incomplete'=>0,'unresolved'=>0];
$gap=array_replace($full,['paper_completed_minutes'=>1439,'missing_paper_minutes'=>1]);
$window=acts_live_pilot_window(array_merge(array_fill(0,5,$full),[$gap],array_fill(0,9,$full)));
controls_expect($window['complete_days']===14&&$window['longest_run']===9&&!$window['execution_allowed'],'Interrupted pilot counted as continuous.');
$window=acts_live_pilot_window(array_fill(0,15,$full));
controls_expect($window['longest_run']===15&&$window['review_required']&&!$window['execution_allowed'],'Perfect fixture enabled live.');
$db=acts_app_db();
$ids=array_column(mysqli_fetch_all(mysqli_query($db,"SELECT id,email FROM app_user WHERE email IN ('a@example.invalid','c@example.invalid')"),MYSQLI_ASSOC),'id','email');
$admin=['acts_user_id'=>(int)$ids['c@example.invalid']];$user=['acts_user_id'=>(int)$ids['a@example.invalid']];
$prior=(int)mysqli_fetch_row(mysqli_query($db,"SELECT status FROM app_role_permission WHERE user=0 AND role='admin' AND permission_key='admin.status.view'"))[0];
mysqli_execute_query($db,"UPDATE app_role_permission SET status=1 WHERE user=0 AND role='admin' AND permission_key='admin.status.view'");
try {
    putenv('ACTS_ENABLE_LIVE_TRADING=1');
    $status=acts_live_readiness($db,$admin);
    controls_expect($status!==null&&$status['mode']==='OFF'&&!$status['execution_allowed']&&!$status['can_enable']&&
        $status['checks']['paper_pilot']==='fixture_only_not_live_evidence'&&$status['checks']['real_order_transport']==='not_implemented',
        'Environment override unlocked live or synthetic evidence accepted.');
    controls_expect(acts_live_readiness($db,$user)===null&&acts_live_dashboard_stop_paper($db,$user)['state']==='denied','User gained admin action.');
    controls_expect(acts_live_journal_review($db,$user)===null,'Journal review leaked to non-admin.');
    controls_expect(acts_live_demo_evidence($db,$user)===null,'Demo evidence leaked to non-admin.');
    $demo=$status['demo_evidence'];
    controls_expect($demo!==null&&$demo['state']==='fixture_only_not_live_evidence'&&$demo['external_requests']===0&&
        !$demo['execution_allowed']&&!$demo['live']&&count($demo['providers'])===2&&
        $status['checks']['demo_pilot_and_reconciliation']==='fixture_only_not_live_evidence','Demo fixture could be treated as live evidence.');
    foreach($demo['providers'] as $provider){
        $expected=(int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT COUNT(*) FROM app_demo_auto_plan WHERE user=? AND provider=? AND status=1',[$admin['acts_user_id'],$provider['provider']]))[0];
        controls_expect($provider['enabled_plans']===$expected&&!$provider['execution_allowed']&&$provider['state']==='fixture_only_not_live_evidence','Wrong dynamic owner/plan scope.');
        foreach($provider['plans'] as $plan){
            $row=DemoAutoPlan($db,$plan['plan_id']);
            controls_expect((int)$row['user']===$admin['acts_user_id']&&$row['provider']===$provider['provider']&&$row['symbol']===$plan['symbol'],'Other owner or static pair used.');
        }
    }
    $before=acts_live_journal_review($db,$admin);
    $intent=['client_order_id'=>'acts-'.bin2hex(random_bytes(16)),'market'=>'BTCUSDT','side'=>'buy','total_quantity'=>'1.25','price_per_unit'=>'100.00'];
    $created=acts_live_journal_stage($db,$admin['acts_user_id'],$intent);
    $review=acts_live_journal_review($db,$admin);
    controls_expect($review['intents']===$before['intents']+1&&$review['inconsistent']===0&&
        !$review['execution_allowed']&&!$review['retry_allowed'],'Valid admin fixture review failed.');
    mysqli_execute_query($db,'UPDATE app_live_order_intent SET revision=1 WHERE id=? AND user=?',[$created['id'],$admin['acts_user_id']]);
    try{
        $review=acts_live_journal_review($db,$admin);
        controls_expect($review['state']==='inconsistent_history_review_required'&&$review['inconsistent']===1&&
            !acts_live_readiness($db,$admin)['can_enable'],'Missing history not detected or live unlocked.');
    }finally{
        mysqli_execute_query($db,'UPDATE app_live_order_intent SET revision=0 WHERE id=? AND user=?',[$created['id'],$admin['acts_user_id']]);
    }
    $current=(int)RiskControl($db,'paper_entries')['status'];
    if ($current===0) { controls_expect(RiskControlStat($db,1,$admin['acts_user_id'],0),'Unable to prepare paper fixture.'); }
    $auditBefore=count(SystemAudits($db,[]));
    $stop=acts_live_dashboard_stop_paper($db,$admin);
    controls_expect($stop['state']==='paused'&&!$stop['execution_allowed']&&(int)RiskControl($db,'paper_entries')['status']===0,'Dashboard emergency stop failed.');
    controls_expect(acts_live_dashboard_stop_paper($db,$admin)['state']==='already_paused'&&count(SystemAudits($db,[]))===$auditBefore+1,
        'Stop replay duplicated audit or changed state.');
    mysqli_query($db,'CREATE TEMPORARY TABLE app_system_audit_event (dummy INT)');
    try {
        controls_expect(RiskControlStat($db,1,$admin['acts_user_id'],0),'Unable to simulate audit fault.');
        controls_expect(acts_live_dashboard_stop_paper($db,$admin)['state']==='paused_audit_unavailable'&&
            (int)RiskControl($db,'paper_entries')['status']===0,'Audit fault blocked stop.');
    } finally { mysqli_query($db,'DROP TEMPORARY TABLE app_system_audit_event'); }
    controls_expect(!acts_live_readiness($db,$admin)['can_enable'],'Emergency stop altered live lock.');
    controls_expect(acts_live_risk_plan_view($db,$admin)===['INR'=>null,'USDT'=>null],'Live risk defaults must be empty.');
    $draft=['max_order_minor'=>'10.00','max_exposure_minor'=>'30.00','max_daily_loss_minor'=>'2.00','max_fee_minor'=>'0.10','stop_loss_bps'=>'2.00','take_profit_bps'=>'4.00'];
    controls_expect(!acts_live_risk_plan_save($db,$user,'INR',$draft,'SAVE OFF DRAFT')&&
        !acts_live_risk_plan_save($db,$admin,'INR',$draft,'ENABLE LIVE'),'Unauthorized or live enable succeeded.');
    controls_expect(!acts_live_risk_plan_save($db,$admin,'INR',array_replace($draft,['max_order_minor'=>'31.00']),'SAVE OFF DRAFT'),'Invalid risk cap accepted.');
    foreach(['INR','USDT'] as $quote){controls_expect(acts_live_risk_plan_save($db,$admin,$quote,$draft,'SAVE OFF DRAFT'),'Draft save failed.');}
    $rules=acts_live_risk_plan_view($db,$admin);
    controls_expect($rules['INR']['stop_loss_bps']===200&&$rules['USDT']['take_profit_bps']===400&&
        (int)LiveRiskPlan($db,$admin['acts_user_id'],'INR')['status']===0,'Wrong precision or draft active.');
    controls_expect(acts_live_risk_plan_save($db,$admin,'INR',array_replace($draft,['stop_loss_bps'=>'1.50']),'SAVE OFF DRAFT')&&
        acts_live_risk_plan_view($db,$admin)['INR']['stop_loss_bps']===150&&
        acts_live_risk_plan_view($db,$admin)['USDT']['stop_loss_bps']===200,'Edit or currency isolation failed.');
    $preview=['symbol'=>'BTCINR','side'=>'buy','quantity'=>'0.001','price'=>'9000','available_base'=>'0','available_quote'=>'20','exposure'=>'20','daily_loss'=>'0'];
    controls_expect(acts_live_order_preview($db,$admin,$preview)['draft_checks_match']&&acts_live_order_preview($db,$user,$preview)['reason']==='ACCESS_DENIED','Preview owner or draft lookup failed.');
    controls_expect(!acts_live_order_preview($db,$admin,$preview)['execution_allowed'],'Preview authorized execution.');
    $status=acts_live_readiness($db,$admin);
    controls_expect($status['mode']==='OFF'&&!$status['execution_allowed']&&!$status['can_enable']&&$status['checks']['live_risk_drafts']==='drafts_saved_not_active'&&
        !LiveRiskPlanStat($db,$admin['acts_user_id'],'INR',1),'Saved drafts unlocked live.');

} finally {
    putenv('ACTS_ENABLE_LIVE_TRADING');
    mysqli_execute_query($db,"UPDATE app_role_permission SET status=? WHERE user=0 AND role='admin' AND permission_key='admin.status.view'",[$prior]);
    mysqli_close($db);
}
echo "PASS: continuous pilot evidence, locked live controls, authorization and idempotent audited emergency stop.\n";
