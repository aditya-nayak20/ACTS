<?php
declare(strict_types=1);
require __DIR__.'/../private/services/demo_readiness.php';
require __DIR__.'/../private/services/local_session.php';
acts_local_session();
if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET'){header('Allow: GET');http_response_code(405);exit('Read only.');}
if(!isset($_SESSION['acts_user_id'])){http_response_code(401);exit('Sign in first.');}
try{
    $db=acts_app_db();$report=acts_demo_readiness($db,$_SESSION);mysqli_close($db);
    if($report===null){http_response_code(403);exit('Admin access required.');}
}catch(Throwable $e){http_response_code(503);exit('Demo readiness unavailable.');}
function ready_h(mixed $v):string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>ACTS Demo Readiness</title><link rel="stylesheet" href="status.css"><link rel="stylesheet" href="market-chart.css"></head>
<body><main class="market-chart"><p class="badge">VIRTUAL FUNDS ONLY · LIVE OFF</p><h1>Demo Trading Readiness</h1><p><a href="demo-exchanges.php">Demo Exchanges</a> · <a href="demo-protection-readiness.php">Protective demo audit</a> · <a href="demo-local-preflight.php">Local preflight checklist</a></p>
<p>Local diagnostic only. A passing local checklist does not verify a connected exchange, available virtual funds, the scheduler, order placement, profitability or readiness for live trading. Do not resume the paper stop merely to obtain a passing report.</p>
<h2>Local process and rules</h2><ul><?php foreach($report['flags'] as $k=>$v): ?><li><?=ready_h($k)?>: <?=$v?'ON':'OFF'?></li><?php endforeach; ?>
<li>Paper control: <?=$report['paper_control_resumed']?'Resumed':'Paused / unavailable'?></li>
<li>USDT risk rules: <?=$report['usdt_risk_rules_valid']?'Valid':'Missing / invalid'?></li>
<li>Enabled plans: <?=ready_h($report['enabled_plan_count'])?> (maximum 12 for all-plan scheduler)</li></ul>
<?php foreach($report['provider_reports'] as $p): ?>
<section><h2><?=ready_h($p['provider'])?></h2><p><?=ready_h($p['state'])?></p>
<ul><li>API profile: <?=ready_h($p['profile'])?></li><li>Opening baseline: <?=$p['opening_baseline_valid']?'Valid stored record':'Required / unverified'?></li>
<li>Enabled plans: <?=ready_h($p['enabled_plans'])?></li><li>Unresolved orders: <?=ready_h($p['unresolved_orders'])?></li>
<li>Terminal fills pending: <?=ready_h($p['terminal_fills_pending'])?></li>
<li>Last recorded start: <?=$p['last_recorded_start_epoch']===null?'No evidence':ready_h(gmdate('Y-m-d H:i:s',$p['last_recorded_start_epoch'])).' UTC'?></li>
<li>Last recorded finish: <?=$p['last_recorded_finish_epoch']===null?'No evidence':ready_h(gmdate('Y-m-d H:i:s',$p['last_recorded_finish_epoch'])).' UTC'?></li></ul>
<?php if($p['blockers']): ?><h3>Local blockers</h3><ul><?php foreach($p['blockers'] as $b): ?><li><?=ready_h($b)?></li><?php endforeach; ?></ul><?php endif; ?>
<table><thead><tr><th>Enabled pair</th><th>Strategy and quantity configuration</th></tr></thead><tbody><?php foreach($p['plans'] as $plan): ?>
<tr><td><?=ready_h($plan['symbol'])?></td><td><?=$plan['configuration_valid']?'Locally valid':'Review required'?></td></tr><?php endforeach; ?></tbody></table></section>
<?php endforeach; ?>
<h2>Actual verification still required</h2><ol><li>Run each demo account connection check on the local PC.</li><li>Read a fresh candle and verify symbol filters; capture/check virtual wallet baseline.</li><li>Review a separate virtual buy/sell and verify fills/fees.</li><li>Register and verify the scheduler; review pilot evidence daily.</li></ol>
<p><a href="api-settings.php">API settings</a> · <a href="demo-pairs.php">Pair settings</a> · <a href="demo-pilot.php">Pilot evidence</a></p></main></body></html>
