<?php
declare(strict_types=1);
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/local_session.php';
require __DIR__ . '/../private/services/strategy.php';

acts_local_session();
if (!isset($_SESSION['acts_user_id'])) {
    http_response_code(401);
    exit('Sign in first.');
}
$_SESSION['acts_csrf'] ??= bin2hex(random_bytes(32));
try {
    $db = acts_app_db();
    $review = acts_can($db,$_SESSION,'strategy.review');
    $enable = acts_can($db,$_SESSION,'strategy.enable');
    if (!$review && !$enable) {
        http_response_code(403);
        exit('Access denied.');
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method === 'POST') {
        $token = $_POST['csrf'] ?? null;
        if (!is_string($token) || !hash_equals($_SESSION['acts_csrf'], $token)) {
            http_response_code(403);
            exit('Request rejected.');
        }
        $action = $_POST['action'] ?? null;
        $id = filter_var($_POST['strategy_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        $changed=$action==='create'
            ? acts_strategy_create_version($db,$_SESSION,$_POST['quote'] ?? null,$_POST['title'] ?? null,$_POST['amount'] ?? null,($_POST['auto_paper']??null)==='1',$_POST['signal_rule']??'reversal',$_POST['signal_percent']??'0.00')>0
            : is_string($action) && $id!==false && acts_strategy_action($db,$_SESSION,$action,(int)$id,$_POST['amount'] ?? null);
        if (!$changed) {
            http_response_code(409);
            exit('No change made. Check the approved status, permissions and paper limit.');
        }
        mysqli_close($db);
        header('Location: strategies.php', true, 303);
        exit;
    }
    if ($method !== 'GET') {
        header('Allow: GET, POST');
        http_response_code(405);
        exit;
    }
    $history=acts_strategy_review_history($db,$_SESSION);
    $strategies = Strategies($db,['reviewer'=>$review,'recent'=>true]);
    $settings = $enable ? array_column(UserStrategies($db,['user'=>$_SESSION['acts_user_id']]),null,'strategy_id') : [];
    mysqli_close($db);
} catch (Throwable $e) {
    http_response_code(503);
    exit('The local strategy service is unavailable.');
}
function acts_strategy_html(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>ACTS Paper Strategies</title><link rel="stylesheet" href="status.css"></head>
<body><main><p class="badge">LOCAL DEMO · PAPER ONLY</p><h1>Strategies</h1><p>Approval and opt-in do not place any order.</p>
<?php if ($review): ?>
<section><h2>Strategy Builder</h2>
<p>Create a pending version of a paper policy. Review and user opt-in are required before use. Choose a bounded, database-stored rule and minimum movement. To change it, create a new pending version.</p>
<form method="post">
<input type="hidden" name="csrf" value="<?=acts_strategy_html($_SESSION['acts_csrf'])?>">
<label>Quote currency <select name="quote"><option>INR</option><option>USDT</option></select></label>
<label>Version name <input name="title" maxlength="80" required></label>
<label>Maximum demo order amount <input name="amount" type="number" min="0.01" max="10000" step="0.01" required></label>
<label><input type="checkbox" name="auto_paper" value="1"> Permit the one-lot automatic paper rule after review and separate user opt-in</label>
<label>Signal rule <select name="signal_rule"><option value="reversal">Three-candle reversal</option><option value="momentum">Three-candle momentum</option></select></label>
<label>Minimum move per candle (%) <input name="signal_percent" type="number" min="0" max="100" step="0.01" value="0.00" required></label>
<button name="action" value="create">Create pending version</button>
</form></section>
<?php endif; ?>
<?php foreach ($strategies as $strategy): $id=(int)$strategy['id']; $status=(int)$strategy['status']; ?>
<section>
<h2><?=acts_strategy_html($strategy['title'])?> v<?=acts_strategy_html($strategy['version'])?></h2>
<p><?=acts_strategy_html([0=>'Disabled globally',2=>'Pending review',6=>'Rejected',11=>'Approved'][$status] ?? 'Unavailable')?></p>
<?php if ($strategy['version_max_notional']!==null): ?><p>Version order cap: <?=acts_strategy_html($strategy['version_max_notional'])?> <?=acts_strategy_html($strategy['quote_currency'])?></p><?php endif; ?>
<?php if ((int)$strategy['auto_paper_allowed']===1): ?><p>Eligible for automatic paper orders only after approval and separate opt-in. Rule: <?=acts_strategy_html($strategy['signal_rule'])?>; minimum move <?=acts_strategy_html(number_format((int)$strategy['signal_min_move_bps']/100,2,'.',''))?>%.</p><?php endif; ?>
<?php if ($status===11 && $review): ?>
<form method="post"><input type="hidden" name="csrf" value="<?=acts_strategy_html($_SESSION['acts_csrf'])?>"><input type="hidden" name="strategy_id" value="<?=$id?>"><button name="action" value="retire">Disable this version for everyone</button></form>
<?php endif; ?>
<?php if ($status===2 && $review): ?>
<form method="post"><input type="hidden" name="csrf" value="<?=acts_strategy_html($_SESSION['acts_csrf'])?>"><input type="hidden" name="strategy_id" value="<?=$id?>"><button name="action" value="approve">Approve paper demo</button><button name="action" value="reject">Reject</button></form>
<?php elseif ($status===11 && $enable): ?>
<form method="post"><input type="hidden" name="csrf" value="<?=acts_strategy_html($_SESSION['acts_csrf'])?>"><input type="hidden" name="strategy_id" value="<?=$id?>">
<?php if ((int) ($settings[$id]['status'] ?? 0)===1): ?>
<p>Paper limit: <?=acts_strategy_html($settings[$id]['paper_max_notional'])?> <?=acts_strategy_html($strategy['quote_currency'])?></p><button name="action" value="disable">Disable</button>
<?php else: ?>
<label>Paper limit (<?=acts_strategy_html($strategy['quote_currency'])?>) <input name="amount" type="number" min="0.01" max="<?=acts_strategy_html($strategy['version_max_notional'] ?? '999999.99')?>" step="0.01" required></label><button name="action" value="enable">Enable paper demo</button>
<?php endif; ?>
</form>
<?php endif; ?>
</section>
<?php endforeach; ?>
<?php if ($review): ?>
<section><h2>Approval history</h2>
<?php if (!$history): ?><p>No recorded events yet.</p><?php endif; ?>
<ul><?php foreach ($history as $event): ?><li><?=acts_strategy_html($event['created'])?> UTC ·
<?=acts_strategy_html($event['title'])?> v<?=(int)$event['version']?> · <?=acts_strategy_html(ucfirst($event['action']))?>
· admin #<?=(int)$event['by']?></li><?php endforeach; ?></ul></section>
<?php endif; ?>
<?php if (!$strategies): ?><p>No approved strategies yet.</p><?php endif; ?>
<p><a href="free-advisor.php">Free paper advisor</a> · <a href="account.php">Back to account</a></p></main></body></html>
