<?php
declare(strict_types=1);
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/local_session.php';
require __DIR__ . '/../private/services/strategy_comparison.php';
require __DIR__ . '/../private/services/paper_attributed_pnl.php';

acts_local_session();
header('Cache-Control: private, no-store');
if (($_SERVER['REQUEST_METHOD']??'GET')!=='GET') { header('Allow: GET'); http_response_code(405); exit('Read only.'); }
if (!isset($_SESSION['acts_user_id'])) { http_response_code(401); exit('Sign in first.'); }
try {
    $db=acts_app_db();
    $report=acts_paper_comparison($db,$_SESSION,$_GET);
    $pair=$_GET['pair']??'';$strategy=filter_var($_GET['strategy']??0,FILTER_VALIDATE_INT);
    if(!is_string($pair)||!is_int($strategy)){throw new InvalidArgumentException('Invalid pair/strategy.');}
    $attributed=$report===null?null:acts_paper_attributed_report($db,$_SESSION,$report['filters'],$pair,$strategy);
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
<label>Verified attribution pair <select name="pair"><option value="">All</option><?php foreach($attributed['pairs'] as $p):?><option value="<?=acts_compare_html($p)?>" <?=$p===$pair?'selected':''?>><?=acts_compare_html($p)?></option><?php endforeach;?></select></label>
<label>Closing strategy <select name="strategy"><option value="0">All</option><?php foreach($attributed['strategies'] as $sid):?><option value="<?=$sid?>" <?=$sid===$strategy?'selected':''?>>#<?=$sid?></option><?php endforeach;?></select></label>
<button>Compare results</button>
</form>
<h2>Reconciled, attributable simulated results</h2>
<p>Only homogeneous entry inventory closed by the same strategy, full saved wallet history verified, exact allocated buy cost and sell fees. Mixed or cross-strategy inventory excluded until flat. No inferred P&amp;L or real-trading claim.</p>
<?php if(!$attributed['complete']):?><p>Full ledger beyond bounded review. No partial attribution totals.</p><?php else:foreach($attributed['groups'] as $p=>$g):?>
<section><h3><?=acts_compare_html($p)?> · <?=acts_compare_html($g['state'])?></h3>
<?php if($g['state']==='RECONCILED_ATTRIBUTION_ONLY'):?><p><?=$g['checked_fills']?> full-history fills checked · <?=$g['excluded_sells']?> selected-period sells excluded · <?=count($g['groups'])?> attributable strategy versions</p>
<?php foreach($g['groups'] as $v):?><p><?=acts_compare_html($v['title'])?> v<?=$v['version']?> · <?=$v['closed_lots']?> closed lots · allocated cost <?=acts_compare_html(acts_demo_amount($v['released_cost_minor']))?> · sell fees <?=acts_compare_html(acts_demo_amount($v['sell_fee_minor']))?> · realized simulated P&amp;L <strong><?=acts_compare_html(acts_demo_amount($v['realized_minor']))?></strong></p><?php endforeach;?>
<?php else:?><p>Review required; no attributed total shown.</p><?php endif;?></section>
<?php endforeach; endif;?>
<h2>Historical sell-label comparison (not verified strategy attribution)</h2>
<p>The filters for pair and strategy above apply to reconciled attribution only. Results belong to the strategy on each sell. Different versions may share inventory in the same paper wallet, so this is not an isolated backtest. Drawdown is the largest drop from a peak in cumulative realized P&amp;L during the selected dates; it excludes open positions.</p>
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
