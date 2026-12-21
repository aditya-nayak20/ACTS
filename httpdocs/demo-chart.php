<?php
declare(strict_types=1);
require __DIR__.'/../private/config/db.php';
require __DIR__.'/../private/services/local_session.php';
require __DIR__.'/../private/services/demo_chart.php';
acts_local_session();
if (($_SERVER['REQUEST_METHOD']??'GET')!=='GET') {header('Allow: GET');http_response_code(405);exit('Read only.');}
if (!isset($_SESSION['acts_user_id'])){http_response_code(401);exit('Sign in first.');}
try {
    $db=acts_app_db();
    if (!acts_can($db,$_SESSION,'admin.status.view')||!acts_can($db,$_SESSION,'risk.control')) {http_response_code(403);exit('Admin access required.');}
    $plans=DemoAutoPlans($db,$_SESSION['acts_user_id']);mysqli_close($db);
} catch(Throwable $e){http_response_code(503);exit('Demo chart unavailable.');}
header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; connect-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
function demo_chart_html(mixed $v):string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>ACTS Demo Exchange Chart</title><link rel="stylesheet" href="status.css"><link rel="stylesheet" href="market-chart.css"><script src="market-chart.js" defer></script><script src="demo-chart.js" defer></script></head>
<body><main class="market-chart"><p class="badge">DEMO MARKET DATA ONLY · LIVE OFF</p><h1>Demo exchange candlestick chart</h1>
<p>Shows only public candles from each saved pair's own sandbox. Both ON and OFF pairs can be viewed. Chart viewing does not change plan status, execute orders or update the historical database. Refresh every 15 seconds while visible.</p>
<nav><a href="demo-pairs.php">Manage pairs</a> · <a href="demo-exchanges.php">Demo exchanges</a></nav>
<?php if(!$plans): ?><p>No saved pairs. Add one first in Demo Pair Settings.</p><?php else: ?>
<form id="demo-chart-form"><label>Saved exchange and pair <select id="demo-chart-plan"><?php foreach($plans as $p): ?><option value="<?=(int)$p['id']?>" data-provider="<?=demo_chart_html($p['provider'])?>" data-symbol="<?=demo_chart_html($p['symbol'])?>"><?=demo_chart_html($p['provider'].' · '.$p['symbol'].' · '.((int)$p['status']===1?'ON':'OFF'))?></option><?php endforeach; ?></select></label>
<label>Timeframe <select id="demo-chart-interval"><option>1m</option><option>15m</option><option>1h</option><option>1d</option></select></label><button type="submit">Load chart</button></form>
<p id="demo-chart-status" class="chart-status" role="status">Loading…</p><p id="demo-chart-summary"></p>
<section class="plot"><canvas id="demo-chart-candles" width="1000" height="440" role="img" aria-label="Demo closed candle price and volume"></canvas>
<p class="legend"><span class="green">■ Close ≥ open</span> · <span class="red">■ Close &lt; open</span> · bars: volume</p></section>
<details open><summary>Exact latest candle values (UTC)</summary><div class="table-scroll"><table><thead><tr><th>Open time</th><th>Open</th><th>High</th><th>Low</th><th>Close</th><th>Volume</th></tr></thead><tbody id="demo-chart-rows"></tbody></table></div></details>
<?php endif; ?><p>Unavailable/stale data is not a trading signal. No real-money orders can be sent from this page.</p></main></body></html>
