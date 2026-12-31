<?php
declare(strict_types=1);
require __DIR__.'/../private/config/db.php';
require __DIR__.'/../private/services/local_session.php';
require __DIR__.'/../private/services/paper_decision_report.php';
acts_local_session();header('Cache-Control: private, no-store');
if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET'){header('Allow: GET');http_response_code(405);exit('Read only.');}
if(!isset($_SESSION['acts_user_id'])){http_response_code(401);exit('Sign in first.');}
$id=isset($_GET['event'])?filter_var($_GET['event'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]):null;
if($id===false){http_response_code(400);exit('Invalid event.');}
try{$db=acts_app_db();$r=acts_paper_decision_report($db,$_SESSION,$id);mysqli_close($db);
    if($r===null){http_response_code(403);exit('Access denied or event not found.');}
}catch(Throwable $e){http_response_code(503);exit('Decision evidence unavailable.');}
function d_h(mixed $s):string{return htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function d_time(int $ms):string{$t=new DateTimeImmutable('@'.intdiv($ms,1000));return $t->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('d-m-Y H:i:s').' IST / '.$t->format('d-m-Y H:i:s').' UTC';}
function d_micros(int $n):string{return intdiv($n,1000000).'.'.str_pad((string)($n%1000000),6,'0',STR_PAD_LEFT);}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Paper Decision Evidence · ACTS</title><link rel="stylesheet" href="status.css"></head><body><main>
<p class="badge">PAPER ONLY · READ ONLY · LIVE OFF</p><h1>My Trading Decisions</h1>
<p>Rule-based setup, actual saved candle input, NO TRADE ka reason aur verified fictional fill. Yeh AI prediction nahi hai. No settings change, no order, no network.</p>
<p><a href="paper-auto.php">My paper plans</a> · <a href="paper-dashboard.php">Paper dashboard</a> · <a href="paper-decision-evidence.php">Recent decisions</a></p>
<?php if($r['events']===[]):?><p>Abhi koi saved decision nahi.</p><?php endif;?>
<?php foreach($r['events'] as $e):$c=$e['decision_context'];?><article>
<h2><?=d_h($e['pair'])?> · <?=d_h($e['outcome']==='fill'?'PAPER FILL':'NO TRADE')?> · <?=d_h($e['reason'])?></h2>
<p>Plan #<?=d_h($e['plan_id'])?> · Strategy #<?=d_h($e['strategy_id'])?> · Event #<?=d_h($e['id'])?> · <?=d_h(d_time((int)$e['created_at']*1000))?></p>
<p>Evidence: <?=d_h($e['evidence_state'])?> · <?=d_h($e['bucket_kind'])?> <?=d_h(d_time((int)$e['bucket_ms']))?></p>
<?php if($c!==null):?><p>Source mode <?=d_h($c['mode'])?> · Feed check <?=d_h($c['feed_check'])?> · Data <?=d_h($e['data_check'])?></p>
<?php if($c['setup']!==null):$s=$c['setup'];?><p>Saved setup <?=d_h($s['title'])?> v<?=d_h($s['version'])?> · <?=d_h($s['signal_rule'])?> · min move <?=d_h($s['signal_min_move_bps'])?> bps · saved status <?=d_h($s['status'])?></p><?php else:?><p>Setup at decision time not recorded.</p><?php endif;?>
<?php if($c['market']!==null):?><p>Timeframe 1m · Source <?=d_h($c['market']['source'])?> · Observed <?=d_h(d_time($c['market']['observed_ms']))?></p>
<ul><?php foreach(array_reverse($c['market']['closes']) as $m):?><li><?=d_h(d_time($m['open_ms']))?> · close <?=d_h($m['close_micros']===null?'Unverified':d_micros($m['close_micros']))?></li><?php endforeach;?></ul>
<?php else:?><p>Exact candle inputs not recorded.</p><?php endif;?>
<p>Rule signal: <?=d_h($c['signal_evaluated']?($c['signal_side']??'NO SIGNAL'):'Not evaluated')?> · Protective override: <?=d_h($c['exit_override']??'None recorded')?> · Selected side: <?=d_h($e['side']??'None')?></p>
<?php if(isset($c['settlement'])):?><p>Saved settlement checks: <?=d_h($c['settlement']['checks'])?> · order limit <?=d_h($c['settlement']['order_limit'])?> · drawdown BUY check <?=$c['settlement']['drawdown_buy_gate_active']===null?'Not applicable':($c['settlement']['drawdown_buy_gate_active']?'ON':'OFF')?></p>
<details><summary>Saved risk settings (minor units / bps)</summary><ul><?php foreach($c['settlement']['risk_rules'] as $k=>$v):?><li><?=d_h($k)?>: <?=d_h($v)?></li><?php endforeach;?></ul></details>
<?php else:?><p>Successful settlement risk values not recorded; saved outcome reason above.</p><?php endif;?>
<?php else:?><p>Historical inputs absent or require review. Current chart/rules se past decision guess nahi karte.</p><?php endif;?>
<p>Fill link: <?=d_h($e['fill_state'])?><?php if($e['verified_simulated_fill']!==null):$f=$e['verified_simulated_fill'];?> · #<?=d_h($f['id'])?> · <?=d_h(d_micros((int)$f['close_micros']))?> · amount <?=d_h($f['notional_minor'])?> minor · fee <?=d_h($f['fee_minor'])?> minor<?php endif;?></p>
</article><?php endforeach;?>
<?php if($r['truncated']):?><p>Recent 50 decisions only; no older records deleted.</p><?php endif;?>
</main></body></html>
