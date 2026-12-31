<?php
declare(strict_types=1);
require __DIR__.'/../private/services/demo_protection_audit.php';
require __DIR__.'/../private/services/local_session.php';
acts_local_session();
if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET'){header('Allow: GET');http_response_code(405);exit('Read only.');}
if(!isset($_SESSION['acts_user_id'])){http_response_code(401);exit('Sign in first.');}
try{
    $db=acts_app_db();$report=acts_demo_protection_audit($db,$_SESSION);mysqli_close($db);
    if($report===null){http_response_code(403);exit('Admin access required.');}
}catch(Throwable $e){http_response_code(503);exit('Protective audit unavailable.');}
function dp_h(mixed $v):string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function dp_time(?int $ms):string{
    if($ms===null){return 'Koi saved time nahi';}
    $t=new DateTimeImmutable('@'.intdiv($ms,1000));
    return $t->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('d-m-Y H:i:s').' IST / '.$t->format('d-m-Y H:i:s').' UTC';
}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>ACTS Protective Demo Audit</title><link rel="stylesheet" href="status.css"><link rel="stylesheet" href="market-chart.css"><link rel="stylesheet" href="demo-protection-readiness.css"></head>
<body><main class="market-chart"><p class="badge">READ ONLY · FIXTURE ONLY · LIVE OFF</p>
<h1>Demo Protection Status</h1><p><a href="demo-readiness.php">Demo readiness</a> · <a href="demo-local-preflight.php">Local preflight checklist</a> · <a href="demo-exchanges.php">Demo exchanges</a></p>
<p>Yeh page sirf aapke saved database records check karta hai. Koi external request, real order ya automatic activation nahi hoti.</p>
<div class="protection-notice"><strong>Actual protective execution abhi verified nahi hai.</strong><p>Fixture tests aur local demo exchange alag hain. Actual account access, local protective scheduler aur pilot test baki hain. Live Trading OFF hai.</p></div>
<p>Last audit: <?=dp_h(dp_time($report['checked_ms']))?> · Process: <?=$report['fixture_worker_available']?'Isolated test DB':'Local audit only'?></p>
<ul><?php foreach($report['blockers'] as $b):?><li><?=dp_h($b)?></li><?php endforeach;?></ul>
<?php foreach($report['providers'] as $p):?>
<section class="protection-provider"><h2><?=dp_h($p['provider'])?></h2><div class="protection-grid">
<div><span>API profile</span><strong><?=dp_h($p['profile'])?></strong></div><div><span>Profile revision</span><strong><?=dp_h($p['profile_revision']??'—')?></strong></div>
<div><span>Owner local account scope</span><strong><?=dp_h($p['account_scope'])?></strong></div></div>
<?php if(!$p['symbols']):?><p>Is logged-in user ke koi saved protective pair records nahi hain.</p><?php endif;?>
<?php if($p['symbols_truncated']):?><p>Sirf pehle 12 saved pairs. Baaki records alag review karein; complete readiness assume na karein.</p><?php endif;?>
<?php foreach($p['symbols'] as $s):?>
<article class="protection-symbol"><h3><?=dp_h($s['symbol'])?></h3>
<p>Position: <strong><?=dp_h($s['position'])?></strong> · Reservation: <?=dp_h($s['reservation_control']??'—')?> · Preparation: <?=dp_h($s['preparation_control']??'—')?></p>
<?php if(!empty($s['lot'])): $l=$s['lot'];?>
<div class="protection-grid"><div><span>Oldest FIFO lot</span><strong>#<?=dp_h($l['buy_order_id'])?></strong></div>
<div><span>Open base quantity</span><strong><?=dp_h($l['open_quantity'])?></strong></div>
<div><span>Open cost (USDT)</span><strong><?=dp_h($l['open_cost'])?></strong></div><div><span>Frozen SL / TP (bps)</span><strong><?=dp_h($l['stop_loss_bps'])?> / <?=dp_h($l['take_profit_bps'])?></strong></div>
<div><span>Frozen trailing (bps)</span><strong><?=dp_h($l['trailing_bps']??'Not frozen')?></strong></div></div>
<?php endif;?>
<?php if(!empty($s['trailing'])):$t=$s['trailing'];?>
<p>Trailing: <?=dp_h($t['state'])?> · Sampled peak <?=dp_h($t['sampled_peak']??'—')?> · <?=dp_h($t['sample_count'])?> samples · <?=dp_h(dp_time($t['last_sample_ms']))?>. Yeh continuous market coverage ka proof nahi hai.</p>
<?php endif;?>
<?php if(!empty($s['observations'])):$o=$s['observations'];?>
<p>Latest saved observation: #<?=dp_h($o['id'])?> · <?=dp_h($o['state'])?> · <?=dp_h(dp_time($o['observed_ms']))?></p>
<?php endif;?>
<?php foreach(['reservations'=>'Reservation evidence','queue'=>'Fixture queue','monitors'=>'Fixture monitoring'] as $key=>$title):?>
<h4><?=dp_h($title)?></h4>
<?php if(empty($s[$key])):?><p>Koi saved record nahi.</p><?php else:?>
<div class="table-scroll"><table><thead><tr><th>ID</th><th>State</th><th>Profile generation</th><th>Details</th></tr></thead><tbody>
<?php foreach($s[$key] as $r):?><tr><td><?=dp_h($r['reservation_id']??$r['id'])?></td><td><?=dp_h($r['state'])?></td><td><?=dp_h($r['generation'])?></td><td>
<?php if($key==='reservations'):?><?=dp_h($r['trigger']??'—')?> · <?=dp_h($r['journal_state']??'No journal')?> · <?=dp_h(dp_time($r['reserved_ms']))?>
<?php elseif($key==='queue'):?><?=dp_h($r['phase']??'Not started')?> · Submit <?=dp_h($r['submit_count']??'—')?> / Cancel <?=dp_h($r['cancel_count']??'—')?> · <?=dp_h(dp_time($r['due_ms']))?>
<?php else:?>Cycles <?=dp_h($r['cycles']??'—')?>/<?=dp_h($r['max_cycles']??'—')?> · Interval <?=dp_h($r['interval_seconds']??'—')?>s · Coverage gap <?=$r['gap']===null?'Unknown':($r['gap']?'Yes':'No')?> · Next <?=dp_h(dp_time($r['next_due_ms']))?>
<?php endif;?></td></tr><?php endforeach;?></tbody></table></div>
<?php if(!empty($s['truncated'][$key])):?><p>Latest 5 records shown; purane records bhi review ho sakte hain.</p><?php endif;?>
<?php endif; endforeach;?>
</article><?php endforeach;?></section><?php endforeach;?>
<h2>Next safe checks</h2><ol><li>Local demo profile aur actual provider account access verify karein.</li><li>Opening baseline, matched fills aur actual fee / symbol filters verify karein.</li><li>Protective local scheduler aur pilot separately verify karein; fixture-only queue ko actual order na samjhein.</li></ol>
</main></body></html>
