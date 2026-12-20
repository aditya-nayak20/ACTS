<?php
declare(strict_types=1);
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/local_session.php';
require __DIR__ . '/../private/services/rbac.php';
require __DIR__ . '/../private/services/backtest.php';
require __DIR__ . '/../private/services/walk_forward_report.php';

acts_local_session();
header('Cache-Control: private, no-store');
$method=$_SERVER['REQUEST_METHOD']??'GET';
if (!in_array($method,['GET','POST'],true)) { header('Allow: GET, POST'); http_response_code(405); exit; }
if (!isset($_SESSION['acts_user_id'])) { http_response_code(401); exit('Sign in first.'); }
try {
    $db=acts_app_db();
    $allowed=acts_can($db,$_SESSION,'strategy.enable');
    mysqli_close($db);
    if (!$allowed) { http_response_code(403); exit('Access denied.'); }
} catch (Throwable $e) { http_response_code(503); exit('Backtest unavailable.'); }

$_SESSION['acts_csrf']??=bin2hex(random_bytes(32));
$csrf=$_SESSION['acts_csrf'];
$fields=['lookbacks'=>'2,3','capital'=>'100.00','fee'=>'100','slip'=>'100','calibration'=>'5','test'=>'2'];
$report=null; $notice='';
if ($method==='POST') {
    $posted=$_POST['csrf']??null;
    if (!is_string($posted) || !hash_equals($csrf,$posted)) { http_response_code(403); exit('Request rejected.'); }
    $action=$_POST['action']??'preview';
    if (!in_array($action,['preview','download'],true)) { http_response_code(400); exit('Invalid backtest action.'); }
    session_write_close();
    try {
        foreach ($fields as $name=>$default) {
            $value=$_POST[$name]??null;
            if (!is_string($value) || strlen($value)>32) { throw new InvalidArgumentException('Complete all backtest settings.'); }
            $fields[$name]=$value;
        }
        if (!preg_match('/\A[1-9][0-9]{0,2}(?:,[1-9][0-9]{0,2}){1,7}\z/',$fields['lookbacks'])) {
            throw new InvalidArgumentException('Enter two to eight lookbacks, separated by commas.');
        }
        foreach (['fee','slip','calibration','test'] as $number) {
            if (!ctype_digit($fields[$number]) || strlen($fields[$number])>5) {
                throw new InvalidArgumentException('Fees, slippage and candle counts must be whole numbers.');
            }
        }
        $capital=acts_risk_minor($fields['capital']);
        if ($capital===null) { throw new InvalidArgumentException('Enter fictional capital with up to two decimal places.'); }
        $file=$_FILES['candles']??[];
        $path=$file['tmp_name']??null;
        if (($file['error']??null)!==UPLOAD_ERR_OK || !is_string($path) || !is_uploaded_file($path) ||
            !is_int($file['size']??null) || $file['size']<1 || $file['size']>2*1024*1024) {
            throw new InvalidArgumentException('Choose a candle CSV no larger than 2 MiB.');
        }
        $report=acts_backtest_walk_forward(acts_backtest_read_csv($path),array_map('intval',explode(',',$fields['lookbacks'])),
            $capital,(int)$fields['fee'],(int)$fields['slip'],(int)$fields['calibration'],(int)$fields['test']);
        if ($action==='download') {
            $csv=acts_walk_forward_csv($report);
            header('Content-Type: text/csv; charset=UTF-8');
            header('Content-Disposition: attachment; filename="acts-walk-forward.csv"');
            echo $csv;
            exit;
        }
    } catch (InvalidArgumentException $e) { http_response_code(422); $notice=$e->getMessage(); }
    catch (Throwable $e) { http_response_code(503); $notice='Backtest could not run.'; }
} else { session_write_close(); }

