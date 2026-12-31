<?php
declare(strict_types=1);
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/local_session.php';
require __DIR__ . '/../private/services/strategy.php';
require __DIR__ . '/../private/services/auto_paper.php';

acts_local_session();
header('Cache-Control: private, no-store');
if (!isset($_SESSION['acts_user_id'])) { http_response_code(401); exit('Sign in first.'); }
$_SESSION['acts_csrf']??=bin2hex(random_bytes(32));
$error='';
try {
    $db=acts_app_db();
    if (!acts_can($db,$_SESSION,'strategy.enable')) { http_response_code(403); exit('Access denied.'); }
    $method=$_SERVER['REQUEST_METHOD']??'GET';
    if ($method==='POST') {
        $token=$_POST['csrf']??null;
        if (!is_string($token) || !hash_equals($_SESSION['acts_csrf'],$token)) {
            http_response_code(403); exit('Request rejected.');
        }
        $action=$_POST['action']??null;
        $pair=$_POST['pair']??null;
        $confirm=$_POST['confirmation']??null;
        $strategy=filter_var($_POST['strategy_id']??null,FILTER_VALIDATE_INT);
        $plan=filter_var($_POST['plan_id']??null,FILTER_VALIDATE_INT);
        $ok=($action==='enable' && is_string($pair) && is_string($confirm) && is_int($strategy) &&
            acts_auto_paper_enable($db,$_SESSION,$strategy,$pair,$confirm,($_POST['exit_enabled']??null)==='1')) ||
            ($action==='disable' && is_int($plan) && acts_auto_paper_disable($db,$_SESSION,$plan));
        if ($ok) { header('Location: paper-auto.php',true,303); exit; }
        $error='No change made. Check permission, currency, strategy approval and the confirmation text.';
        http_response_code(409);
    } elseif ($method!=='GET') { header('Allow: GET, POST'); http_response_code(405); exit; }
    $owner=$_SESSION['acts_user_id'];
    $settings=array_column(UserStrategies($db,['user'=>$owner]),null,'strategy_id');
    $choices=array_filter(Strategies($db,['recent'=>true]),static fn(array $s):bool=>
        (int)$s['auto_paper_allowed']===1 && (int)($settings[(int)$s['id']]['status']??0)===1);
    $plans=AutoPaperPlans($db,['owner'=>$owner]);
    $events=AutoPaperEvents($db,['owner'=>$owner]);
    mysqli_close($db);
} catch (Throwable $e) { http_response_code(503); exit('Automatic paper settings unavailable.'); }
function acts_auto_html(mixed $v): string { return htmlspecialchars((string)$v,ENT_QUOTES | ENT_SUBSTITUTE,'UTF-8'); }
$reasonText=[
    'PRICED_PAPER_FILL'=>'One fictional lot settled.',
    'PAPER_STOP_LOSS_FILL'=>'Stop-loss: one fictional lot sold.',
    'PAPER_TAKE_PROFIT_FILL'=>'Take-profit: one fictional lot sold.',
    'AUTO_EXIT_CHANGED'=>'Exit threshold changed before settlement; no new fill.',
    'AUTO_EXIT_POSITION_UNVERIFIED'=>'Position or risk rule could not be verified.',
    'AUTO_FEED_PAUSED'=>'Automatic checks paused after feed failures. An admin must review and resume.',
    'AUTO_FEED_UNVERIFIED'=>'A fresh market-worker heartbeat and verified data for this pair are required.',
    'NO_DEMO_SIGNAL'=>'No approved rule signal.','AUTO_RULE_UNVERIFIED'=>'Strategy rule is unavailable.','AUTO_RULE_CHANGED'=>'Strategy rule changed before settlement.',
    'PAPER_PAUSED'=>'Paper entries paused.',
    'STOPPED_OR_UNAUTHORIZED'=>'Paper entries paused or access changed.',
    'MARKET_UNAVAILABLE'=>'Market feed unavailable.',
    'MARKET_UNVERIFIED'=>'Candles were stale, incomplete or unusable.',
    'AUTO_SIGNAL_PRICE_CHANGED'=>'The signal candle changed before settlement.',
    'STRATEGY_UNAPPROVED_OR_DISABLED'=>'Strategy approval or user enablement missing.',
    'AUTO_NOT_APPROVED_OR_OPTED_IN'=>'Automatic permission or opt-in no longer active.',
    'ORDER_LIMIT'=>'Order limit reached.',
    'DAILY_LOSS_LIMIT'=>'Daily demo loss limit reached.',
    'EXPOSURE_LIMIT'=>'Demo exposure limit reached.',
    'INSUFFICIENT_PAPER_FUNDS'=>'Not enough available demo cash.',
    'INSUFFICIENT_PAPER_HOLDINGS'=>'Not enough available demo lots.',
    'PRICE_BOOK_MISMATCH'=>'Demo wallet and fill history did not match.',
    'SIMULATOR_UNAVAILABLE'=>'Simulator or audit storage unavailable.',
];
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>ACTS Automatic Paper Demo</title><link rel="stylesheet" href="status.css"></head>
<body><main><p class="badge">FICTIONAL FUNDS ONLY</p><h1>Automatic paper demo</h1>
<p>Opt-in allows one simulated lot per signal. A separate local scheduler must run the plan. This page does not start it, connect an exchange account or send a real order.</p>
<p>The approved version selects reversal or momentum across three closed 1-minute candles and stores a minimum movement percentage. It is an exercise, not a prediction.</p>
<?php if ($error!==''): ?><p role="alert"><?=acts_auto_html($error)?></p><?php endif; ?>
<?php if ($choices): ?>
<form method="post"><input type="hidden" name="csrf" value="<?=acts_auto_html($_SESSION['acts_csrf'])?>">
<label>Active market pair <input name="pair" maxlength="48" placeholder="I-BTC_INR" required></label>
<label>Approved and enabled strategy <select name="strategy_id">
<?php foreach($choices as $s): ?><option value="<?=(int)$s['id']?>"><?=acts_auto_html($s['title'])?> v<?=(int)$s['version']?> · <?=acts_auto_html($s['quote_currency'])?></option><?php endforeach; ?>
</select></label>
<label>Type ENABLE PAPER AUTO <input name="confirmation" autocomplete="off" required></label>
<label><input type="checkbox" name="exit_enabled" value="1"> Also opt in to automatic paper Stop Loss / Take Profit for this pair's entire demo wallet (one unreserved lot per candle; other risk gates still apply)</label><button name="action" value="enable">Opt in for this paper pair</button></form>
<?php else: ?><p>No auto-eligible strategy enabled. An admin must approve a version that permits automatic paper orders and you must enable it under Strategies first.</p><?php endif; ?>
<h2>My demo plans</h2>
<?php if (!$plans): ?><p>No plans yet.</p><?php endif; ?>
<?php foreach($plans as $plan): ?><section>
<p>Plan #<?=(int)$plan['id']?> · <?=acts_auto_html($plan['pair'])?> · <?=((int)$plan['status']===1 ? 'Opted in' : 'Off')?> · exits <?=((int)$plan['exit_enabled']===1?'ON':'OFF')?> · <?=acts_auto_html($plan['last_reason'])?></p>
<?php if ((int)$plan['status']===1): ?><form method="post"><input type="hidden" name="csrf" value="<?=acts_auto_html($_SESSION['acts_csrf'])?>">
<input type="hidden" name="plan_id" value="<?=(int)$plan['id']?>">
<button name="action" value="disable">Opt out of this plan</button></form><?php endif; ?></section>
<?php endforeach; ?>
<section id="decision-history">
<h2>Decision history</h2>
<p><a href="paper-decision-evidence.php">Detailed saved trader decision evidence (read only)</a></p>
<p>Recent automatic checks for your plans. A repeated check does not duplicate the record.</p>
<?php if (!$events): ?><p>No decisions recorded yet.</p><?php endif; ?>
<?php foreach ($events as $e): ?>
<article>
<p><strong><?=acts_auto_html(['fill'=>'Demo fill','no_signal'=>'No signal','no_trade'=>'No trade'][$e['outcome']]??'Unknown')?></strong>
· Plan #<?=(int)$e['plan_id']?> · <?=acts_auto_html($e['pair'])?></p>
<p><a href="paper-decision-evidence.php?event=<?=(int)$e['id']?>">View evidence</a> · <?=acts_auto_html($reasonText[$e['reason']]??$e['reason'])?>
<?php if ($e['side']!==null): ?> · <?=acts_auto_html(strtoupper($e['side']))?><?php endif; ?>
<?php if ($e['fill_id']!==null): ?> · Fill #<?=(int)$e['fill_id']?><?php endif; ?>
· <?=acts_auto_html($e['created'])?> UTC</p>
</article>
<?php endforeach; ?>
</section>
<p><a href="paper-risk-settings.php">My Risk Settings</a> · <a href="paper-dashboard.php">Paper dashboard</a> · <a href="strategies.php">Strategies</a></p>
</main></body></html>
