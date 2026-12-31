<?php
declare(strict_types=1);
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/local_session.php';
require __DIR__ . '/../private/services/live_readiness.php';

acts_local_session();
header('Cache-Control: private, no-store');
if (!isset($_SESSION['acts_user_id'])) { http_response_code(401); exit('Sign in first.'); }
$method=$_SERVER['REQUEST_METHOD']??'GET';
$_SESSION['acts_csrf']??=bin2hex(random_bytes(32));
if ($method!=='GET'&&($method!=='POST'||($_POST['action']??null)!=='pause_paper')) {
    header('Allow: GET, POST'); http_response_code(405); exit('Live execution is unavailable. No action was taken.');
}
if ($method==='POST') {
    $csrf=$_POST['csrf']??null;
    if (!is_string($csrf)||!hash_equals($_SESSION['acts_csrf'],$csrf)) { http_response_code(403); exit('Request rejected.'); }
}
try {
    $db=acts_app_db();
    try {
        if ($method==='POST') {
            $result=acts_live_dashboard_stop_paper($db,$_SESSION);
            if ($result['state']==='denied') { http_response_code(403); exit('Access denied.'); }
            if ($result['state']==='unverified') { http_response_code(503); exit('Paper stop not confirmed. Live trading remains OFF.'); }
            if ($result['state']==='paused_audit_unavailable') { http_response_code(503); exit('Paper entries paused. Audit unavailable; review before resuming.'); }
            $_SESSION['acts_live_stop_notice']=$result['state'];
            header('Location: live-trading.php',true,303); exit;
        }
        $status=acts_live_readiness($db,$_SESSION);
    }
    finally { mysqli_close($db); }
    if ($status===null) { http_response_code(403); exit('Administrator access required.'); }
} catch (Throwable $e) { http_response_code(503); exit('Readiness unavailable. Live trading remains OFF.'); }
$labels=[
 'php_database'=>'PHP and MySQL','migrations'=>'Migration history','market_worker'=>'Saved market data',
 'cycle_recovery'=>'Paper cycle recovery','paper_pilot'=>'10–15 day actual paper pilot',
 'paper_emergency_stop'=>'Paper emergency stop','automatic_feed_pauses'=>'Automatic feed pauses','real_order_transport'=>'Real order transport',
 'exchange_credentials_and_ip'=>'CoinDCX connection and IP binding','live_order_safety'=>'Live execution safety','live_risk_drafts'=>'Separate live risk drafts',
 'live_release_review'=>'Separate release review','demo_pilot_and_reconciliation'=>'Demo pilot aur reconciliation evidence','live_journal_integrity'=>'Offline order journal integrity',
];
$notice=$_SESSION['acts_live_stop_notice']??null; unset($_SESSION['acts_live_stop_notice']);
function acts_live_html(string $s): string { return htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Live Trading · ACTS</title><link rel="stylesheet" href="status.css"></head>
<body><main><p class="badge">PAPER MODE ONLY</p><h1>Live Trading</h1>
<p role="status"><strong>Live Trading OFF</strong></p>
<button type="button" disabled aria-describedby="live-lock">Live Trading ON</button>
<p id="live-lock">Locked: this build cannot place real-money orders. There is no live order connection. No setting or URL can enable it.</p>
<?php if ($notice==='paused'||$notice==='already_paused'): ?><p role="status">Paper entries paused. Live Trading OFF.</p><?php endif; ?>
<h2>Emergency stop</h2><p>Current paper state: <?=acts_live_html($status['paper_state'])?>. This stops new paper checks only; it does not cancel or close any exchange order.</p>
<?php if ($status['can_pause_paper']): ?><form method="post"><input type="hidden" name="csrf" value="<?=acts_live_html($_SESSION['acts_csrf'])?>">
<button name="action" value="pause_paper" <?=$status['paper_state']==='paused'?'disabled':''?>>Emergency Stop (paper)</button></form><?php endif; ?>
<h2>Readiness checklist</h2><dl>
<?php foreach ($status['checks'] as $name=>$value): ?>
<dt><?=acts_live_html($labels[$name])?></dt><dd><?=acts_live_html(str_replace('_',' ',$value))?></dd>
<?php endforeach; ?>
</dl>
<?php if ($status['pilot_window']!==null): ?><p>Last 15 complete UTC days: <?=$status['pilot_window']['complete_days']?> days with complete paper-minute evidence; longest continuous run: <?=$status['pilot_window']['longest_run']?> days. These counts require separate review and are not proof of profit or live readiness.</p><?php endif; ?>
<?php if ($status['journal_review']!==null): ?><h2>Offline order recovery review</h2>
<p>Fixture intents: <?=$status['journal_review']['intents']?> · histories requiring consistency review: <?=$status['journal_review']['inconsistent']?> · observed intents requiring review: <?=$status['journal_review']['review_required']?>. A consistent synthetic record is not exchange evidence, and cannot authorize a retry or a real order.</p><?php endif; ?>
<?php if ($status['demo_evidence']!==null): ?><h2>Demo evidence (read only)</h2>
<p>Saved sandbox history only, real account verification nahi. Ye review Live Trading ON nahi kar sakta.</p>
<?php foreach($status['demo_evidence']['providers'] as $provider): ?><h3><?=acts_live_html($provider['provider'])?></h3>
<p><?=acts_live_html(str_replace('_',' ',$provider['state']))?> · Enabled plans: <?=$provider['enabled_plans']?><?php if($provider['plans_listed']<$provider['enabled_plans']): ?> (listed <?=$provider['plans_listed']?>; capacity review)<?php endif; ?> · Unresolved orders: <?=$provider['unresolved_orders']?> · Pending fill evidence: <?=$provider['terminal_fills_pending']?></p>
<?php foreach($provider['plans'] as $plan): ?><p><?=acts_live_html($plan['symbol'])?> · Plan #<?=$plan['plan_id']?> · current local scope <?=acts_live_html($plan['scope_mode'])?> · <?=$plan['complete_days']?> complete days · longest <?=$plan['longest_run']?> continuous days · historical <?=$plan['historical_complete_days']?> complete days (not current proof)</p><?php endforeach; ?>
<?php if($provider['current_account_evidence']!==null): $account=$provider['current_account_evidence']; ?>
<p>Current account receipt: <?=acts_live_html(str_replace('_',' ',$account['state']))?> · Checked order history: <?=$account['checked_orders']?> · current key P&amp;L match: <?=$account['current_key_pnl_records_match']?'Yes':'Review'?> · active pair disposal: <?=$account['current_key_disposal_present']?'Recorded':'Review'?></p>
<p>Order creation scope (advisory): <?php foreach($account['order_creation_scope_counts'] as $kind=>$count): ?><?=acts_live_html(str_replace('_',' ',$kind))?>: <?=$count?> · <?php endforeach; ?>current local journal coverage <?=$account['current_revision_order_provenance_verified']?'recorded':'review required'?>. No proof of current remote activity or execution permission.</p>
<p>Historical all-account P&amp;L match: <?=$provider['pnl_records_match']?'Yes':'Review'?> · historical disposal: <?=$provider['reconciled_disposal_present']?'Recorded':'Review'?>. Yeh current revision ya current remote balance ka proof nahi hai.</p>
<?php endif; ?>
<?php if($provider['blockers']!==[]): ?><ul><?php foreach($provider['blockers'] as $block): ?><li><?=acts_live_html(str_replace('_',' ',$block))?></li><?php endforeach; ?></ul><?php endif; ?>
<?php endforeach; ?><p>Saved fill evidence and journal coverage are not proof of actual remote balances, current account identity, scheduler uptime or profitable performance. Separate review required.</p><?php endif; ?>
<p><a href="paper-pilot.php">Review paper pilot evidence</a> · <a href="live-risk-settings.php">Configure OFF live risk drafts</a> · <a href="live-order-preview.php">Offline order risk preview</a> · <a href="live-market-check.php">CoinDCX public spot filters</a></p>
<p>Paper test results are not automatically treated as live approval. Do not enter exchange secrets here or in GitHub.</p>
<p><a href="risk.php">Paper Emergency Stop</a> · <a href="admin.php">Admin Status</a></p>
</main></body></html>
