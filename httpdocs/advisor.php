<?php
declare(strict_types=1);
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/local_session.php';
require __DIR__ . '/../private/services/advisor.php';
acts_local_session();
if (!isset($_SESSION['acts_user_id'])) { http_response_code(401); exit('Sign in first.'); }
$_SESSION['acts_csrf'] ??= bin2hex(random_bytes(32));
$csrf=$_SESSION['acts_csrf'];
$result=null;
try {
    $db=acts_app_db();
    if (!acts_can($db,$_SESSION,'strategy.enable')) { http_response_code(403); exit('Access denied.'); }
    $method=$_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method==='POST') {
        $token=$_POST['csrf'] ?? null;
        if (!is_string($token) || !hash_equals($csrf,$token)) { http_response_code(403); exit('Request rejected.'); }
        $pair=$_POST['pair'] ?? '';
        $result=is_string($pair) && strlen($pair)<=42
            ? acts_advisor_review($db,$_SESSION,$pair,'1m')
            : acts_advisor_result('MARKET_UNVERIFIED');
    } elseif ($method!=='GET') {
        header('Allow: GET, POST'); http_response_code(405); exit;
    }
    mysqli_close($db);
} catch (Throwable $e) {
    http_response_code(503); exit('Advisor unavailable. No recommendation.');
}
function acts_advisor_html(string $s): string { return htmlspecialchars($s,ENT_QUOTES,'UTF-8'); }
?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>ACTS AI Advisor</title><link rel="stylesheet" href="status.css"></head>
<body><main><p class="badge">OPTIONAL LOCAL AI · REVIEW ONLY</p><h1>Strategy advisor</h1>
<p>Suggests an approved paper candidate for review only. No instructions or order access. An active market identifier is required for the freshness check.</p>
<form method="post"><input type="hidden" name="csrf" value="<?=acts_advisor_html($csrf)?>"><label>CoinDCX market pair <input name="pair" placeholder="Exact catalog ID" maxlength="42" required></label><button>Review candidates</button></form>
<?php if ($result!==null): ?>
<p role="status"><?=acts_advisor_html($result['decision'] . ': ' . $result['reason'])?>
<?php if ($result['strategy_id']!==null): ?> · Strategy #<?=(int)$result['strategy_id']?><?php endif; ?></p>
<?php endif; ?>
<p><a href="strategies.php">Back to strategies</a></p></main></body></html>
