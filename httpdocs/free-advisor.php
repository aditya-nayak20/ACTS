<?php
declare(strict_types=1);
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/local_session.php';
require __DIR__ . '/../private/services/openrouter_review.php';

acts_local_session();
header('Cache-Control: private, no-store');
if (!isset($_SESSION['acts_user_id'])) { http_response_code(401); exit('Sign in first.'); }
$_SESSION['acts_csrf']??=bin2hex(random_bytes(32));
$enabled=acts_openrouter_key()!==null;
$result=null;
try {
    $db=acts_app_db();
    if (!acts_can($db,$_SESSION,'strategy.enable')) { http_response_code(403); exit('Access denied.'); }
    $method=$_SERVER['REQUEST_METHOD']??'GET';
    if ($method==='POST') {
        $token=$_POST['csrf']??null;
        if (!is_string($token) || !hash_equals($_SESSION['acts_csrf'],$token)) {
            http_response_code(403); exit('Request rejected.');
        }
        $pair=$_POST['pair']??null;
        if (!$enabled) { $result=acts_free_review_result('FREE_ADVISOR_OFF'); }
        elseif (!is_string($pair) || strlen($pair)>48 || !acts_market_pair_valid($pair)) {
            $result=acts_free_review_result('MARKET_UNVERIFIED');
        } elseif (time()-(int)($_SESSION['acts_free_review_at']??0)<20) {
            $result=acts_free_review_result('WAIT_BEFORE_RETRY');
        } else {
            $_SESSION['acts_free_review_at']=time();
            $result=acts_free_review($db,$_SESSION,$pair);
        }
    } elseif ($method!=='GET') { header('Allow: GET, POST'); http_response_code(405); exit; }
    mysqli_close($db);
} catch (Throwable $e) { http_response_code(503); exit('Paper review unavailable.'); }
function acts_free_html(mixed $v): string { return htmlspecialchars((string)$v,ENT_QUOTES | ENT_SUBSTITUTE,'UTF-8'); }
$messages=[
    'APPROVED_CANDIDATE'=>'Candidate for review, not a recommendation to trade.',
    'MODEL_ABSTAINED'=>'The model did not pick a candidate.',
    'FREE_ADVISOR_OFF'=>'Free advisor is disabled.',
    'FREE_MODEL_UNAVAILABLE'=>'No free response was verified. No paid model was tried.',
    'MARKET_UNVERIFIED'=>'Fresh market data could not be verified.',
    'PAPER_PAUSED'=>'Paper entries are paused.',
    'NO_ELIGIBLE_STRATEGIES'=>'No eligible paper strategies for this currency.',
    'WAIT_BEFORE_RETRY'=>'Wait 20 seconds between requests.',
];
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>ACTS Free Paper Advisor</title><link rel="stylesheet" href="status.css"></head>
<body><main><p class="badge">FREE OPENROUTER · REVIEW ONLY</p><h1>Free paper advisor</h1>
<p>This sends the quote currency and the number of anonymous options to OpenRouter, not strategy IDs, wallet balances or trade history. It cannot place an order or change a strategy.</p>
<?php if (!$enabled): ?><p>Free advisor is disabled. The local administrator can configure it without changing the fixed-rule demo.</p>
<?php else: ?>
<form method="post"><input type="hidden" name="csrf" value="<?=acts_free_html($_SESSION['acts_csrf'])?>">
<label>Active CoinDCX INR or USDT pair <input name="pair" maxlength="48" required></label>
<button>Ask OpenRouter Free</button></form>
<?php endif; ?>
<?php if ($result!==null): ?>
<p role="status"><?=acts_free_html($messages[$result['reason']]??$result['reason'])?>
<?php if ($result['strategy_id']!==null): ?> Strategy ID: <?=(int)$result['strategy_id']?>.<?php endif; ?></p>
<?php endif; ?>
<p><a href="strategies.php">Paper strategies</a> · <a href="paper-dashboard.php">Paper dashboard</a></p></main></body></html>
