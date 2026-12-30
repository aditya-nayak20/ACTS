<?php
declare(strict_types=1);
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/local_session.php';
require __DIR__ . '/../private/services/paper_wallet_health.php';

acts_local_session();
header('Cache-Control: private, no-store');
if (($_SERVER['REQUEST_METHOD']??'GET')!=='GET') {
    header('Allow: GET'); http_response_code(405); exit('Read only.');
}
$owner=$_SESSION['acts_user_id']??null;
if (!is_int($owner) || $owner<1) { http_response_code(401); exit('Sign in first.'); }
try {
    $db=acts_app_db();
    try { $report=acts_paper_wallet_health($db,$owner,$_SESSION); }
    finally { mysqli_close($db); }
} catch (InvalidArgumentException $e) { http_response_code(403); exit('Access denied.'); }
catch (Throwable $e) { http_response_code(503); exit('Wallet health check unavailable.'); }

$states=['MATCHED'=>'Wallet records match','REVIEW_REQUIRED'=>'Review required','NO_WALLETS'=>'No demo wallets yet'];
$messages=[
    'MISSING_WALLET'=>'Fixed-price history exists without an active wallet.',
    'FUNDING_MISMATCH'=>'The opening demo funding record does not match.',
    'ORDER_LEDGER_MISMATCH'=>'Demo orders do not match the ledger.',
    'CASH_MISMATCH'=>'Cash balance does not match recorded fills or ledger entries.',
    'HOLDINGS_MISMATCH'=>'Holdings do not match recorded fills or ledger entries.',
    'FEE_MISMATCH'=>'The day’s fees do not match the demo orders.',
    'RESERVATION_MISMATCH'=>'Pending orders reserve more cash or units than available.',
    'CHECK_LIMIT_EXCEEDED'=>'More than 50 priced wallets exist; this check is incomplete.',
    'PRICED_HISTORY_WITHOUT_WALLET'=>'Priced paper history exists without an active wallet.',
    'UNSUPPORTED_PAIR'=>'The wallet market could not be verified.',
];
function acts_wallet_health_html(string $text): string
{
    return htmlspecialchars($text,ENT_QUOTES | ENT_SUBSTITUTE,'UTF-8');
}
?>
<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Wallet Health · ACTS</title>
<link rel="stylesheet" href="status.css"><link rel="stylesheet" href="paper-dashboard.css"></head>
<body><main class="paper-dashboard">
<header>
<p class="badge">DEMO WALLETS · READ ONLY</p>
<h1>Wallet Health</h1>
<nav><a href="paper-dashboard.php">Back to Paper dashboard</a></nav>
<p>Only your own demo wallets are checked. No balances or trading settings are changed.</p>
</header>
<section aria-labelledby="wallet-health-status">
<h2 id="wallet-health-status"><?=acts_wallet_health_html($states[$report['state']])?></h2>
<p>Wallets checked: <?=$report['wallets_checked']?>.</p>
<?php if ($report['state']==='REVIEW_REQUIRED'): ?>
<p class="review" role="alert">Review the issues below before relying on these demo balances. This page does not repair them.</p>
<?php elseif ($report['state']==='MATCHED'): ?>
<p>The checked records agree. This is a consistency check, not a full audit.</p>
<?php endif; ?>
<?php if ($report['issues']): ?><ul><?php foreach ($report['issues'] as $issue): ?>
<li><?=acts_wallet_health_html($messages[$issue]??'This check could not be completed.')?></li>
<?php endforeach; ?></ul><?php endif; ?>
<div class="wallet-grid">
<article class="wallet">
<h3>Legacy fixed-price fixture (read-only in local mode)</h3>
<?php if ($report['fixed']['issues']): ?><ul><?php foreach ($report['fixed']['issues'] as $issue): ?>
<li><?=acts_wallet_health_html($messages[$issue]??'The wallet could not be verified.')?></li>
<?php endforeach; ?></ul>
<?php elseif ($report['fixed']['matched']===true): ?><p>Matched · orders checked: <?=$report['fixed']['orders_checked']?></p>
<?php else: ?><p>No fixed-price wallet yet.</p><?php endif; ?>
</article>
<?php foreach ($report['priced'] as $wallet): ?>
<article class="wallet">
<h3><?=acts_wallet_health_html($wallet['pair']??'Unknown market')?></h3>
<?php if ($wallet['issues']): ?><ul><?php foreach ($wallet['issues'] as $issue): ?>
<li><?=acts_wallet_health_html($messages[$issue]??'The wallet could not be verified.')?></li>
<?php endforeach; ?></ul><?php else: ?><p>Matched</p><?php endif; ?>
</article>
<?php endforeach; ?>
</div>
</section>
</main></body></html>
