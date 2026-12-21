<?php
declare(strict_types=1);
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/local_session.php';
require __DIR__ . '/../private/services/paper_readiness.php';

acts_local_session();
header('Cache-Control: private, no-store');
if (($_SERVER['REQUEST_METHOD']??'GET')!=='GET') { header('Allow: GET'); http_response_code(405); exit('Read only.'); }
if (!isset($_SESSION['acts_user_id'])) { http_response_code(401); exit('Sign in first.'); }
try {
    $db=acts_app_db();
    $check=acts_paper_setup_readiness($db,$_SESSION);
    mysqli_close($db);
    if ($check===null) { http_response_code(403); exit('Administrator access required.'); }
} catch (Throwable $e) { http_response_code(503); exit('Setup check unavailable.'); }
$worker=[
    'healthy'=>'Recent heartbeat and fresh snapshots detected. This alone does not prove that the scheduler repeats.',
    'running'=>'A recent sync is running. Check again after it finishes.',
    'not_started'=>'No heartbeat yet. Run market sync once, then verify the next run starts on its own.',
    'heartbeat_missing'=>'No recent heartbeat. Check your scheduler and database connection.',
    'degraded'=>'Some market data checks failed. See Admin Status for the affected pairs.',
    'failed'=>'Market sync failed. Check the worker and its latest error.',
    'quotes_outdated'=>'Worker is reachable, but its snapshots are stale or missing.',
    'unavailable'=>'Worker status could not be verified.',
    'not_checked'=>'Check the database and migration state first.',
];
$paper=['paused'=>'Paused by Emergency Stop.','open'=>'Open for demo orders only.','unknown'=>'Control state could not be verified.',
    'not_checked'=>'Check the database and migration state first.'];
$router=['off'=>'Off. Not needed for normal paper trading.','key_missing'=>'Enabled but no valid-looking local key was found.',
    'configured_unverified'=>'Configured in this PHP process. The key and provider connection were not tested.'];
$schema=$check['migrations'];
?>
<!doctype html><html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>ACTS Setup Check</title><link rel="stylesheet" href="status.css">
</head><body><main>
<p class="badge">READ ONLY · PAPER ONLY</p><h1>ACTS setup check</h1>
<p>This page does not run migrations, start jobs, call OpenRouter or place orders.</p>
<section><h2>PHP and database</h2>
<p>PHP: <?=$check['php'] ? '64-bit PHP with mysqli and curl available.' : 'Use 64-bit PHP 8.3+ with mysqli and curl.'?></p>
<p>Database: <?=$check['mysql'] ? 'Supported MySQL detected (8.4 LTS preferred).' : 'This database version is unsupported.'?></p>
<p>Migration history: <?=$schema['applied']?> of <?=$schema['expected']?> files matched.
<?php if ($schema['state']==='verified'): ?>Recorded checksums match this checkout.
<?php elseif ($schema['state']==='pending'): ?>Migrations pending. Check before applying on the demo database.
<?php elseif ($schema['state']==='mismatch'): ?>Mismatch found. Inspect history before retrying.
<?php else: ?>Could not check migration files.<?php endif; ?></p>
</section>
<section><h2>Paper trading</h2>
<p><?=htmlspecialchars($paper[$check['paper']]??'Unknown.',ENT_QUOTES,'UTF-8')?></p>
<p>Live trading: disabled.</p>
<p>Automatic demo flag in this PHP process: <?=$check['auto_flag']?'On':'Off'?>. This does not check the scheduler's environment.</p>
<?php if ($check['paused_pairs']!==null): ?><p>Automatic feed pauses awaiting admin review: <?=$check['paused_pairs']?>.</p><?php endif; ?>
<p><a href="risk.php">Paper entry controls</a></p>
</section>
<section><h2>Market worker</h2>
<p><?=htmlspecialchars($worker[$check['worker']]??'Worker status unknown.',ENT_QUOTES,'UTF-8')?></p>
</section>
<section><h2>OpenRouter Free</h2>
<p><?=htmlspecialchars($router[$check['openrouter']],ENT_QUOTES,'UTF-8')?></p>
<p><a href="api-settings.php">API settings</a> · <a href="openrouter-check.php">Test the OpenRouter Free connection</a></p>
</section>
<p><a href="admin.php">Admin status</a> · <a href="account.php">My account</a></p>
</main></body></html>
