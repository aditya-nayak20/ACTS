<?php
declare(strict_types=1);
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/local_session.php';
require __DIR__ . '/../private/services/strategy.php';
require __DIR__ . '/../private/services/paper_wallet.php';
acts_local_session();
if (!isset($_SESSION['acts_user_id'])) { http_response_code(401); exit('Sign in first.'); }
$_SESSION['acts_csrf'] ??= bin2hex(random_bytes(32));
$error = '';
try {
    $db = acts_app_db();
    if (!acts_can($db,$_SESSION,'strategy.enable')) { http_response_code(403); exit('Access denied.'); }
    $owner = $_SESSION['acts_user_id'];
    $fixture=acts_fixed_paper_fixture_enabled($db);
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method === 'POST') {
        if (!$fixture) { http_response_code(403);exit('Legacy fixed-price fixture is read-only. Use verified market-priced paper trading.'); }
        $token = $_POST['csrf'] ?? null;
        if (!is_string($token) || !hash_equals($_SESSION['acts_csrf'],$token)) {
            http_response_code(403); exit('Request rejected.');
        }
        $action = $_POST['action'] ?? null;
        if ($action === 'open') {
            $ok = acts_paper_open_wallet($db,$_SESSION);
            if (!$ok) { $error = 'Could not open demo wallet.'; }
        } elseif ($action === 'simulate') {
            $id = filter_var($_POST['strategy_id'] ?? '',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $qty = filter_var($_POST['units'] ?? '',FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>100]]);
            $side = $_POST['side'] ?? null;
            $key = $_POST['request_key'] ?? null;
            $result = $id && $qty && is_string($side) && is_string($key)
                ? acts_paper_simulate($db,$_SESSION,(int)$id,$side,(int)$qty,$key)
                : ['filled'=>false,'reason'=>'INVALID_INPUT'];
            $ok = $result['filled'];
            if (!$ok) { $error = 'No simulated fill: ' . $result['reason']; }
        } else {
            http_response_code(400); exit('Invalid request.');
        }
        if ($ok) { header('Location: paper.php',true,303); exit; }
        http_response_code(409);
    } elseif ($method !== 'GET') {
        header('Allow: GET, POST'); http_response_code(405); exit;
    }
    mysqli_begin_transaction($db,MYSQLI_TRANS_START_READ_ONLY);
    $wallet = PaperWallet($db,$owner);
    $recon = $wallet ? acts_paper_reconcile($db,$owner,$wallet) : null;
    $history = $wallet ? PaperOrders($db,['owner'=>$owner]) : [];
    $enrolled = array_column(UserStrategies($db,['user'=>$owner]),null,'strategy_id');
    $choices = array_values(array_filter(Strategies($db,[]),static fn(array $s): bool =>
        $s['strategy_key']==='DEMO_PAPER' && (int)($enrolled[(int)$s['id']]['status'] ?? 0)===1));
    mysqli_commit($db);
    mysqli_close($db);
} catch (Throwable $e) {
    http_response_code(503); exit('Paper simulator unavailable. No trade.');
}
function acts_paper_html(mixed $v): string { return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>ACTS Paper Wallet</title><link rel="stylesheet" href="status.css"></head>
<body><main><p class="badge">LEGACY FIXTURE · NO EXCHANGE</p><h1><?= $fixture ? 'Paper wallet' : 'Legacy fixed-price paper record' ?></h1>
<?php if ($fixture): ?><p>Isolated test database only: fictional DEMO fixture. Price INR 10.00; fee INR 0.10 per simulated fill.</p>
<?php else: ?><p>Historical fixed-price fixture records are read-only. No synthetic price or new fake order will be generated. <a href="priced-paper.php">Use market-priced Paper Trading</a> for verified closed market candles.</p><?php endif; ?>
<?php if ($error !== ''): ?><p role="alert"><?=acts_paper_html($error)?></p><?php endif; ?>
<?php if (!$wallet && $fixture): ?>
<form method="post"><input type="hidden" name="csrf" value="<?=acts_paper_html($_SESSION['acts_csrf'])?>"><button name="action" value="open">Open demo wallet with INR 10,000</button></form>
<?php elseif ($wallet): ?>
<dl><dt><?= $fixture ? 'Demo cash' : 'Legacy fixture cash' ?></dt><dd>INR <?=acts_paper_html(acts_demo_amount((int)$wallet['cash_minor']))?></dd>
<dt>DEMO units</dt><dd><?=(int)$wallet['demo_units']?></dd></dl>
<?php if ($recon && !$recon['matched']): ?>
<p role="alert">Wallet totals or history do not match. New simulated orders are blocked. No automatic repair was attempted.</p>
<?php elseif ($recon): ?>
<p>Wallet and ledger match (<?=(int)$recon['orders_checked']?> fills checked).</p>
<?php endif; ?>
<?php if ($fixture && $choices && $recon && $recon['matched']): ?>
<form method="post"><input type="hidden" name="csrf" value="<?=acts_paper_html($_SESSION['acts_csrf'])?>">
<input type="hidden" name="request_key" value="<?=bin2hex(random_bytes(16))?>">
<label>Approved strategy <select name="strategy_id"><?php foreach($choices as $s): ?><option value="<?=(int)$s['id']?>"><?=acts_paper_html($s['title'])?> v<?=(int)$s['version']?></option><?php endforeach; ?></select></label>
<label>Side <select name="side"><option value="buy">Buy</option><option value="sell">Sell</option></select></label>
<label>DEMO units <input type="number" name="units" min="1" max="100" required></label><button name="action" value="simulate">Simulate fill</button></form>
<?php elseif ($fixture && !$choices): ?><p>Enable an approved demo strategy before placing a simulated order.</p><?php endif; ?>
<h2>Recent simulated fills</h2>
<?php if (!$history): ?><p>No fills yet.</p><?php else: ?><ul><?php foreach ($history as $row): ?>
<li>#<?=(int)$row['id']?> <?=acts_paper_html($row['side'])?> <?=(int)$row['units']?> DEMO · <?=acts_paper_html($row['created'])?> UTC</li>
<?php endforeach; ?></ul><?php endif; ?>
<?php else: ?><p>No legacy fixture records for this account.</p><?php endif; ?>
<p><a href="strategies.php">Strategies</a> · <a href="priced-paper.php">CoinDCX-priced paper trading</a> · <a href="account.php">Back to account</a></p></main></body></html>
