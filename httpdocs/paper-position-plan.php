<?php
declare(strict_types=1);
require __DIR__.'/../private/config/db.php';
require __DIR__.'/../private/services/local_session.php';
require __DIR__.'/../private/services/paper_position_plan.php';
acts_local_session();
header('Cache-Control: private, no-store');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
if (($_SERVER['REQUEST_METHOD']??'GET')!=='GET') { header('Allow: GET'); http_response_code(405); exit('Read only.'); }
if (!isset($_SESSION['acts_user_id'])) { http_response_code(401); exit('Sign in first.'); }
$quote=$_GET['quote']??'INR';$entry=$_GET['entry']??'';$funds=$_GET['funds']??'';
if (!is_string($quote)||!in_array($quote,['INR','USDT'],true)||!is_string($entry)||!is_string($funds)) { http_response_code(400); exit('Invalid input.'); }
$result=null;$rule=null;
try {
    $db=acts_app_db();
    try {
        mysqli_begin_transaction($db,MYSQLI_TRANS_START_READ_ONLY|MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
        if (!acts_can($db,$_SESSION,'strategy.enable')) { mysqli_rollback($db); http_response_code(403); exit('Access denied.'); }
        $owner=$_SESSION['acts_user_id'];
        $rule=acts_paper_rule_current($db,$owner,$quote);
        if (isset($_GET['calculate'])) {
            $p=acts_priced_micros($entry); $cash=acts_risk_minor($funds);
            if ($p===null||$cash===null||$cash<1) { mysqli_rollback($db); http_response_code(400); exit('Invalid scenario.'); }
            $result=acts_paper_position_plan($quote,$rule??[],acts_account_paper_risk($db,$owner,$quote),$p,$cash);
        }
        mysqli_commit($db);
    } finally { mysqli_close($db); }
} catch (Throwable $e) { http_response_code(503); exit('Planning unavailable. No order allowed by this page.'); }
$esc=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$money=static fn(int $v):string=>intdiv($v,100).'.'.str_pad((string)($v%100),2,'0',STR_PAD_LEFT);
$price=static fn(int $v):string=>intdiv($v,1000000).'.'.str_pad((string)($v%1000000),6,'0',STR_PAD_LEFT);
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Paper Position Plan · ACTS</title><link rel="stylesheet" href="status.css"></head>
<body><main><p class="badge">PAPER ONLY · READ ONLY · LIVE OFF</p><h1>Risk-to-Reward and Position Size Preview</h1>
<p>Hypothetical new spot long. Uses your saved stop/target percentages, planning risk budget and minimum reward-to-risk ratio. Includes fictional rounded fees and available account risk headroom. The funds and entry are scenario inputs; this does not verify a particular wallet, position, market quote or approved strategy.</p>
<p>Not a Buy/Sell recommendation. No trade execution, spread, slippage, price gap or stop-fill guarantee.</p>
<nav><a href="paper-risk-settings.php">Change planning settings while paused</a> · <a href="paper-dashboard.php">Paper dashboard</a></nav>
<form method="get"><label>Quote <select name="quote"><option value="INR"<?=$quote==='INR'?' selected':''?>>INR</option><option value="USDT"<?=$quote==='USDT'?' selected':''?>>USDT</option></select></label>
<label>Scenario entry price <input name="entry" value="<?=$esc($entry)?>" maxlength="22" required></label>
<label>Hypothetical available funds <input name="funds" value="<?=$esc($funds)?>" maxlength="12" required></label>
<button type="submit" name="calculate" value="1">Calculate scenario</button></form>
<?php if ($rule===null): ?><p role="alert">Saved planning settings unavailable.</p><?php endif; ?>
<?php if ($result!==null): ?><p role="status"><?=$esc($result['state'])?> · <?=$esc($result['reason'])?></p>
<?php if ($result['plan']!==null): $p=$result['plan']; ?>
<dl><dt>Maximum calculated lots (0.0001 asset each)</dt><dd><?=$p['lots']?></dd>
<dt>Scenario entry / stop / target</dt><dd><?=$price($p['entry_micros'])?> / <?=$price($p['stop_micros'])?> / <?=$price($p['target_micros'])?></dd>
<dt>Estimated cash including simulated fee</dt><dd><?=$money($p['cash_minor'])?> <?=$esc($quote)?></dd>
<dt>Estimated stop loss / target reward after fees</dt><dd><?=$money($p['loss_minor'])?> / <?=$money($p['reward_minor'])?> <?=$esc($quote)?></dd>
<dt>Estimated reward-to-risk / required minimum</dt><dd><?=$money($p['ratio_hundredths'])?> / <?=$money($p['minimum_ratio_hundredths'])?></dd>
<dt>Effective risk budget</dt><dd><?=$money($p['risk_budget_minor'])?> <?=$esc($quote)?></dd></dl>
<?php endif; ?><p>No execution is allowed by this preview.</p><?php endif; ?></main></body></html>
