<?php
declare(strict_types=1);
require __DIR__.'/../private/services/demo_local_preflight.php';
require __DIR__.'/../private/services/local_session.php';
acts_local_session();
if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET'){header('Allow: GET');http_response_code(405);exit('Read only.');}
if(!isset($_SESSION['acts_user_id'])){http_response_code(401);exit('Sign in first.');}
try{
    $db=acts_app_db();$r=acts_demo_local_preflight($db,$_SESSION);mysqli_close($db);
    if($r===null){http_response_code(403);exit('Admin access required.');}
}catch(Throwable $e){http_response_code(503);exit('Local preflight unavailable.');}
function pf_h(mixed $v):string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function pf_time(?int $ms):string{
    if($ms===null){return 'No saved record';}
    $t=new DateTimeImmutable('@'.intdiv($ms,1000));return $t->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('d-m-Y H:i:s').' IST / '.$t->format('d-m-Y H:i:s').' UTC';
}
function pf_steps(array $steps):void{?>
<ol class="preflight-steps"><?php foreach($steps as $s):?><li><strong><?=pf_h($s['id'])?></strong> · <?=pf_h($s['state'])?>
<?php if($s['command']!==null):?><div class="preflight-command"><code><?=pf_h($s['command'])?></code></div><small><?=pf_h($s['kind'])?> · Run manually only</small><?php endif;?></li><?php endforeach;?></ol><?php }
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>ACTS Local Demo Preflight</title><link rel="stylesheet" href="status.css"><link rel="stylesheet" href="market-chart.css"><link rel="stylesheet" href="demo-protection-readiness.css"><link rel="stylesheet" href="demo-local-preflight.css"></head>
<body><main class="market-chart"><p class="badge">METADATA ONLY · NO KEYS READ · LIVE OFF</p><h1>Local Demo Preflight</h1>
<p><a href="demo-readiness.php">Demo readiness</a> · <a href="demo-protection-readiness.php">Protective audit</a> · <a href="api-settings.php">Local API settings</a> · <a href="demo-pairs.php">Pair settings</a></p>
<div class="protection-notice"><strong>Actual demo capability abhi unverified hai.</strong><p>Yeh report profile metadata aur historical receipt integrity check karti hai. API key decrypt nahi hoti, network request nahi jaati. Purana record naye key ka proof nahi hai.</p></div>
<p>Checked <?=pf_h(pf_time($r['checked_ms']))?> · <?=pf_h($r['environment'])?></p>
<div class="protection-grid">
<div><span>PHP / extensions</span><strong><?=$r['php_requirements_valid']?'Compatible':'Review'?></strong></div>
<div><span>Migration history</span><strong><?=pf_h($r['migrations']['applied'])?> / <?=pf_h($r['migrations']['expected'])?> · <?=pf_h($r['migrations']['state'])?></strong></div>
<div><span>Paper entries</span><strong><?=$r['paper_entries_paused']?'Paused':'Review'?></strong></div>
<div><span>Read-only safe posture</span><strong><?=$r['safe_read_only_posture']?'Ready for separately authorized read-only checks':'Pause entries; order/automation OFF karein'?></strong></div></div>
<p><?php foreach($r['flags'] as $k=>$v):?><?=pf_h($k)?>: <?=$v?'ON':'OFF'?> · <?php endforeach;?></p>
<h2>Step-by-step local preparation</h2>
<p>Commands project folder mein correct local PHP CLI se chalayein. Backup restore verify karne se pehle migration na karein. Koi real/live order enable na karein.</p>
<?php pf_steps($r['next_steps']);?>
<?php foreach($r['providers'] as $p):?><section class="protection-provider"><h2><?=pf_h($p['provider'])?></h2>
<p>Profile: <?=pf_h($p['profile'])?> · revision <?=pf_h($p['profile_revision']??'—')?> · actual key capability <?=pf_h($p['actual_capabilities'])?></p>
<p>Saved baseline records <?=pf_h($p['baseline_records'])?> (current key unverified) · unresolved orders <?=pf_h($p['unresolved_orders'])?> · pending terminal fill evidence <?=pf_h($p['terminal_fills_pending']??'—')?></p>
<p><?=pf_h($p['fee_route_support'])?>. Fee endpoint unavailable ho to system ko rokna hai, guess ya paid/mainnet fallback nahi.</p>
<h3>Saved dynamic pair plans</h3>
<?php if(!$p['plans']):?><p>Is user ka koi saved pair plan nahi.</p><?php else:?>
<div class="table-scroll"><table><thead><tr><th>ID</th><th>Pair</th><th>ON/OFF</th><th>Approved configuration</th><th>Protective evidence (no authorization)</th></tr></thead><tbody>
<?php foreach($p['plans'] as $plan):?><tr><td><?=pf_h($plan['id'])?></td><td><?=pf_h($plan['symbol'])?></td><td><?=$plan['enabled']?'ON':'OFF'?></td><td><?=$plan['approved_configuration_valid']?'Locally valid':'Review / OFF'?></td><td><?=pf_h($plan['protective_evidence'])?></td></tr><?php endforeach;?></tbody></table></div><?php endif;?>
<?php if(!empty($p['plans_truncated'])||!empty($p['symbols_truncated'])):?><p>Report bounded hai; 12 se adhik saved records ka separate review karein.</p><?php endif;?>
<h3>Historical capability evidence</h3>
<?php if(!$p['symbols']):?><p>Koi owner-scoped symbol evidence nahi.</p><?php endif;?>
<?php foreach($p['symbols'] as $s):?><article class="protection-symbol"><h4><?=pf_h($s['symbol'])?></h4><p>Basic metadata <?=pf_h($s['instrument']['metadata'])?> · signed fee <?=pf_h($s['instrument']['signed_fee'])?> · BUY band <?=pf_h($s['instrument']['buy_band'])?> · <?=pf_h(pf_time($s['instrument']['observed_ms']))?></p>
<p>Instrument profile: <?=pf_h($s['instrument']['profile_binding'])?></p>
<p>SELL fee/band/book: <?=pf_h($s['exit']['sell_band_fee_book'])?> · <?=pf_h($s['exit']['profile_binding'])?> · <?=pf_h(pf_time($s['exit']['observed_ms']))?></p>
<p>Latest explicit read-only capability: <strong><?=pf_h($s['capability']['state'])?></strong> · <?=pf_h($s['capability']['mode']??'—')?> · <?=pf_h($s['capability']['profile_binding'])?> · <?=pf_h(pf_time($s['capability']['observed_ms']))?></p></article><?php endforeach;?>
<h3>Operator-owned next checks</h3><p>Remote read-only checks ke liye alag permission, actual demo profile aur connections flag chahiye. Orders/automation OFF rakhein. Yeh commands page se execute nahi hoti.</p>
<?php pf_steps($p['next_steps']);?>
</section><?php endforeach;?>
<p>Actual provider read-only capability check ko local operator alag se run karein; protective local authorization aur demo pilot abhi pending hain. Fixture result ko actual trading success na samjhein.</p>
</main></body></html>
