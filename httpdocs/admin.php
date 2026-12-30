<?php
declare(strict_types=1);
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/rbac.php';
require __DIR__ . '/../private/services/local_session.php';
require __DIR__ . '/../private/services/market_feed_health.php';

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
$feed=null; $feedNotice='';
try {
    $db = acts_app_db();
    $allowed = acts_can($db, $_SESSION, 'admin.status.view');
    if ($allowed) {
        try { $health=acts_market_worker_health($db); }
        catch (Throwable $e) { $health=['state'=>'unavailable','worker'=>null,'pairs'=>[]]; }
        $expected=acts_market_worker_config($db,getenv('ACTS_MARKET_PAIRS'));
        if ($expected===null) {
            $feedNotice='Market pair configuration is invalid or exceeds four monitored pairs.';
        } elseif ($expected===[]) {
            $feedNotice='No saved active markets or explicit monitored pairs configured.';
        } else {
            try { $feed=acts_market_feed_report($db,$expected); }
            catch (Throwable $e) { $feedNotice='Market feed health is unavailable. Check the local database and migrations.'; }
        }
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
function acts_status_age(?int $ms): string
{
    return match (true) {
        $ms===null=>'Not recorded',
        $ms<0=>'Clock mismatch',
        default=>intdiv($ms,1000).' s ago',
    };
}
$feedIssues=[
    'NOT_STARTED'=>'The worker has not recorded its first run.',
    'HEARTBEAT_OUTDATED'=>'The worker heartbeat is old or its clock is inconsistent.',
    'PAIR_CONFIGURATION_MISMATCH'=>'The worker’s last pair list differs from this web process.',
    'LAST_RUN_NOT_HEALTHY'=>'The last worker status is not healthy.',
];
$feedData=['FRESH'=>'Fresh','MISSING'=>'Missing data','OUTDATED'=>'Outdated data','SYNC_ERROR'=>'Sync error'];
$feedBlocks=['AUTO_FEED_PAUSED'=>'Automatic feed paused','AUTO_FEED_UNVERIFIED'=>'Automatic feed not verified'];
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
</section>
<section aria-labelledby="market-feed-health">
<h2 id="market-feed-health">Market Feed Health</h2>
<p>Expected pairs come from this web process. Use the same market pair settings for the worker. This check reads saved data, not CoinDCX, and does not certify that trades are allowed.</p>
<?php if ($feed===null): ?>
<p role="alert"><?=acts_status_html($feedNotice)?></p>
<?php else: ?>
<p role="status"><?=$feed['state']==='FEED_READY' ? 'Feed checks passed' : 'Review required'?></p>
<?php if ($feed['worker_issues']): ?><ul><?php foreach ($feed['worker_issues'] as $issue): ?>
<li><?=acts_status_html($feedIssues[$issue]??'Worker status unavailable.')?></li>
<?php endforeach; ?></ul><?php endif; ?>
<?php foreach ($feed['pairs'] as $pair): ?>
<h3><?=acts_status_html($pair['pair'])?></h3>
<dl>
<dt>Saved data</dt><dd><?=acts_status_html($feedData[$pair['data']]??'Unknown')?></dd>
<dt>Last successful sync</dt><dd><?=acts_status_html(acts_status_age($pair['last_success_age_ms']))?></dd>
<dt>Consecutive sync failures</dt><dd><?=$pair['consecutive_failures']?></dd>
<dt>Automatic feed</dt><dd><?=acts_status_html($pair['automatic_feed_block']===null
    ? 'No feed block' : ($feedBlocks[$pair['automatic_feed_block']]??'Unverified'))?></dd>
</dl>
<?php endforeach; ?>
<?php endif; ?>
</section><p><a href="market-chart.php">Market chart</a> · <a href="demo-exchanges.php">Demo Exchanges</a> · <a href="paper-pilot.php">Paper Pilot Evidence</a> · <a href="live-trading.php">Live Trading OFF</a> · <a href="developer-dashboard.php">Developer Dashboard</a> · <a href="master-trading-rules.php">Master Trading Rules</a> · <a href="admin-access.php">Admin Access Overview</a> · <a href="setup-check.php">Setup check</a> · <a href="api-settings.php">API settings</a> · <a href="risk.php">Paper entry controls</a> · <a href="auto-feed.php">Automatic feed controls</a></p><p><a href="account.php">Back to account</a></p></main></body></html>
