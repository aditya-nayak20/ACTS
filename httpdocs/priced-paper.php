<?php
declare(strict_types=1);
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/local_session.php';
require __DIR__ . '/../private/services/strategy.php';
require __DIR__ . '/../private/services/priced_paper.php';
acts_local_session();
if (!isset($_SESSION['acts_user_id'])) { http_response_code(401); exit('Sign in first.'); }
$_SESSION['acts_csrf'] ??= bin2hex(random_bytes(32));
$error='';
try {
    $db=acts_app_db();
    if (!acts_can($db,$_SESSION,'strategy.enable')) { http_response_code(403); exit('Access denied.'); }
    $owner=$_SESSION['acts_user_id'];
    $method=$_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method==='POST') {
        if (!is_string($_POST['csrf'] ?? null) || !hash_equals($_SESSION['acts_csrf'],$_POST['csrf'])) {
            http_response_code(403); exit('Request rejected.');
        }
        $action=$_POST['action'] ?? 'instant';
        $pair=$_POST['pair'] ?? null;
        $key=$_POST['request_key'] ?? null;
        $side=$_POST['side'] ?? null;
        $strategy=filter_var($_POST['strategy_id'] ?? null,FILTER_VALIDATE_INT);
        $lots=filter_var($_POST['lots'] ?? null,FILTER_VALIDATE_INT);
        $ttl=filter_var($_POST['ttl'] ?? 60,FILTER_VALIDATE_INT);
        $order=filter_var($_POST['order_id'] ?? null,FILTER_VALIDATE_INT);
        $r=['filled'=>false,'reason'=>'INVALID_INPUT'];
        if ($action==='cancel' && is_int($order)) {
            $r=['accepted'=>acts_priced_order_cancel($db,$_SESSION,$order),'reason'=>'ORDER_UNAVAILABLE'];
        } elseif ($action==='fill' && is_int($order) && is_int($lots) && is_string($key)) {
            $r=acts_priced_order_fill($db,$_SESSION,$order,$lots,$key);
        } elseif (in_array($action,['instant','reserve'],true) &&
            is_string($pair) && strlen($pair)<=48 && is_string($key) && is_string($side) && is_int($strategy) && is_int($lots) && is_int($ttl)) {
            $r=acts_priced_paper_trade($db,$_SESSION,$strategy,$pair,$lots,$key,$side,reserve:$action==='reserve',ttl:$ttl);
        }
        if (($r['filled'] ?? false) || ($r['accepted'] ?? false)) { header('Location: priced-paper.php',true,303); exit; }
        $error=$r['reason'];
        http_response_code(409);
    } elseif ($method!=='GET') { header('Allow: GET, POST'); http_response_code(405); exit; }
    $elig=array_column(UserStrategies($db,['user'=>$owner]),null,'strategy_id');
    $versions=array_filter(Strategies($db,[]),static fn(array $s): bool=>
        in_array($s['strategy_key'],['DEMO_PAPER','DEMO_PRICED_USDT'],true) && (int)($elig[(int)$s['id']]['status']??0)===1);
    $wallets=PricedWallets($db,['owner'=>$owner]);
    foreach ($wallets as &$wallet) { $wallet['holds']=acts_priced_order_holds($db,$owner,$wallet['pair']); }
    unset($wallet);
    $orders=PricedOrders($db,['owner'=>$owner]);
    $fills=PricedFills($db,['owner'=>$owner]);
    mysqli_close($db);
} catch (Throwable $e) { http_response_code(503); exit('Priced simulator unavailable. No trade.'); }
function acts_priced_html(mixed $v): string { return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8'); }
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>ACTS Priced Paper Trading</title><link rel="stylesheet" href="status.css"></head>
<body><main><p class="badge">DEMO · NO EXCHANGE ORDERS</p><h1>Priced paper trading</h1>
<p>Uses a fresh closed CoinDCX 1-minute candle. INR and USDT are simulated separately per pair. One lot is 0.0001 base asset. Approved strategy currency must match the pair. The candle close is not an executable quote.</p>
<?php if ($error!==''): ?><p role="alert">No change: <?=acts_priced_html($error)?></p><?php endif; ?>
<?php if ($versions): ?><form method="post">
<input type="hidden" name="csrf" value="<?=acts_priced_html($_SESSION['acts_csrf'])?>">
<input type="hidden" name="request_key" value="<?=bin2hex(random_bytes(16))?>">
<label>Active CoinDCX INR or USDT pair <input name="pair" maxlength="48" required></label>
<label>Approved version <select name="strategy_id"><?php foreach($versions as $s): ?><option value="<?=(int)$s['id']?>"><?=acts_priced_html($s['title'])?> v<?=(int)$s['version']?> · <?=acts_priced_html($s['quote_currency'])?></option><?php endforeach; ?></select></label>
<label>Mode <select name="action"><option value="instant">Simulate now</option><option value="reserve">Reserve for partial fills</option></select></label>
<label>Expires after (reserved orders only) <select name="ttl"><option value="15">15 minutes</option><option value="60" selected>1 hour</option><option value="240">4 hours</option></select></label>
<label>Lots <input name="lots" type="number" min="1" max="10000" required></label><button name="side" value="buy">Buy</button> <button name="side" value="sell">Sell</button>
</form><?php else: ?><p>Enable the approved paper demo strategy to try a simulated buy.</p><?php endif; ?>
<h2>Fictional wallets</h2>
<ul><?php foreach($wallets as $w): $quote=acts_priced_market_policy($w['pair'])['quote'] ?? '?'; ?>
<li><?=acts_priced_html($w['pair'])?> · <?=acts_priced_html($quote)?> <?=acts_priced_html(acts_demo_amount((int)$w['cash_minor']))?>
(<?=acts_priced_html(acts_demo_amount((int)$w['holds']['cash_held']))?> reserved)
· <?=(int)$w['lots']?> lots (<?=(int)$w['holds']['sell_lots']?> reserved)</li>
<?php endforeach; ?></ul>
<h2>Reserved orders</h2>
<p>A reservation uses the latest closed candle as its price limit. Fills are manual simulations, not actual market matches.</p>
<?php foreach ($orders as $o): $remain=(int)$o['remaining_lots']; $initial=(int)$o['lots']; $status=(int)$o['status']; $expired=$o['expired_ms']!==null || ($status===3 && (int)$o['due']===1); ?>
<section>
<p>#<?=(int)$o['id']?> · <?=acts_priced_html($o['pair'])?> · <?=acts_priced_html(strtoupper($o['side']))?> ·
<?=$initial-$remain?>/<?=$initial?> lots filled · <?=acts_priced_html($expired ? 'Expired' : ($status===3 ? ($remain===$initial ? 'Open' : 'Partially filled') : ($status===4 ? 'Filled' : 'Cancelled')))?> · limit
<?=acts_priced_html(intdiv((int)$o['limit_micros'],1000000).'.'.str_pad((string)((int)$o['limit_micros']%1000000),6,'0',STR_PAD_LEFT))?> · expires <?=gmdate('Y-m-d H:i:s',(int)$o['expires_epoch'])?> UTC</p>
<?php if ($status===3 && !$expired): ?>
<form method="post">
<input type="hidden" name="csrf" value="<?=acts_priced_html($_SESSION['acts_csrf'])?>">
<input type="hidden" name="order_id" value="<?=(int)$o['id']?>">
<input type="hidden" name="request_key" value="<?=bin2hex(random_bytes(16))?>">
<label>Lots to fill <input name="lots" type="number" min="1" max="<?=$remain?>" required></label>
<button name="action" value="fill">Simulate fill</button>
<button name="action" value="cancel" formnovalidate>Cancel remaining lots</button>
</form>
<?php endif; ?>
</section>
<?php endforeach; ?>
<h2>Recent priced fills</h2><ul><?php foreach($fills as $f): $quote=acts_priced_market_policy($f['pair'])['quote'] ?? '?'; ?><li><?=acts_priced_html($f['pair'])?> · <?=acts_priced_html(strtoupper($f['side']))?> · <?=(int)$f['lots']?> lots · <?=acts_priced_html($quote)?> <?=acts_priced_html(acts_demo_amount((int)$f['notional_minor']))?> before fee<?php if ($f['side']==='sell'): ?> · P&amp;L <?=acts_priced_html($quote)?> <?=acts_priced_html(acts_demo_amount((int)$f['notional_minor']-(int)$f['fee_minor']-(int)$f['released_cost_minor']))?><?php endif; ?> · candle <?=gmdate('Y-m-d H:i',intdiv((int)$f['candle_open_ms'],1000))?> UTC</li><?php endforeach; ?></ul>
<p><a href="paper-dashboard.php">Paper dashboard</a> · <a href="paper.php">Legacy fixed-price fixture (read-only in local mode)</a></p></main></body></html>
