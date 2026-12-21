<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='test'||getenv('ACTS_DB_NAME')!=='acts_test') { exit(1); }
require __DIR__.'/../private/config/db.php';
require __DIR__.'/../private/services/market_chart.php';
function chart_expect(bool $ok,string $message): void { if (!$ok) { throw new RuntimeException($message); } }
$db=acts_app_db();
$uid=(int)(mysqli_fetch_row(mysqli_query($db,"SELECT id FROM app_user WHERE email='a@example.invalid'"))[0]??0);
$session=['acts_user_id'=>$uid];$now=1800000000000;$pair='I-HISTORY_INR';
chart_expect(acts_chart_snapshot($db,[],$pair,'1m',$now)===null,'Anonymous chart returned data.');
$s=acts_chart_snapshot($db,$session,$pair,'1m',$now);
chart_expect($s!==null&&$s['state']==='fresh'&&count($s['candles'])===2&&
    $s['candles'][0]['open_time_ms']===$now-120000&&$s['candles'][1]['open_time_ms']===$now-60000&&
    $s['candles'][1]['open']==='10.123456789012345678'&&$s['gaps']===0&&
    $s['execution_allowed']===false&&$s['live']===false,'Chart precision, ordering or safety wrong.');
chart_expect(acts_chart_snapshot($db,$session,$pair,'1m',$now+180001)['state']==='stale','Stale chart marked current.');
chart_expect(acts_chart_snapshot($db,$session,'B-CHART_USDT','1m',$now)['state']==='missing','Missing data not detected.');
chart_expect(acts_chart_snapshot($db,$session,$pair,'1h',$now)['interval']==='1h','Interval selection not respected.');
$invalid=false; try { acts_chart_snapshot($db,$session,$pair,'2m',$now); } catch (InvalidArgumentException $e) { $invalid=true; }
chart_expect($invalid,'Unknown timeframe accepted.');
mysqli_close($db);
echo "PASS: chart snapshot authorization, exact prices, chronological order, missing/stale and timeframe.\n";
