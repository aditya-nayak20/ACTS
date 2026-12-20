<?php
declare(strict_types=1);
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/local_session.php';
require __DIR__ . '/../private/services/strategy_comparison.php';

acts_local_session();
header('Cache-Control: private, no-store');
if (($_SERVER['REQUEST_METHOD']??'GET')!=='GET') { header('Allow: GET'); http_response_code(405); exit('Read only.'); }
if (!isset($_SESSION['acts_user_id'])) { http_response_code(401); exit('Sign in first.'); }
try {
    $db=acts_app_db();
    $report=acts_paper_comparison($db,$_SESSION,$_GET);
    mysqli_close($db);
    if ($report===null) { http_response_code(403); exit('Access denied.'); }
} catch (InvalidArgumentException $e) {
    http_response_code(400); exit($e->getMessage());
} catch (LengthException $e) {
    http_response_code(422); exit($e->getMessage());
} catch (Throwable $e) { http_response_code(503); exit('Paper comparison unavailable.'); }

function acts_compare_html(mixed $v): string { return htmlspecialchars((string)$v,ENT_QUOTES | ENT_SUBSTITUTE,'UTF-8'); }
$f=$report['filters'];
?>
<!doctype html><html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>ACTS Paper Strategy Comparison</title>
<link rel="stylesheet" href="status.css"><link rel="stylesheet" href="paper-dashboard.css"><link rel="stylesheet" href="strategy-comparison.css">
</head>
<body><main class="paper-dashboard">
<header><p class="badge">FICTIONAL FILLS · HISTORICAL RESULTS</p><h1>Paper strategy comparison</h1>
<nav aria-label="Paper trading"><a href="paper-dashboard.php">Paper dashboard</a> <a href="strategies.php">Strategies</a></nav></header>
<p>Compare settled priced demo fills for the same pair. INR and USDT are never added or converted.</p>
<form class="report-filters" method="get">
<label>Quote currency <select name="quote">
<?php foreach (['ALL'=>'INR and USDT','INR'=>'INR','USDT'=>'USDT'] as $value=>$label): ?>
<option value="<?=acts_compare_html($value)?>" <?=$f['quote']===$value ? 'selected' : ''?>><?=acts_compare_html($label)?></option>
<?php endforeach; ?></select></label>
<label>From (UTC) <input type="date" name="from" required value="<?=acts_compare_html($f['from'])?>"></label>
<label>Through (UTC) <input type="date" name="to" required value="<?=acts_compare_html($f['to'])?>"></label>
<button>Compare results</button>
</form>
<p>Results belong to the strategy on each sell. Different versions may share inventory in the same paper wallet, so this is not an isolated backtest. Drawdown is the largest drop from a peak in cumulative realized P&amp;L during the selected dates; it excludes open positions.</p>
<?php if (!$report['groups']): ?><p>No priced fills in this range.</p><?php endif; ?>
<?php foreach ($report['groups'] as $pair=>$group): ?>
<section><h2><?=acts_compare_html($pair)?></h2>
<div class="compare-scroll" tabindex="0" aria-label="<?=acts_compare_html($pair)?> comparison">
<table>
<caption>Amounts in <?=acts_compare_html(reset($group)['quote'])?>; win rate is profitable sells / all sells.</caption>
<thead><tr><th scope="col">Strategy version</th><th scope="col">Buys / sells</th><th scope="col">Fees paid</th><th scope="col">Net realized P&amp;L</th><th scope="col">Win rate</th><th scope="col">Max realized drawdown</th></tr></thead>
<tbody>
<?php foreach ($group as $r): ?><tr>
<th scope="row"><?=acts_compare_html($r['title'])?><?php if ($r['version']!==null): ?> v<?=(int)$r['version']?><?php endif; ?> <small>#<?=$r['id']?></small></th>
<td><?=$r['buys']?> / <?=$r['sells']?></td>
<td><?=acts_compare_html(acts_demo_amount($r['fees']))?></td>
<td><?=acts_compare_html($r['sells']>0 ? acts_demo_amount($r['net']) : 'N/A')?></td>
<td><?=acts_compare_html(acts_paper_comparison_win_rate($r['wins'],$r['sells']))?></td>
<td><?=acts_compare_html($r['sells']>0 ? acts_demo_amount($r['drawdown']) : 'N/A')?></td>
</tr><?php endforeach; ?>
</tbody></table></div></section>
<?php endforeach; ?>
</main></body></html>
