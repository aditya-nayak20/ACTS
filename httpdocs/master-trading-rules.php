<?php
declare(strict_types=1);
require __DIR__.'/../private/config/db.php';
require __DIR__.'/../private/services/local_session.php';
require __DIR__.'/../private/services/master_trading_rules.php';
require __DIR__.'/../private/services/master_market_analysis.php';
require __DIR__.'/../private/services/market_worker.php';
acts_local_session();
header('Cache-Control: private, no-store');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
if (($_SERVER['REQUEST_METHOD']??'GET')!=='GET') { header('Allow: GET'); http_response_code(405); exit('Read only.'); }
if (!isset($_SESSION['acts_user_id'])) { http_response_code(401); exit('Sign in first.'); }
$pair=$_GET['pair']??''; $interval=$_GET['interval']??'1m';
$period=$_GET['period']??'14'; $threshold=$_GET['trend_bps']??'50';
$analysis=null; $notice='';
try {
    $db=acts_app_db();
    try {
        if (!acts_can($db,$_SESSION,'admin.status.view') ||
            mysqli_fetch_assoc(mysqli_execute_query($db,"SELECT id FROM app_user WHERE id=? AND user=id AND role='admin' AND status=1",[$_SESSION['acts_user_id']]))===null) {
            http_response_code(403); exit('Access denied.');
        }
        $report=acts_master_rule_catalog();
        if (!isset($_GET['pair'])) { $saved=acts_market_saved_pairs($db,(int)$_SESSION['acts_user_id']); $pair=$saved[0]??''; }
        if (isset($_GET['analyze'])) {
            if (!is_string($pair)||!acts_market_pair_valid($pair)||!is_string($interval)||acts_history_interval($interval)===null||
                !is_string($period)||!preg_match('/\A[0-9]{1,2}\z/',$period)||(int)$period<2||(int)$period>50||
                !is_string($threshold)||!preg_match('/\A[0-9]{1,5}\z/',$threshold)||(int)$threshold<1||(int)$threshold>10000) {
                http_response_code(400); exit('Invalid analysis input.');
            }
            $snapshot=acts_chart_snapshot($db,$_SESSION,$pair,$interval);
            if ($snapshot===null) { http_response_code(403); exit('Access denied.'); }
            $analysis=acts_master_market_analysis($snapshot,(int)$period,(int)$threshold);
        }
    } finally { mysqli_close($db); }
} catch (Throwable $e) { http_response_code(503); exit('Rule register or market analysis unavailable.'); }
$esc=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$labels=['preview'=>'Read-only preview','foundation'=>'Existing foundation; more verification needed','pending'=>'Pending development','out_of_scope'=>'Not applicable to spot mode','manual_review'=>'Manual review only'];
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Master Trading Rules · ACTS</title><link rel="stylesheet" href="status.css"><link rel="stylesheet" href="paper-dashboard.css"></head>
<body><main class="paper-dashboard"><header><p class="badge">SPOT · PAPER / DEMO · LIVE OFF</p><h1>Master Trading Rules</h1><p>Capital Protection First · Risk Management Always ON · No Valid Signal = No Trade.</p><nav><a href="admin.php">Admin Status</a> · <a href="market-chart.php">Market Chart</a></nav></header>
<section><h2>150 rules / 13 categories</h2><p>This register tracks development coverage, not active trade permissions. Existing foundation does not mean an entire rule is enforced or a real account has been tested. It cannot alter risk settings, approve strategies or submit orders.</p><dl><?php foreach ($report['counts'] as $state=>$count): ?><dt><?=$esc($labels[$state])?></dt><dd><?=$count?></dd><?php endforeach; ?></dl></section>
<section><h2>Market analysis preview</h2><p>Uses only stored, closed CoinDCX candles. The period and threshold are temporary analysis inputs, not saved execution rules. ATR uses a simple average of true ranges, not Wilder smoothing. Prior range is descriptive, not a support/resistance prediction. Bollinger bands use two population standard deviations; VWAP is a rolling typical-candle-price estimate, not tick-level session VWAP. MACD uses EMA 12/26 and signal 9; choose at least 33 periods (34 closed candles) for availability.</p>
<form method="get"><label>Pair <input name="pair" value="<?=$esc(is_string($pair)?$pair:'')?>" maxlength="48" required></label>
<label>Interval <select name="interval"><?php foreach (['1m','15m','1h','1d'] as $tf): ?><option<?=$interval===$tf?' selected':''?>><?=$esc($tf)?></option><?php endforeach; ?></select></label>
<label>Periods <input name="period" type="number" min="2" max="50" value="<?=$esc(is_string($period)?$period:'14')?>"></label>
<label>Trend tolerance (basis points) <input name="trend_bps" type="number" min="1" max="10000" value="<?=$esc(is_string($threshold)?$threshold:'50')?>"></label>
<button name="analyze" value="1" type="submit">Analyze saved candles</button></form>
<?php if ($analysis!==null): ?><p role="status"><?=$esc($analysis['state'])?> · <?=$esc($analysis['reason'])?></p>
<?php if ($analysis['metrics']!==null): ?><dl><?php foreach ($analysis['metrics'] as $key=>$value): ?><dt><?=$esc(str_replace('_',' ',$key))?></dt><dd><?=$value===null?'Unavailable':$esc($value)?></dd><?php endforeach; ?></dl><?php endif; ?>
<p>No execution is allowed by this preview.</p><?php endif; ?></section>
<?php foreach ($report['groups'] as $group): ?><section><h2><?=$group['id']?>. <?=$esc($group['title'])?></h2>
<ol start="<?=$group['rules'][0]['id']?>"><?php foreach ($group['rules'] as $rule): ?><li><strong><?=$esc($rule['title'])?></strong><br><?=$esc($labels[$rule['state']])?><?php if ($rule['evidence']!==''): ?> · <code><?=$esc($rule['evidence'])?></code><?php endif; ?></li><?php endforeach; ?></ol></section><?php endforeach; ?>
</main></body></html>
