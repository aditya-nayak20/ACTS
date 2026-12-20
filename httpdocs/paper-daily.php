<?php
declare(strict_types=1);
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/local_session.php';
require __DIR__ . '/../private/services/paper_daily.php';

acts_local_session();
header('Cache-Control: private, no-store');
if (($_SERVER['REQUEST_METHOD']??'GET')!=='GET') { header('Allow: GET'); http_response_code(405); exit('Read only.'); }
if (!isset($_SESSION['acts_user_id'])) { http_response_code(401); exit('Sign in first.'); }
try {
    $db=acts_app_db();
    try { $report=acts_paper_daily($db,$_SESSION,$_GET['date']??null); }
    finally { mysqli_close($db); }
    if ($report===null) { http_response_code(403); exit('Access denied.'); }
} catch (InvalidArgumentException|LengthException $e) { http_response_code(422); exit('Choose a valid UTC day or use a shorter report.'); }
catch (Throwable $e) { http_response_code(503); exit('Daily summary unavailable.'); }
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Daily Paper Activity · ACTS</title><link rel="stylesheet" href="status.css"><link rel="stylesheet" href="paper-dashboard.css"></head>
<body><main class="paper-dashboard"><header><p class="badge">DEMO · READ ONLY</p><h1>Daily Paper Activity</h1>
<nav><a href="paper-dashboard.php">Back to Paper dashboard</a></nav></header>
<form method="get" class="report-filters"><label>UTC date <input type="date" name="date" value="<?=$report['date']?>" max="<?=gmdate('Y-m-d')?>" required></label><button>Show day</button></form>
<p>Priced paper fills and recorded automatic decisions only. The fixed-price demo is separate. Decisions with a fill are not added to the fill count again. Realized P&amp;L is settled sales after costs; open holdings are not valued.</p>
<div class="wallet-grid">
<?php foreach ($report['groups'] as $currency=>$g): ?>
<article class="wallet"><h2><?=$currency?></h2><dl>
<dt>Priced demo fills</dt><dd><?=$g['fills']?></dd>
<dt>Manual fills</dt><dd><?=$g['manual']?></dd>
<dt>Reserved fills</dt><dd><?=$g['reserved']?></dd>
<dt>Automatic fills</dt><dd><?=$g['automatic']?></dd>
<dt>Fees paid</dt><dd><?=acts_demo_amount($g['fees_minor'])?></dd>
<dt>Realized net P&amp;L</dt><dd><?=acts_demo_amount($g['realized_minor'])?></dd>
<dt>Recorded NO TRADE</dt><dd><?=$g['no_trade']?></dd>
<dt>Recorded no signal</dt><dd><?=$g['no_signal']?></dd>
<dt>Recorded fill decisions</dt><dd><?=$g['decision_fill']?></dd>
</dl></article>
<?php endforeach; ?>
</div></main></body></html>
