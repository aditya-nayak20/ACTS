<?php
declare(strict_types=1);
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/local_session.php';
require __DIR__ . '/../private/services/live_readiness.php';

acts_local_session();
header('Cache-Control: private, no-store');
if (!isset($_SESSION['acts_user_id'])) { http_response_code(401); exit('Sign in first.'); }
if (($_SERVER['REQUEST_METHOD']??'GET')!=='GET') {
    header('Allow: GET'); http_response_code(405); exit('Live execution is unavailable. No action was taken.');
}
try {
    $db=acts_app_db();
    try { $status=acts_live_readiness($db,$_SESSION); }
    finally { mysqli_close($db); }
    if ($status===null) { http_response_code(403); exit('Administrator access required.'); }
} catch (Throwable $e) { http_response_code(503); exit('Readiness unavailable. Live trading remains OFF.'); }
$labels=[
 'php_database'=>'PHP and MySQL','migrations'=>'Migration history','market_worker'=>'Saved market data',
 'cycle_recovery'=>'Paper cycle recovery','paper_pilot'=>'10–15 day actual paper pilot',
 'exchange_credentials_and_ip'=>'CoinDCX connection and IP binding','live_order_safety'=>'Live execution safety',
 'live_release_review'=>'Separate release review',
];
function acts_live_html(string $s): string { return htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Live Trading · ACTS</title><link rel="stylesheet" href="status.css"></head>
<body><main><p class="badge">PAPER MODE ONLY</p><h1>Live Trading</h1>
<p role="status"><strong>Live Trading OFF</strong></p>
<button type="button" disabled aria-describedby="live-lock">Live Trading ON</button>
<p id="live-lock">Locked: this build cannot place real-money orders. There is no live order connection. No setting or URL can enable it.</p>
<h2>Readiness checklist</h2><dl>
<?php foreach ($status['checks'] as $name=>$value): ?>
<dt><?=acts_live_html($labels[$name])?></dt><dd><?=acts_live_html(str_replace('_',' ',$value))?></dd>
<?php endforeach; ?>
</dl>
<p>Paper test results are not automatically treated as live approval. Do not enter exchange secrets here or in GitHub.</p>
<p><a href="risk.php">Paper Emergency Stop</a> · <a href="admin.php">Admin Status</a></p>
</main></body></html>
