<?php
declare(strict_types=1);
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/local_session.php';
require __DIR__ . '/../private/services/paper_dashboard.php';

acts_local_session();
header('Cache-Control: private, no-store');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET')!=='GET') { header('Allow: GET'); http_response_code(405); exit('Read only.'); }
if (!isset($_SESSION['acts_user_id'])) { http_response_code(401); exit('Sign in first.'); }
try {
    $db=acts_app_db();
    $dash=acts_paper_dashboard($db,$_SESSION);
    mysqli_close($db);
    if ($dash===null) { http_response_code(403); exit('Access denied.'); }
} catch (Throwable $e) { http_response_code(503); exit('Paper dashboard unavailable.'); }

function acts_dashboard_html(mixed $v): string { return htmlspecialchars((string)$v,ENT_QUOTES | ENT_SUBSTITUTE,'UTF-8'); }
function acts_dashboard_money(?int $v): string { return $v===null ? 'Review required' : acts_demo_amount($v); }
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>ACTS Paper Dashboard</title>
<link rel="stylesheet" href="status.css"><link rel="stylesheet" href="paper-dashboard.css">
</head>
<body><main class="paper-dashboard">
<header>
<p class="badge">FICTIONAL FUNDS · READ ONLY</p>
<h1>Paper trading dashboard</h1>
<p><?= $dash['paper_open'] ? 'Paper checks are open.' : 'Paper entries paused.' ?> Live trading is disabled. <a href="live-trading.php">Live Trading Status (admin)</a>.</p>
<nav aria-label="Paper trading"><a href="market-chart.php">Market chart</a> <a href="demo-exchanges.php">Demo Exchanges (admin)</a> <a href="paper-risk-settings.php">My Risk Settings</a> <a href="paper-position-plan.php">Position Planning Preview</a> <a href="paper-drawdown.php">Equity and Drawdown</a> <a href="priced-paper.php">Open priced simulator</a> <a href="paper.php">Legacy fixed-price fixture (read-only in local mode)</a> <a href="paper-auto.php">Automatic paper settings</a> <a href="strategy-comparison.php">Strategy comparison</a> <a href="walk-forward.php">Walk-Forward Backtest</a> <a href="wallet-health.php">Wallet Health</a> <a href="paper-daily.php">Daily Paper Activity</a> <a href="account.php">My account</a></nav>
</header>
<section aria-labelledby="paper-report"><h2 id="paper-report">Download a paper CSV</h2>
<p>Export your priced demo fills or automatic decisions. Dates are UTC, inclusive, up to 31 days.</p>
<form class="report-filters" action="paper-export.php" method="get">
<label>Report <select name="type"><option value="fills">Priced demo fills</option><option value="decisions">Automatic decisions</option></select></label>
<label>Currency <select name="quote"><option value="ALL">INR and USDT</option><option value="INR">INR</option><option value="USDT">USDT</option></select></label>
<label>From <input type="date" name="from" value="<?=gmdate('Y-m-d',time()-6*86400)?>" required></label>
<label>Through <input type="date" name="to" value="<?=gmdate('Y-m-d')?>" required></label>
<button>Download CSV</button>
</form></section>
<?php if ($dash['review']): ?><p class="review" role="alert">Some paper balances need reconciliation. Check the affected wallets before relying on their totals.</p><?php endif; ?>
<p>Balances are separate for each pair. Realized P&amp;L is from settled sells after fees; open positions are not valued here.</p>
<p>Risk alerts appear at 80% of each currency's account limit. Loss usage: UTC day, Monday-start week, and calendar month. Uses conservative settled loss charges and fees, not unrealized mark-to-market loss.</p>
<?php foreach ($dash['groups'] as $currency=>$rows): ?>
<section aria-labelledby="group-<?=acts_dashboard_html($currency)?>">
<h2 id="group-<?=acts_dashboard_html($currency)?>"><?=acts_dashboard_html($currency)?> demo wallets</h2>
<?php $alerts=acts_paper_risk_alerts($dash['limits'][$currency]); if ($alerts!==null): ?>
<div class="risk-grid" aria-label="<?=acts_dashboard_html($currency)?> account risk alerts">
<?php foreach ($alerts as $kind=>$meter):
    $title=['exposure'=>'Committed exposure','daily'=>'UTC daily risk','weekly'=>'UTC weekly risk','monthly'=>'UTC monthly risk'][$kind];
    $status=['normal'=>'Below warning level','near'=>'Near limit','limit'=>'Limit reached'][$meter['state']];
    $label=$currency.' '.$title;
