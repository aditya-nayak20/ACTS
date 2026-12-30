<?php
declare(strict_types=1);
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/local_session.php';
require __DIR__ . '/../private/services/risk.php';
require __DIR__ . '/../private/services/system_audit.php';
require_once __DIR__ . '/../private/services/paper_drawdown_entry_gate.php';
acts_local_session();
if (!isset($_SESSION['acts_user_id'])) { http_response_code(401); exit('Sign in first.'); }
$_SESSION['acts_csrf'] ??= bin2hex(random_bytes(32));
try {
    $db = acts_app_db();
    if (!acts_can($db,$_SESSION,'risk.control')) { http_response_code(403); exit('Access denied.'); }
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method === 'POST') {
        $token = $_POST['csrf'] ?? null;
        if (!is_string($token) || !hash_equals($_SESSION['acts_csrf'],$token)) {
            http_response_code(403); exit('Request rejected.');
        }
        $action = $_POST['action'] ?? null;
        if ($action==='enable_drawdown_gate') {
            if (!is_string($_POST['confirmation']??null)||!acts_drawdown_entry_gate_enable($db,$_SESSION,$_POST['confirmation'])) { http_response_code(409);exit('No change made.'); }
            header('Location: risk.php',true,303);exit;
        }
        $confirmed = ($_POST['confirmation'] ?? null) === 'RESUME PAPER';
        $status = $action === 'pause' ? 0 : ($action === 'resume' && $confirmed ? 1 : null);
        $result=$status===null ? ['changed'=>false] : acts_audited_risk_change($db,$_SESSION,$status);
        if (!$result['changed']) {
            http_response_code(409); exit('No change made.');
        }
        if (!$result['audited']) { http_response_code(503); exit('Paper entries paused. Audit unavailable; review before resuming.'); }
        header('Location: risk.php',true,303); exit;
    }
    if ($method !== 'GET') { header('Allow: GET, POST'); http_response_code(405); exit; }
    $state = RiskControl($db,'paper_entries');
    $drawdownGate=acts_drawdown_entry_gate_state($db);
    mysqli_close($db);
    if ($state === null || !in_array((int)$state['status'],[0,1],true)) {
        http_response_code(503); exit('Controls unavailable. NO TRADE.');
    }
} catch (Throwable $e) {
    http_response_code(503); exit('Controls unavailable. NO TRADE.');
}
$open = (int)$state['status'] === 1;
?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>ACTS Paper Risk Controls</title><link rel="stylesheet" href="status.css"></head>
<body><main><p class="badge">LOCAL DEMO · PAPER ONLY</p><h1>Paper entry controls</h1>
<p><?=$open ? 'Paper checks can run' : 'Paper entries paused'?>. No real-money orders can be placed in this build.</p>
<form method="post"><input type="hidden" name="csrf" value="<?=htmlspecialchars($_SESSION['acts_csrf'],ENT_QUOTES,'UTF-8')?>">
<?php if ($open): ?><button name="action" value="pause">Emergency stop</button>
<?php else: ?><label>Type RESUME PAPER <input name="confirmation" required autocomplete="off"></label><button name="action" value="resume">Resume paper checks</button><?php endif; ?>
</form><h2>Paper BUY drawdown safety gate</h2>
<p><?=$drawdownGate===1?'ON (BUY-only)':($drawdownGate===0?'OFF (monitoring only)':'REVIEW REQUIRED (BUY blocked)')?>. Live OFF.</p>
<?php if (!$open&&$drawdownGate===0): ?><p>One-way paper-only safety enable. Sabhi market-priced paper BUY entries ke liye verified owner consent, current equity sample aur drawdown cap mandatory honge. Unverified legacy accounts ke BUY block honge. Existing SELL aur cancel par naya gate nahi lagega. Isse paper entries resume nahi hongi.</p>
<form method="post"><input type="hidden" name="csrf" value="<?=htmlspecialchars($_SESSION['acts_csrf'],ENT_QUOTES,'UTF-8')?>"><label>Type ENABLE PAPER DRAWDOWN GATE <input name="confirmation" required autocomplete="off"></label><button name="action" value="enable_drawdown_gate">Enable BUY drawdown safety checks</button></form><?php endif; ?>
<p><a href="admin.php">Back to admin status</a></p><p><a href="system-audit.php">Paper control audit history</a></p></main></body></html>
