<?php
declare(strict_types=1);
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/rbac.php';
require __DIR__ . '/../private/services/local_session.php';
require __DIR__ . '/../private/services/market_worker.php';

acts_local_session();
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    exit('Method not allowed.');
}
if (!isset($_SESSION['acts_user_id'])) {
    http_response_code(401);
    exit('Sign in first.');
}
try {
    $db = acts_app_db();
    $allowed = acts_can($db, $_SESSION, 'admin.status.view');
    if ($allowed) {
        try { $health=acts_market_worker_health($db); }
        catch (Throwable $e) { $health=['state'=>'unavailable','worker'=>null,'pairs'=>[]]; }
    }
    mysqli_close($db);
} catch (Throwable $e) {
    http_response_code(503);
    exit('The local account service is unavailable.');
}
if (!$allowed) {
    http_response_code(403);
    exit('Access denied.');
}
function acts_status_html(mixed $v): string
{
    return htmlspecialchars((string)$v,ENT_QUOTES | ENT_SUBSTITUTE,'UTF-8');
}
function acts_status_time(int|string|null $ms): string
{
    return $ms===null ? 'Not yet' : gmdate('Y-m-d H:i:s',intdiv((int)$ms,1000)).' UTC';
}
$healthLabels=[
    'not_started'=>'Not started', 'running'=>'Running', 'healthy'=>'Healthy', 'degraded'=>'Some markets failed',
    'failed'=>'Sync failed', 'heartbeat_missing'=>'Worker heartbeat missing', 'quotes_outdated'=>'Quotes outdated',
    'unavailable'=>'Monitoring unavailable',
];
?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>ACTS Admin Status</title><link rel="stylesheet" href="status.css"></head>
<body><main><p class="badge">LOCAL DEMO · PAPER ONLY</p><h1>Admin status</h1><dl><dt>Live trading</dt><dd>Disabled</dd><dt>Paper orders</dt><dd>Paper simulation only</dd><dt>Access editing</dt><dd>Disabled</dd></dl><section><h2>Market sync worker</h2>
<p role="status"><?=acts_status_html($healthLabels[$health['state']] ?? 'Unknown')?></p>
<p>Read-only CoinDCX telemetry. These snapshots do not place orders or override trade checks.</p>
<?php if ($health['worker']!==null): $worker=$health['worker']; ?>
<dl><dt>Last heartbeat</dt><dd><?=acts_status_html(acts_status_time($worker['heartbeat_ms']))?></dd>
<dt>Last completed</dt><dd><?=acts_status_html(acts_status_time($worker['finished_ms']))?></dd>
<dt>Failed markets</dt><dd><?=(int)$worker['failed_count']?> / <?=(int)$worker['pair_count']?></dd>
<dt>Recovered interruptions</dt><dd><?=(int)$worker['recovery_count']?></dd></dl>
<?php if ($worker['last_recovery_ms']!==null): ?><p>Worker resumed after an interruption at <?=acts_status_html(acts_status_time($worker['last_recovery_ms']))?>.</p><?php endif; ?>
<?php if (!in_array($health['state'],['running','healthy'],true)): ?><p role="alert">Check the scheduler, database and market data. No cached quote is used to settle orders.</p><?php endif; ?>
<ul><?php foreach ($health['pairs'] as $p): ?><li><?=acts_status_html($p['pair'])?> ·
<?=acts_status_html($p['current'] ? 'Fresh' : ($p['error_code'] ?? 'Outdated'))?> · last verified close <?=acts_status_html($p['last_close'] ?? 'None')?>
(<?=acts_status_html(acts_status_time($p['candle_open_ms']))?> candle open)
<?php if ($p['warning_since_ms']!==null): ?><strong role="alert">Repeated sync failure: <?=(int)$p['failure_streak']?> consecutive checks. Warning since <?=acts_status_html(acts_status_time($p['warning_since_ms']))?>.</strong><?php endif; ?></li><?php endforeach; ?></ul>
<?php endif; ?>
</section><p><a href="setup-check.php">Setup check</a> · <a href="risk.php">Paper entry controls</a> · <a href="auto-feed.php">Automatic feed controls</a></p><p><a href="account.php">Back to account</a></p></main></body></html>
