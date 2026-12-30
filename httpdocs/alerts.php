<?php
declare(strict_types=1);
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/local_session.php';
require __DIR__ . '/../private/services/alerts.php';
acts_local_session();
if (!isset($_SESSION['acts_user_id'])) { http_response_code(401); exit('Sign in first.'); }
$_SESSION['acts_csrf'] ??= bin2hex(random_bytes(32));
try {
    $db=acts_app_db();
    $inbox=acts_alerts_inbox($db,$_SESSION);
    if ($inbox===null) { http_response_code(403); exit('Access denied.'); }
    $method=$_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method==='POST') {
        $token=$_POST['csrf'] ?? null;
        if (!is_string($token) || !hash_equals($_SESSION['acts_csrf'],$token)) {
            http_response_code(403); exit('Request rejected.');
        }
        $id=filter_var($_POST['alert_id'] ?? '',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if (($_POST['action'] ?? '')!=='read' || !$id || !acts_alert_read($db,$_SESSION,(int)$id)) {
            http_response_code(409); exit('No alert changed.');
        }
        header('Location: alerts.php',true,303); exit;
    }
    if ($method!=='GET') { header('Allow: GET, POST'); http_response_code(405); exit; }
    mysqli_close($db);
} catch (Throwable $e) {
    http_response_code(503); exit('Inbox unavailable.');
}
function acts_alert_html(string $v): string { return htmlspecialchars($v,ENT_QUOTES,'UTF-8'); }
?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>ACTS Alerts</title><link rel="stylesheet" href="status.css"></head>
<body><main><p class="badge">LOCAL DEMO · PAPER ONLY</p><h1>Alerts</h1>
<p role="status"><?=$inbox['paper_entries_paused'] ? 'Paper entries paused. No new simulated fills.' : 'Paper checks are open. Live trading remains disabled.'?></p>
<?php if (!$inbox['alerts']): ?><p>No alerts yet.</p><?php endif; ?>
<?php foreach ($inbox['alerts'] as $alert): ?>
<section><p><?=$alert['event_type']==='paper_fill' ? 'Simulated fill' : 'Paper activity'?> #<?=(int)$alert['reference_id']?> · <?=acts_alert_html((string)$alert['created'])?> UTC</p>
<?php if ((int)$alert['status']===2): ?>
<form method="post"><input type="hidden" name="csrf" value="<?=acts_alert_html($_SESSION['acts_csrf'])?>"><input type="hidden" name="alert_id" value="<?=(int)$alert['id']?>"><button name="action" value="read">Mark as read</button></form>
<?php else: ?><p>Read</p><?php endif; ?></section>
<?php endforeach; ?>
<p><a href="priced-paper.php">Market-priced paper wallet</a> · <a href="account.php">Back to account</a></p></main></body></html>
