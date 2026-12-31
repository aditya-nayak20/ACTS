<?php
declare(strict_types=1);
require_once __DIR__.'/../private/services/api_profile.php';
require __DIR__.'/../private/services/local_session.php';
require_once __DIR__.'/../private/models/demo_exchange_order.php';
require __DIR__.'/../private/models/demo_auto_plan.php';
require __DIR__.'/../private/services/demo_reconciliation_queue.php';
require __DIR__.'/../private/models/demo_wallet_baseline.php';
acts_local_session();
if (($_SERVER['REQUEST_METHOD']??'GET')!=='GET') { header('Allow: GET');http_response_code(405);exit('Read only.'); }
if (!isset($_SESSION['acts_user_id'])) { http_response_code(401);exit('Sign in first.'); }
try {
    $db=acts_app_db();
    if (!acts_can($db,$_SESSION,'admin.status.view')||!acts_can($db,$_SESSION,'risk.control')) { http_response_code(403);exit('Admin access required.'); }
    $owner=$_SESSION['acts_user_id'];$profiles=array_column(ApiProfiles($db),'status','provider');$history=[];$evidence=[];$backlog=[];
    foreach (['bybit_demo','binance_testnet'] as $p) { $history[$p]=DemoExchangeOrders($db,$owner,$p);$evidence[$p]=array_column(DemoFillReconciliations($db,$owner,$p),null,'client_id');$backlog[$p]=acts_demo_reconciliation_backlog($db,$owner,$p); }
    $plans=DemoAutoPlans($db,$owner);$baselines=DemoWalletBaselines($db,$owner);
    mysqli_close($db);
} catch (Throwable $e) { http_response_code(503);exit('Demo exchange history unavailable.'); }
function exchange_html(mixed $v):string { return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>ACTS Demo Exchanges</title><link rel="stylesheet" href="status.css"><link rel="stylesheet" href="market-chart.css"></head>
<body><main class="market-chart"><p class="badge">VIRTUAL FUNDS ONLY · LIVE OFF</p><h1>Demo exchanges</h1>
<p>CoinDCX local paper simulator is separate. These two sandbox accounts have independent virtual balances and histories. Orders do not modify the local paper wallet.</p>
<p>Local admin ID: <?=exchange_html($owner)?> · <a href="api-settings.php">Encrypted demo API settings</a> · <a href="demo-readiness.php">Demo Trading Readiness</a> · <a href="demo-protection-readiness.php">Protective demo audit</a> · <a href="paper-dashboard.php">Paper dashboard</a></p>
<p>Actual account connection is not verified until you run the demo CLI connection check. Submit/cancel are explicit CLI-only actions; Automatic demo plans are separately opt-in, with an approved USDT strategy, explicit quantity, bounded attempts, and sandbox-only flags.</p>
<?php foreach (['bybit_demo'=>'Bybit Demo Spot','binance_testnet'=>'Binance Spot Testnet'] as $provider=>$label): ?>
<section><h2><?=exchange_html($label)?></h2><p>Profile: <?=(int)($profiles[$provider]??0)===1?'Enabled, connection unverified':'Off or not configured'?></p>
<p>Terminal orders awaiting verified fills: <?=exchange_html($backlog[$provider]['pending'])?> <?php if($backlog[$provider]['oldest_terminal_epoch']!==null): ?> · oldest terminal status <?=exchange_html(gmdate('Y-m-d H:i:s',$backlog[$provider]['oldest_terminal_epoch']))?> UTC · Review promptly<?php endif; ?></p>
<div class="table-scroll"><table><thead><tr><th>Client ID</th><th>Pair</th><th>Side</th><th>Quantity</th><th>Limit</th><th>Filled</th><th>Journal state</th><th>Fill evidence</th><th>Virtual quote total</th><th>Fees by asset</th></tr></thead><tbody>
<?php foreach ($history[$provider] as $row): ?><tr><?php foreach (['client_id','symbol','side','quantity','limit_price','filled_quantity','state'] as $column): ?><td><?=exchange_html($row[$column])?></td><?php endforeach; ?><?php $match=$evidence[$provider][$row['client_id']]??null; ?><td><?=$match===null?'Unverified':'Matched'?></td><td><?=exchange_html($match['quote_total']??'—')?></td><td><?=exchange_html($match['fee_totals']??'—')?></td></tr><?php endforeach; ?>
</tbody></table></div><?php if (!$history[$provider]): ?><p>No demo exchange orders recorded.</p><?php endif; ?></section><?php endforeach; ?>
<section><h2>Demo wallet reconciliation</h2><p>Capture an opening virtual balance using the local CLI and compare later against matched fills and fees. This page never requests account balances or shows private balances. Earlier credential baselines do not cover a replaced key.</p>
<p>Recorded opening baselines: <?=exchange_html(count($baselines))?> (latest 100)</p>
<ul><?php foreach($baselines as $b): ?><li><?=exchange_html($b['provider'])?> — <?=exchange_html($b['created'])?> UTC</li><?php endforeach; ?></ul>
<p>Run <code>php scripts/demo-wallet-reconciliation.php check PROVIDER ADMIN_ID</code> locally. Read the setup guide for baseline capture; mismatches require review, never an automatic balance adjustment.</p></section>
<section><h2>External demo automatic plans</h2><p><a href="demo-pairs.php">Manage dynamic pair ON/OFF settings</a> · <a href="demo-chart.php">Saved pair candlestick chart</a> · <a href="demo-pnl.php">Virtual realized profit/loss</a> · <a href="demo-pilot.php">15-day demo pilot evidence</a></p>
<div class="table-scroll"><table><thead><tr><th>ID</th><th>Provider</th><th>Pair</th><th>Strategy ID</th><th>Quantity</th><th>Daily max</th><th>Enabled</th></tr></thead><tbody>
<?php foreach ($plans as $plan): ?><tr><?php foreach (['id','provider','symbol','strategy_id','quantity','max_daily_attempts','status'] as $col): ?><td><?=exchange_html($plan[$col])?></td><?php endforeach; ?></tr><?php endforeach; ?>
</tbody></table></div><?php if (!$plans): ?><p>No automatic demo plans configured.</p><?php endif; ?></section>
<p>Run the separate hourly demo reconciliation queue locally, or reconcile individual terminal orders manually. The queue never submits or cancels an order. Outstanding counts include older credential generations; investigate mismatches and persistent backlog. Quote totals and fees are evidence only, not net profit/loss. Live trading remains OFF. Missing or uncertain responses require status review, never automated resubmission.</p></main></body></html>
