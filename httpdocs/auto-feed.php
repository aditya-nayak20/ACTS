<?php
declare(strict_types=1);
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/local_session.php';
require __DIR__ . '/../private/services/auto_feed_gate.php';

acts_local_session();
header('Cache-Control: private, no-store');
if (!isset($_SESSION['acts_user_id'])) { http_response_code(401); exit('Sign in first.'); }
$_SESSION['acts_csrf']??=bin2hex(random_bytes(32));
$notice='';
try {
    $db=acts_app_db();
    if (!acts_can($db,$_SESSION,'admin.status.view') || !acts_can($db,$_SESSION,'risk.control')) {
        http_response_code(403); exit('Administrator access required.');
    }
    $method=$_SERVER['REQUEST_METHOD']??'GET';
    if ($method==='POST') {
        $csrf=$_POST['csrf']??null;
        if (!is_string($csrf) || !hash_equals($_SESSION['acts_csrf'],$csrf)) {
            http_response_code(403); exit('Request rejected.');
        }
        $pair=$_POST['pair']??null; $confirm=$_POST['confirmation']??null;
        if (is_string($pair) && is_string($confirm) && acts_auto_feed_resume($db,$_SESSION,$pair,$confirm)) {
            header('Location: auto-feed.php',true,303); exit;
        }
        http_response_code(409);
        $notice='No change. Confirm that the pair is monitored, its data is fresh, and the confirmation text is correct.';
    } elseif ($method!=='GET') { header('Allow: GET, POST'); http_response_code(405); exit; }
    $rows=AutoFeedGates($db,[]);
    mysqli_close($db);
} catch (Throwable $e) { http_response_code(503); exit('Automatic feed controls unavailable.'); }

function acts_feed_html(mixed $v): string { return htmlspecialchars((string)$v,ENT_QUOTES | ENT_SUBSTITUTE,'UTF-8'); }
function acts_feed_time(mixed $ms): string { return gmdate('Y-m-d H:i:s',intdiv((int)$ms,1000)).' UTC'; }
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>ACTS Automatic Paper Feed Controls</title><link rel="stylesheet" href="status.css"></head>
<body><main><p class="badge">AUTOMATIC PAPER ONLY</p><h1>Feed safety controls</h1>
<p>Three consecutive sync failures pause automatic demo orders for that pair. Fresh data does not clear the pause by itself. This does not change the global Emergency Stop.</p>
<?php if ($notice!==''): ?><p role="alert"><?=acts_feed_html($notice)?></p><?php endif; ?>
<?php if (!$rows): ?><p>No feed pauses recorded.</p><?php endif; ?>
<?php foreach ($rows as $row): ?><section>
<h2><?=acts_feed_html($row['pair'])?></h2>
<p>Paused at <?=acts_feed_html(acts_feed_time($row['paused_ms']))?>.</p>
<?php if ((int)$row['status']===0): ?>
<form method="post">
<input type="hidden" name="csrf" value="<?=acts_feed_html($_SESSION['acts_csrf'])?>">
<input type="hidden" name="pair" value="<?=acts_feed_html($row['pair'])?>">
<label>Type RESUME AUTO PAPER <input name="confirmation" required autocomplete="off"></label>
<button>Resume automatic paper checks for this pair</button>
</form>
<?php else: ?><p>Reviewed by admin #<?=(int)$row['by']?> at <?=acts_feed_html(acts_feed_time($row['resumed_ms']))?>.</p><?php endif; ?>
</section><?php endforeach; ?>
<p><a href="admin.php">Admin status</a></p></main></body></html>
