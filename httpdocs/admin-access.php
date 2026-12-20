<?php
declare(strict_types=1);
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/local_session.php';
require __DIR__ . '/../private/services/admin_access_overview.php';

acts_local_session();
header('Cache-Control: private, no-store');
if (($_SERVER['REQUEST_METHOD']??'GET')!=='GET') { header('Allow: GET'); http_response_code(405); exit('Read only.'); }
if (!isset($_SESSION['acts_user_id'])) { http_response_code(401); exit('Sign in first.'); }
try {
    $db=acts_app_db();
    try { $report=acts_admin_access_overview($db,$_SESSION); }
    finally { mysqli_close($db); }
    if ($report===null) { http_response_code(403); exit('Access denied.'); }
} catch (Throwable $e) { http_response_code(503); exit('Access overview unavailable.'); }
$labels=['account.view.self'=>'View own account','admin.status.view'=>'Admin system status','strategy.review'=>'Review strategies',
    'strategy.enable'=>'Enable own strategies','risk.control'=>'Paper risk controls','alert.inbox'=>'Own alerts inbox'];
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Admin Access Overview · ACTS</title><link rel="stylesheet" href="status.css"><link rel="stylesheet" href="paper-dashboard.css"></head>
<body><main class="paper-dashboard"><header><p class="badge">LOCAL DEMO · ADMIN · READ ONLY</p><h1>Admin Access Overview</h1>
<nav><a href="admin.php">Back to Admin Status</a></nav></header>
<p>Shows account counts and role permission mappings only. No individual account details, password hashes, balances, orders or trading records are exposed. Permissions cannot be edited here.</p>
<div class="wallet-grid"><?php foreach ($report['counts'] as $role=>$counts): ?>
<article class="wallet"><h2><?=$role==='admin'?'Admin':'User'?></h2>
<dl><dt>Active accounts</dt><dd><?=$counts['active']?></dd><dt>Inactive accounts</dt><dd><?=$counts['inactive']?></dd></dl>
<h3>Role permissions</h3><dl>
<?php foreach ($report['matrix'][$role] as $permission=>$granted): ?>
<dt><?=htmlspecialchars($labels[$permission],ENT_QUOTES,'UTF-8')?></dt><dd><?=$granted?'Granted':'Not granted'?></dd>
<?php endforeach; ?>
</dl></article><?php endforeach; ?></div>
<p>Granted role permissions do not override individual ownership, risk checks or Emergency Stop.</p></main></body></html>
