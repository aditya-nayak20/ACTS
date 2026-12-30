<?php
declare(strict_types=1);
require __DIR__.'/../private/config/db.php';
require __DIR__.'/../private/services/local_session.php';
require __DIR__.'/../private/services/paper_wallet.php';
require __DIR__.'/../private/services/priced_funding_setting.php';
acts_local_session();
header('Cache-Control: private, no-store');
if (!isset($_SESSION['acts_user_id'])) { http_response_code(401); exit('Sign in first.'); }
$_SESSION['acts_csrf']??=bin2hex(random_bytes(32));
$method=$_SERVER['REQUEST_METHOD']??'GET';
try {
    $db=acts_app_db();
    if (!acts_can($db,$_SESSION,'strategy.enable')) { http_response_code(403); exit('Access denied.'); }
    if ($method==='POST') {
        $csrf=$_POST['csrf']??null;
        $quote=$_POST['quote']??null;
        if (!is_string($csrf) || !hash_equals($_SESSION['acts_csrf'],$csrf) || !is_string($quote)) {
            http_response_code(403); exit('Request rejected.');
        }
        $action=$_POST['action']??'risk';
        if ($action==='funding') {
            if (!acts_priced_funding_save($db,$_SESSION,$quote,acts_risk_minor($_POST['opening_amount']??null))) {
                http_response_code(409);exit('Funding not saved. Pause paper entries and enter a valid virtual opening amount.');
            }
            header('Location: paper-risk-settings.php',true,303);exit;
        }
        if ($action!=='risk'||!acts_paper_rule_save($db,$_SESSION,$quote,$_POST)) {
            http_response_code(409); exit('Rule not saved. Pause paper entries and enter valid limits within the demo ceilings.');
        }
        header('Location: paper-risk-settings.php',true,303); exit;
    }
    if ($method!=='GET') { header('Allow: GET, POST'); http_response_code(405); exit; }
    $owner=(int)$_SESSION['acts_user_id'];
    $rules=[];$funding=[];
    foreach (['INR','USDT'] as $quote) { $rules[$quote]=acts_paper_rule_current($db,$owner,$quote);$funding[$quote]=acts_priced_funding_current($db,$owner,$quote); }
    mysqli_close($db);
} catch (Throwable $e) { http_response_code(503); exit('Risk rules unavailable. New paper trades are blocked if rules cannot be verified.'); }
function acts_rule_html(string $v): string { return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
$labels=['pair_exposure_minor'=>'Per-pair exposure cap','pair_daily_loss_minor'=>'Per-pair daily loss cap',
    'account_exposure_minor'=>'Total currency exposure cap','account_daily_loss_minor'=>'Total currency daily loss cap',
    'account_weekly_loss_minor'=>'Total currency UTC weekly loss cap','account_monthly_loss_minor'=>'Total currency UTC monthly loss cap',
    'trade_risk_budget_minor'=>'Position planning maximum loss budget','min_reward_risk_hundredths'=>'Position planning minimum reward/risk ratio',
    'max_drawdown_bps'=>'Drawdown preview cap (%)',
    'stop_loss_bps'=>'Stop Loss (%)','take_profit_bps'=>'Take Profit (%)'];
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>ACTS Paper Risk Settings</title><link rel="stylesheet" href="status.css"></head>
<body><main><p class="badge">PAPER ONLY · LIVE OFF</p><h1>My paper risk settings</h1>
<p>Save your own caps while Paper Emergency Stop is paused. They take effect for the next new simulated order or fill. Weekly cap must be at least daily; monthly cap at least weekly. Week starts Monday UTC and month starts on the first UTC date. These new guards block buy requests, including reserved buys before settlement. Existing sell and other risk checks are unchanged. The trade risk budget and reward/risk ratio are for the planning preview only, not automatic execution. Maximum drawdown cap is also a monitoring preview, not an entry gate. Existing holdings are not automatically sold. Percent-based exit thresholds apply to automatic paper exits only after you opt in for that pair under Automatic paper settings. All existing risk gates still apply; a threshold does not guarantee a fill.</p>
<?php foreach ($rules as $quote=>$rule): ?>
<h2><?=acts_rule_html($quote)?></h2>
<?php if ($funding[$quote]!==null): ?>
<form method="post"><input type="hidden" name="csrf" value="<?=acts_rule_html($_SESSION['acts_csrf'])?>">
<input type="hidden" name="quote" value="<?=acts_rule_html($quote)?>"><input type="hidden" name="action" value="funding">
<p><label>Future wallet virtual opening amount (sirf naye paper wallet ke liye)
<input type="number" name="opening_amount" step="0.01" min="0.01" max="<?=acts_rule_html(acts_demo_amount(acts_priced_funding_ceiling($quote)))?>" required value="<?=acts_rule_html(acts_demo_amount($funding[$quote]))?>"></label></p>
<p>Paper entries pause karke save karein. Existing wallet, balance, receipt aur risk limits change nahi honge. Real money nahi hai.</p>
<button type="submit">Save future paper funding</button></form>
<?php else: ?><p>Opening funding unavailable. Review settings before creating a new wallet.</p><?php endif; ?>
<?php if ($rule===null): ?><p>Risk rule unavailable. Review database configuration.</p>
<?php else: ?><form method="post"><input type="hidden" name="csrf" value="<?=acts_rule_html($_SESSION['acts_csrf'])?>">
<input type="hidden" name="quote" value="<?=acts_rule_html($quote)?>">
<?php foreach ($labels as $key=>$label): ?><p><label><?=acts_rule_html($label)?>
<input type="number" step="0.01" min="0.01" required name="<?=acts_rule_html($key)?>" value="<?=acts_rule_html(acts_demo_amount($rule[$key]))?>"></label></p><?php endforeach; ?>
<button type="submit">Save paper risk rules</button></form>
<?php endif; endforeach; ?>
<p><a href="paper-position-plan.php">Position size and reward/risk preview</a> · <a href="paper-dashboard.php">Paper dashboard</a> · <a href="risk.php">Admin paper controls</a></p>
</main></body></html>
