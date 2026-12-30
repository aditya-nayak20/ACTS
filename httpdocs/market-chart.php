<?php
declare(strict_types=1);
require __DIR__.'/../private/config/db.php';
require __DIR__.'/../private/services/local_session.php';
require __DIR__.'/../private/services/market_chart.php';
require __DIR__.'/../private/services/market_worker.php';
acts_local_session();
if (($_SERVER['REQUEST_METHOD']??'GET')!=='GET') { header('Allow: GET'); http_response_code(405); exit('Read only.'); }
if (!isset($_SESSION['acts_user_id'])) { http_response_code(401); exit('Sign in first.'); }
try {
    $db=acts_app_db();
    $allowed=acts_can($db,$_SESSION,'account.view.self');
    $saved=$allowed ? acts_market_saved_pairs($db,(int)$_SESSION['acts_user_id']) : [];
    $defaultPair=$saved[0]??'';
    mysqli_close($db);
    if (!$allowed) { http_response_code(403); exit('Access denied.'); }
} catch (Throwable $e) { http_response_code(503); exit('Market chart unavailable.'); }
header("Content-Security-Policy: default-src 'none'; script-src 'self' https://cdn.socket.io; style-src 'self'; connect-src 'self' wss://stream-spot.coindcx.com; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>ACTS Market Chart</title><link rel="stylesheet" href="status.css"><link rel="stylesheet" href="market-chart.css"><script src="market-chart.js" defer></script><script src="market-stream.js" defer></script></head>
<body><main class="market-chart"><header><p class="badge">MARKET DATA · READ ONLY</p><h1>CoinDCX candlestick chart</h1>
<p>Closed candles saved in the local database. Automatic refresh every 15 seconds. No orders. Live trading OFF.</p>
<nav><a href="paper-dashboard.php">Paper dashboard</a> · <a href="account.php">My account</a></nav></header>
<form id="chart-filters"><label>CoinDCX pair <input id="chart-pair" name="pair" value="<?=htmlspecialchars($defaultPair,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')?>" maxlength="48" pattern="[A-Z0-9]{1,12}-[A-Z0-9]{1,24}_(INR|USDT)" required></label>
<label>Timeframe <select id="chart-interval" name="interval"><option>1m</option><option>15m</option><option>1h</option><option>1d</option></select></label>
<button type="submit">Load chart</button></form>
<div class="chart-status" role="status" id="chart-status">Select a saved or public market pair…</div>
<p id="chart-summary">No verified chart values yet.</p>
<section class="stream-panel" aria-labelledby="live-preview-title"><h2 id="live-preview-title">Public live candle preview</h2>
<p>Optional connection to CoinDCX public spot data. This preview is separate from saved closed candles and never used to execute trades.</p>
<div class="stream-actions"><button id="stream-start" type="button">Start live feed</button><button id="stream-stop" type="button" disabled>Stop live feed</button></div>
<p class="chart-status" id="stream-status" role="status">OFF · no live connection</p>
<p id="stream-price">No verified live candle.</p><p id="stream-details"></p>
<canvas id="stream-candle" width="1000" height="440" role="img" aria-label="Live public candle preview, not trading data"></canvas></section>
<section class="plot"><canvas id="candles" width="1000" height="440" role="img" aria-label="Closed candle price and volume chart"></canvas>
<p class="legend"><span class="green">■ Close ≥ open</span> <span class="red">■ Close &lt; open</span> · lower bars: volume · dashed line: missing time interval</p>
</section>
<details open><summary>Exact latest candle values (UTC)</summary><div class="table-scroll"><table>
<thead><tr><th>Open time (UTC)</th><th>Open</th><th>High</th><th>Low</th><th>Close</th><th>Volume</th></tr></thead>
<tbody id="chart-rows"></tbody></table></div></details>
<p>1m history follows a running market worker. Other intervals need periodic history sync. Stale or missing data is not a trading signal.</p>
<noscript>JavaScript is required to render the chart. The saved history is available through the candle-history CLI.</noscript></main></body></html>
