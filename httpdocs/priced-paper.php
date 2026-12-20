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
        $pair=$_POST['pair'] ?? null;
        $key=$_POST['request_key'] ?? null;
        $side=$_POST['side'] ?? null;
        $strategy=filter_var($_POST['strategy_id'] ?? null,FILTER_VALIDATE_INT);
        $lots=filter_var($_POST['lots'] ?? null,FILTER_VALIDATE_INT);
        $r=is_string($pair) && strlen($pair)<=48 && is_string($key) && is_string($side) && is_int($strategy) && is_int($lots)
            ? acts_priced_paper_trade($db,$_SESSION,$strategy,$pair,$lots,$key,$side)
            : ['filled'=>false,'reason'=>'INVALID_INPUT'];
        if ($r['filled']) { header('Location: priced-paper.php',true,303); exit; }
        $error=$r['reason'];
        http_response_code(409);
    } elseif ($method!=='GET') { header('Allow: GET, POST'); http_response_code(405); exit; }
    $elig=array_column(UserStrategies($db,['user'=>$owner]),null,'strategy_id');
    $versions=array_filter(Strategies($db,[]),static fn(array $s): bool=>
        in_array($s['strategy_key'],['DEMO_PAPER','DEMO_PRICED_USDT'],true) && (int)($elig[(int)$s['id']]['status']??0)===1);
    $wallets=PricedWallets($db,['owner'=>$owner]);
    $fills=PricedFills($db,['owner'=>$owner]);
    mysqli_close($db);
} catch (Throwable $e) { http_response_code(503); exit('Priced simulator unavailable. No trade.'); }
function acts_priced_html(mixed $v): string { return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8'); }
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>ACTS Priced Paper Trading</title><link rel="stylesheet" href="status.css"></head>
<body><main><p class="badge">DEMO · NO EXCHANGE ORDERS</p><h1>Priced paper trading</h1>
<p>Uses a fresh closed CoinDCX 1-minute candle. INR and USDT are simulated separately per pair. One lot is 0.0001 base asset. Approved strategy currency must match the pair. The candle close is not an executable quote.</p>
<?php if ($error!==''): ?><p role="alert">No simulated fill: <?=acts_priced_html($error)?></p><?php endif; ?>
<?php if ($versions): ?><form method="post">
<input type="hidden" name="csrf" value="<?=acts_priced_html($_SESSION['acts_csrf'])?>">
<input type="hidden" name="request_key" value="<?=bin2hex(random_bytes(16))?>">
<label>Active CoinDCX INR or USDT pair <input name="pair" maxlength="48" required></label>
<label>Approved version <select name="strategy_id"><?php foreach($versions as $s): ?><option value="<?=(int)$s['id']?>"><?=acts_priced_html($s['title'])?> v<?=(int)$s['version']?> · <?=acts_priced_html($s['quote_currency'])?></option><?php endforeach; ?></select></label>
<label>Lots <input name="lots" type="number" min="1" max="10000" required></label><button name="side" value="buy">Simulate buy</button> <button name="side" value="sell">Simulate sell</button>
</form><?php else: ?><p>Enable the approved paper demo strategy to try a simulated buy.</p><?php endif; ?>
<h2>Fictional wallets</h2><ul><?php foreach($wallets as $w): ?><li><?=acts_priced_html($w['pair'])?> · <?=acts_priced_html(acts_priced_market_policy($w['pair'])['quote'] ?? '?')?> <?=acts_priced_html(acts_demo_amount((int)$w['cash_minor']))?> · <?=(int)$w['lots']?> lots</li><?php endforeach; ?></ul>
<h2>Recent priced fills</h2><ul><?php foreach($fills as $f): $quote=acts_priced_market_policy($f['pair'])['quote'] ?? '?'; ?><li><?=acts_priced_html($f['pair'])?> · <?=acts_priced_html(strtoupper($f['side']))?> · <?=(int)$f['lots']?> lots · <?=acts_priced_html($quote)?> <?=acts_priced_html(acts_demo_amount((int)$f['notional_minor']))?> before fee<?php if ($f['side']==='sell'): ?> · P&amp;L <?=acts_priced_html($quote)?> <?=acts_priced_html(acts_demo_amount((int)$f['notional_minor']-(int)$f['fee_minor']-(int)$f['released_cost_minor']))?><?php endif; ?> · candle <?=gmdate('Y-m-d H:i',intdiv((int)$f['candle_open_ms'],1000))?> UTC</li><?php endforeach; ?></ul>
<p><a href="paper.php">Fixed-price demo</a></p></main></body></html>
