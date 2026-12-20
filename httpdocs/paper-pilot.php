<?php
declare(strict_types=1);
require __DIR__.'/../private/config/db.php';
require __DIR__.'/../private/services/local_session.php';
require __DIR__.'/../private/services/paper_pilot_report.php';
acts_local_session();
header('Cache-Control: private, no-store');
if (!isset($_SESSION['acts_user_id'])) { http_response_code(401); exit('Sign in first.'); }
if (($_SERVER['REQUEST_METHOD']??'GET')!=='GET') { header('Allow: GET'); http_response_code(405); exit('Read only.'); }
try {
    $db=acts_app_db();
    try { $report=acts_paper_pilot_report($db,$_SESSION,$_GET['from']??null,$_GET['to']??null); }
    finally { mysqli_close($db); }
    if ($report===null) { http_response_code(403); exit('Administrator access required.'); }
} catch (InvalidArgumentException $e) { http_response_code(422); exit('Choose 1 to 15 complete past UTC days.'); }
catch (Throwable $e) { http_response_code(503); exit('Pilot report unavailable.'); }
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Paper Pilot · ACTS</title><link rel="stylesheet" href="status.css"><link rel="stylesheet" href="paper-dashboard.css"></head>
<body><main class="paper-dashboard"><p class="badge">PAPER ONLY · READ ONLY</p><h1>Paper Pilot Evidence</h1>
<p>Choose up to 15 full past UTC days. Repeated paper cycles in the same recorded minute count once. Sync-only runs never count as completed paper checks. A completed check does not imply a fill or a profitable trade.</p>
<form method="get" class="report-filters"><label>From <input type="date" name="from" required value="<?=$report['days'][0]['date']?>"></label>
<label>To <input type="date" name="to" required value="<?=$report['days'][count($report['days'])-1]['date']?>"></label><button>Show report</button></form>
<p>Days with all 1,440 recorded paper-check minutes and no incomplete/unresolved cycles: <?=$report['complete_day_count']?></p>
<div class="wallet-grid"><?php foreach ($report['days'] as $day): ?><article class="wallet"><h2><?=$day['date']?></h2><dl>
<dt>Observed minutes</dt><dd><?=$day['observed_minutes']?></dd><dt>Completed paper minutes</dt><dd><?=$day['paper_completed_minutes']?></dd>
<dt>Missing paper minutes</dt><dd><?=$day['missing_paper_minutes']?></dd><dt>Incomplete paper cycles</dt><dd><?=$day['paper_incomplete']?></dd>
<dt>Sync-only runs</dt><dd><?=$day['sync_cycles']?></dd><dt>Unresolved runs</dt><dd><?=$day['unresolved']?></dd>
</dl></article><?php endforeach; ?></div>
<p>This is recorded activity, not independently verified uptime, risk performance, or authorization to trade real money. Live trading remains OFF.</p>
<p><a href="admin.php">Admin Status</a></p></main></body></html>