?>
<article class="risk-meter <?=acts_dashboard_html($meter['state'])?>">
<h3><?=acts_dashboard_html($title)?></h3>
<p><strong><?=acts_dashboard_html($status)?></strong> · <?=acts_dashboard_html($meter['percent'])?> used</p>
<meter min="0" max="<?=$meter['cap']?>" high="<?=$meter['warning_at']?>" optimum="0"
    value="<?=min($meter['used'],$meter['cap'])?>" aria-label="<?=acts_dashboard_html($label)?>">
    <?=acts_dashboard_html($meter['percent'])?>
</meter>
<p><?=acts_dashboard_money($meter['used'])?> / <?=acts_dashboard_money($meter['cap'])?>
    · <?=acts_dashboard_money($meter['available'])?> remaining</p>
<?php if ($meter['state']==='limit'): ?>
<p role="alert"><?= $kind==='exposure' ? 'Orders that increase exposure are blocked.' : ($kind==='daily'?'New demo fills are blocked by the daily risk guard.':'New buys and buy fills are blocked by this period risk guard.') ?></p>
<?php elseif ($meter['state']==='near'): ?>
<p role="status">New orders still need to pass all risk checks.</p>
<?php endif; ?>
</article>
<?php endforeach; ?>
</div>
<?php else: ?><p class="review" role="alert">Account-wide risk could not be verified. New fills are blocked.</p><?php endif; ?>
<?php if (!$rows): ?><p>No <?=acts_dashboard_html($currency)?> wallets yet.</p><?php endif; ?>
<div class="wallet-grid">
<?php foreach ($rows as $w): ?>
<article class="wallet">
<h3><?=acts_dashboard_html($w['pair'])?></h3>
<?php if (!$w['verified']): ?><p class="review">Wallet check failed.</p><?php endif; ?>
<dl>
<dt>Recorded virtual opening</dt><dd><?=acts_dashboard_html($w['funding_state']==='LEGACY_UNATTESTED'?'Legacy history — review required':acts_dashboard_money($w['opening_minor']))?></dd>
<dt>Total cash</dt><dd><?=acts_dashboard_html(acts_dashboard_money($w['cash']))?></dd>
<dt>Available cash</dt><dd><?=acts_dashboard_html(acts_dashboard_money($w['available_cash']))?></dd>
<dt>Reserved cash</dt><dd><?=acts_dashboard_html(acts_dashboard_money($w['cash_held']))?></dd>
<dt>Available lots</dt><dd><?=acts_dashboard_html($w['available_lots'] ?? 'Review required')?></dd>
<dt>Reserved lots</dt><dd><?=$w['lots_held']?></dd>
<dt>Total fees</dt><dd><?=acts_dashboard_html(acts_dashboard_money($w['fees']))?></dd>
<dt>Realized P&amp;L</dt><dd><?=acts_dashboard_html(acts_dashboard_money($w['pnl']))?></dd>
<dt>Open orders</dt><dd><?=$w['open_orders']?></dd>
</dl>
</article>
<?php endforeach; ?>
</div></section>
<?php endforeach; ?>
<?php if ($dash['wallets_truncated']): ?><p>Showing the first 50 wallets by pair.</p><?php endif; ?>
<section aria-labelledby="open-orders"><h2 id="open-orders">Open orders</h2>
<?php if (!$dash['orders']): ?><p>No open orders.</p><?php else: ?><ul class="dash-list">
<?php foreach ($dash['orders'] as $o): ?>
<li><strong>#<?=(int)$o['id']?> <?=acts_dashboard_html($o['pair'])?> <?=acts_dashboard_html(strtoupper($o['side']))?></strong>
<span><?=(int)$o['remaining_lots']?> of <?=(int)$o['lots']?> lots remaining · expires <?=gmdate('Y-m-d H:i:s',(int)$o['expires_epoch'])?> UTC</span></li>
<?php endforeach; ?></ul><?php endif; ?>
<?php if ($dash['orders_truncated']): ?><p>Showing the 50 most recent open orders.</p><?php endif; ?>
</section>
<section aria-labelledby="recent-fills"><h2 id="recent-fills">Recent priced demo fills</h2>
<?php if (!$dash['fills']): ?><p>No priced fills yet.</p><?php else: ?><ul class="dash-list">
<?php foreach ($dash['fills'] as $f): ?>
<li><strong>#<?=(int)$f['id']?> <?=acts_dashboard_html($f['pair'])?> <?=acts_dashboard_html(strtoupper($f['side']))?></strong>
<span><?=(int)$f['lots']?> lots · fee <?=acts_dashboard_html(acts_dashboard_money((int)$f['fee_minor']))?><?php if ($f['auto_plan_id']!==null): ?> · Automatic paper<?php endif; ?></span></li>
<?php endforeach; ?></ul><?php endif; ?>
</section>
</main></body></html>
