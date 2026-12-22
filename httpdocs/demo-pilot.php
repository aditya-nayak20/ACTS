<?php
declare(strict_types=1);
require __DIR__.'/../private/services/demo_pilot.php';
require __DIR__.'/../private/services/local_session.php';
acts_local_session();
if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET'){header('Allow: GET');http_response_code(405);exit('Read only.');}
if(!isset($_SESSION['acts_user_id'])){http_response_code(401);exit('Sign in first.');}
try{
    $db=acts_app_db();
    if(!acts_can($db,$_SESSION,'admin.status.view')||!acts_can($db,$_SESSION,'risk.control')){http_response_code(403);exit('Admin access required.');}
    $plans=DemoAutoPlans($db,$_SESSION['acts_user_id']);$raw=$_GET['plan']??null;$report=null;
    if($raw!==null&&(!is_string($raw)||!preg_match('/\A[1-9][0-9]{0,9}\z/',$raw))){http_response_code(400);exit('Invalid plan.');}
    $plan=$raw===null?(int)($plans[0]['id']??0):(int)$raw;
    if($plan>0){$report=acts_demo_pilot_report($db,$_SESSION,$plan);if($report===null){http_response_code(403);exit('Plan unavailable.');}}
    mysqli_close($db);
}catch(Throwable $e){http_response_code(503);exit('Demo pilot evidence unavailable.');}
function pilot_h(mixed $v):string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>ACTS Demo Pilot Evidence</title><link rel="stylesheet" href="status.css"><link rel="stylesheet" href="market-chart.css"></head>
<body><main class="market-chart"><p class="badge">VIRTUAL FUNDS ONLY · LIVE OFF</p><h1>Demo Pilot Evidence</h1>
<p><a href="demo-exchanges.php">Demo Exchanges</a></p><p>Last 15 complete UTC days per saved plan. Missing minutes include planned downtime and absent schedules. A finished check may be blocked, status-only, or produce no signal; it is not a trade, proof of uninterrupted uptime or profit.</p>
<?php if(!$plans): ?><p>No demo plans configured.</p><?php else: ?>
<form method="get"><label>Saved plan <select name="plan"><?php foreach($plans as $p): ?>
<option value="<?=pilot_h($p['id'])?>" <?=(int)$p['id']===$plan?'selected':''?>><?=pilot_h($p['provider'].' '.$p['symbol'].' · '.((int)$p['status']===1?'ON':'OFF'))?></option>
<?php endforeach; ?></select></label> <button>View</button></form>
<?php if($report!==null): ?>
<h2><?=pilot_h($report['provider'].' '.$report['symbol'])?> · <?=$report['enabled']?'ON':'OFF'?></h2>
<div class="table-scroll"><table><thead><tr><th>UTC day</th><th>Started minutes</th><th>Finished minutes</th><th>Missing finished minutes</th><th>Incomplete runs</th><th>Request runs</th><th>Status recovery</th><th>No signal</th><th>Acknowledged orders</th><th>Other/review</th></tr></thead><tbody>
<?php foreach($report['daily'] as $d): ?><tr><?php foreach(['date','started_minutes','finished_minutes','missing_finished_minutes','incomplete_runs','request_runs','recovery_runs','no_signal_runs','acknowledged_runs','review_runs'] as $k): ?><td><?=pilot_h($d[$k])?></td><?php endforeach; ?></tr><?php endforeach; ?>
</tbody></table></div>
<h2>Recent run evidence (including today)</h2><div class="table-scroll"><table><thead><tr><th>Started UTC</th><th>Last update UTC</th><th>Record status</th><th>Result</th><th>Request attempted</th><th>Status recovery</th></tr></thead><tbody>
<?php foreach($report['recent'] as $r): ?><tr><td><?=pilot_h($r['created'])?></td><td><?=pilot_h($r['modified'])?></td><td><?=(int)$r['status']===3?'Incomplete':'Finished'?></td><td><?=pilot_h($r['result_state'])?></td><td><?=pilot_h($r['request_attempted'])?></td><td><?=pilot_h($r['recovery_only'])?></td></tr><?php endforeach; ?>
</tbody></table></div><?php endif; endif; ?>
<p>Read only. No orders, keys, balances or automatic mode changes are exposed here.</p></main></body></html>