function acts_walk_html(string $s): string { return htmlspecialchars($s,ENT_QUOTES | ENT_SUBSTITUTE,'UTF-8'); }
function acts_walk_time(int $ms): string { return gmdate('Y-m-d H:i',intdiv($ms,1000)); }
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Walk-Forward Backtest · ACTS</title>
<link rel="stylesheet" href="status.css"><link rel="stylesheet" href="paper-dashboard.css">
<link rel="stylesheet" href="walk-forward.css">
</head>
<body><main class="paper-dashboard">
<header>
<p class="badge">OFFLINE SIMULATION · NO ORDERS</p>
<h1>Walk-Forward Backtest</h1>
<nav><a href="paper-dashboard.php">Back to Paper dashboard</a></nav>
<p>Test one market across separate time periods. This does not change settings or wallets, save files, or call any external API.</p>
</header>
<form method="post" enctype="multipart/form-data" class="walk-form">
<input type="hidden" name="csrf" value="<?=acts_walk_html($csrf)?>">
<label class="walk-full">Candle CSV (max 2 MiB) <input type="file" name="candles" accept=".csv,text/csv" required></label>
<p class="walk-full">Header: <code>open_time_ms,open,high,low,close</code>. Use completed candles from one market, with ascending timestamps and no gaps.</p>
<label>Lookbacks (e.g. 2,3) <input name="lookbacks" maxlength="32" value="<?=acts_walk_html($fields['lookbacks'])?>" required></label>
<label>Fictional starting cash <input name="capital" inputmode="decimal" maxlength="14" value="<?=acts_walk_html($fields['capital'])?>" required></label>
<label>Fees (bps) <input name="fee" type="number" min="0" max="1000" value="<?=acts_walk_html($fields['fee'])?>" required></label>
<label>Slippage (bps) <input name="slip" type="number" min="0" max="1000" value="<?=acts_walk_html($fields['slip'])?>" required></label>
<label>Older candles per selection <input name="calibration" type="number" min="4" max="20000" value="<?=acts_walk_html($fields['calibration'])?>" required></label>
<label>Later candles per test <input name="test" type="number" min="2" max="20000" value="<?=acts_walk_html($fields['test'])?>" required></label>
<p class="walk-full">100 bps = 1%. The defaults fit the synthetic example and are not recommendations.</p>
<div class="walk-full walk-actions">
<button type="submit" name="action" value="preview">Run offline backtest</button>
<button type="submit" name="action" value="download">Download results CSV</button>
</div>
<p class="walk-full">To get the file without a preview, choose your candle CSV and select Download results CSV.</p>
</form>
<?php if ($notice!==''): ?><p class="review" role="alert"><?=acts_walk_html($notice)?></p><?php endif; ?>
<?php if ($report!==null): ?>
<section aria-labelledby="walk-result">
<h2 id="walk-result">Test results</h2>
<p>Test windows: <?=$report['test_window_count']?> · Positive: <?=$report['positive_windows']?> · Flat: <?=$report['flat_windows']?> · Negative: <?=$report['negative_windows']?></p>
<p>Windows with no fills: <?=$report['windows_without_fills']?> · Unused trailing candles: <?=$report['unused_trailing_rows']?>. Each window starts with fresh fictional cash. Amounts use the CSV market's quote currency.</p>
<p>Buy-and-hold buys one demo unit at the second candle's open with the same costs, then values it at the last close. It is unavailable if there is not enough starting cash. The difference is strategy P&amp;L minus buy-and-hold P&amp;L.</p>
<div class="wallet-grid">
<?php foreach ($report['windows'] as $i=>$window): ?>
<article class="wallet">
<h3>Test window <?=$i+1?></h3>
<p><?=acts_walk_time($window['validation_first_open_ms'])?> to <?=acts_walk_time($window['validation_last_open_ms'])?> UTC</p>
<dl>
<dt>Lookback</dt><dd><?=$window['selected_lookback']?></dd>
<dt>Strategy net P&amp;L</dt><dd><?=acts_walk_amount($window['net_pnl_minor'])?></dd>
<dt>Buy-and-hold net P&amp;L</dt><dd><?=$window['buy_hold_pnl_minor']===null ? 'Unavailable' : acts_walk_amount($window['buy_hold_pnl_minor'])?></dd>
<dt>Difference</dt><dd><?=$window['strategy_minus_buy_hold_minor']===null ? '—' : acts_walk_amount($window['strategy_minus_buy_hold_minor'])?></dd>
<dt>Fees</dt><dd><?=acts_walk_amount($window['fees_paid_minor'])?></dd>
<dt>Drawdown</dt><dd><?=acts_walk_amount($window['max_close_to_close_drawdown_bps'])?>%</dd>
<dt>Demo fills</dt><dd><?=$window['fills_count']?></dd>
</dl>
</article>
<?php endforeach; ?>
</div></section>
<?php endif; ?>
</main></body></html>
