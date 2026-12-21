<?php
declare(strict_types=1);
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/local_session.php';
require __DIR__ . '/../private/services/developer_dashboard.php';

acts_local_session();
header('Cache-Control: private, no-store');
if (($_SERVER['REQUEST_METHOD']??'GET')!=='GET') { header('Allow: GET'); http_response_code(405); exit('Read only.'); }
if (!isset($_SESSION['acts_user_id'])) { http_response_code(401); exit('Sign in first.'); }
try {
    $db=acts_app_db();
    try { $report=acts_developer_dashboard($db,$_SESSION); }
    finally { mysqli_close($db); }
    if ($report===null) { http_response_code(403); exit('Access denied.'); }
} catch (Throwable $e) { http_response_code(503); exit('Developer dashboard unavailable.'); }
$esc=static fn(string $text): string=>htmlspecialchars($text,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$states=['verified'=>'Recorded checksums match this checkout','pending'=>'Pending migration files','mismatch'=>'History mismatch; investigate before applying','unavailable'=>'Migration history unavailable'];
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Developer Dashboard · ACTS</title><link rel="stylesheet" href="status.css"><link rel="stylesheet" href="paper-dashboard.css"></head>
<body><main class="paper-dashboard"><header><p class="badge">LOCAL DEMO · ADMIN · READ ONLY</p><h1>Developer Dashboard</h1>
<nav><a href="admin.php">Back to Admin Status</a> · <a href="setup-check.php">Setup Check</a></nav></header>
<section><h2>Release readiness</h2><p>Paper-only development checkout. Live trading: disabled.</p>
<dl><dt>PHP baseline</dt><dd><?=$report['php_supported']?'Supported':'Needs review'?></dd><dt>Database baseline</dt><dd><?=$report['mysql_supported']?'Supported MySQL detected (8.4 LTS preferred)':'Needs review'?></dd>
<dt>Verified migrations</dt><dd><?=$report['history']['applied']?> / <?=$report['history']['expected']?></dd></dl>
<p><?=$esc($states[$report['history']['state']]??'Not verified')?></p>
<p>Migration set fingerprint: <code><?=$esc($report['migration_set'])?></code></p>
<p>The fingerprint identifies the SQL files in this checkout, not a Git commit or proof of a release. Actual deployment, CI tests and local paper operation require separate verification.</p></section>
<section><h2>Migration inventory</h2><p>No migrations are executed here. Verified applied means the recorded ordered history and file checksums match; it is not a full database schema audit. A mismatch stops the verified prefix and requires review.</p>
<ul><?php foreach ($report['rows'] as $row): ?><li><code><?=$esc($row['name'])?></code> — <?=$esc($row['state'])?></li><?php endforeach; ?></ul></section>
<section><h2>ACTS engineering rules</h2><ul><li>Core procedural PHP with MySQL; use the local paper-only environment.</li><li>Keep application table names singular with the app_ prefix; preserve standard ownership, status and audit columns.</li><li>Use reviewed append-only SQL migrations, explicit backup and verification; never silently alter historical migration files.</li><li>Enforce session ownership, admin permission and CSRF on applicable writes. Keep secrets and database access outside the web root.</li><li>Use separate INR and USDT balances, deterministic risk checks and Emergency Stop. No live trading.</li><li>Update tests and documentation; verify both fresh and upgraded database paths before local deployment.</li></ul>
<p>This is a public engineering-policy summary only, not the private source rulebook or its contents.</p></section>
</main></body></html>
