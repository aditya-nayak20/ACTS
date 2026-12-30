<?php
declare(strict_types=1);
require __DIR__.'/../private/services/paper_equity_monitor.php';
require __DIR__.'/../private/config/db.php';
require_once __DIR__.'/../private/models/user.php';
require __DIR__.'/../private/services/strategy.php';
function dd_expect(bool $ok,string $message): void { if (!$ok) { throw new RuntimeException($message); } }
$now=1800000000000;
$set=str_repeat('a',64);
$row=static fn(int $t,int $v,string $s='aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'):array=>['bucket_ms'=>$t,'equity_minor'=>$v,'wallet_set'=>$s,'wallet_count'=>1];
$r=acts_paper_sampled_drawdown([$row($now+180000,11000),$row($now+120000,9000),$row($now+60000,12000),$row($now,10000)],1000);
dd_expect($r['samples']===4&&$r['current_bps']===834&&$r['max_bps']===2500&&$r['limit_reached']===false&&
    $r['execution_allowed']===false&&$r['live']===false,'Drawdown calculations wrong.');
$r=acts_paper_sampled_drawdown([$row($now+60000,8000),$row($now,10000)],1000);
dd_expect($r['max_bps']===2000&&$r['limit_reached']===true,'Drawdown threshold not reported.');
$r=acts_paper_sampled_drawdown([$row($now+60000,8000,str_repeat('b',64)),$row($now,10000)],1000);
dd_expect($r['state']==='INSUFFICIENT_EVIDENCE'&&$r['samples']===1&&$r['max_bps']===null,'Different wallet populations compared.');
dd_expect(acts_paper_sampled_drawdown([$row($now,0),$row($now,10000)],1000)['state']==='INSUFFICIENT_EVIDENCE'&&
    acts_paper_equity_value(100,2,10000000000)===300&&acts_paper_equity_value(100,1,0)===null&&
    acts_paper_equity_value(100,10000000,PHP_INT_MAX)===null,'Invalid or overflowing snapshot accepted.');
dd_expect(acts_paper_equity_price('100000.000000000000000000')===100000000000 &&
    acts_paper_equity_price('0.000001000000000000')===1 &&
    acts_paper_equity_price('0.000000100000000000')===null &&
    acts_paper_equity_price('0.000000000000000000')===null &&
    acts_paper_equity_price('10.123456000000000001')===null,
    'Stored decimal scale must be normalized losslessly, not rounded.');
dd_expect(acts_paper_equity_monitor_quotes([['pair'=>'I-DDTEST_INR'],['pair'=>'B-BTC_USDT']],false)===['INR','USDT']&&
    acts_paper_equity_monitor_quotes([],true)===['INR']&&acts_paper_equity_monitor_quotes([],false)===[]&&
    acts_paper_equity_monitor_quotes([['pair'=>'INVALID']],true)===null&&
    acts_paper_equity_monitor_quotes([['pair'=>'I-DDTEST_INR'],['pair'=>'I-DDTEST_INR']],false)===null&&
    acts_paper_equity_monitor_quotes(array_fill(0,51,['pair'=>'I-DDTEST_INR']),false)===null,
    'Monitor quote discovery must be wallet-backed, bounded and duplicate-safe.');
if (($argv[1]??'')!=='--db') { echo "PASS: sampled drawdown, arithmetic, wallet population and threshold preview.\n";exit; }
if (PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='test'||getenv('ACTS_DB_NAME')!=='acts_test') { exit(1); }
$db=acts_app_db();
$owner=UserNew($db,['email'=>'drawdown-fixture@example.invalid','display_name'=>'Paper drawdown fixture','role'=>'user',
    'password_hash'=>password_hash(bin2hex(random_bytes(20)),PASSWORD_BCRYPT)]);
$admin=(int)mysqli_fetch_row(mysqli_query($db,"SELECT id FROM app_user WHERE email='c@example.invalid'"))[0];
$session=['acts_user_id'=>$owner];$strategy=0;
foreach (Strategies($db,[]) as $s) { if ($s['strategy_key']==='DEMO_PAPER'&&(int)$s['version']===1) { $strategy=(int)$s['id']; } }
dd_expect($owner>0&&$strategy>0&&acts_strategy_action($db,$session,'enable',$strategy,'100.00')&&acts_paper_open_wallet($db,$session),'Drawdown fixture setup failed.');
dd_expect(acts_paper_capture_equity($db,$session,'INR',$now)['state']==='CAPTURED'&&
    acts_paper_capture_equity($db,$session,'INR',$now+1000)['state']==='ALREADY_CAPTURED'&&
    acts_paper_capture_equity($db,$session,'USDT',$now)['state']==='REVIEW_REQUIRED'&&
    acts_paper_capture_equity($db,[],'INR',$now)['state']==='DENIED','Snapshot auth, dedup or quote isolation failed.');
dd_expect(RiskControlStat($db,1,$admin,0)&&acts_paper_simulate($db,$session,$strategy,'buy',1,bin2hex(random_bytes(16)))['filled'],
    'Fixed paper buy failed.');
dd_expect(acts_paper_capture_equity($db,$session,'INR',$now+60000)['state']==='CAPTURED','Second capture failed.');
$monitor=acts_paper_equity_monitor($db,$owner,$now+60000);
dd_expect($monitor['state']==='RECORDED'&&count($monitor['quotes'])===1&&$monitor['quotes'][0]['quote']==='INR'&&
    $monitor['quotes'][0]['capture']==='ALREADY_CAPTURED'&&$monitor['quotes'][0]['current_bps']===1&&
    $monitor['live']===false&&$monitor['execution_allowed']===false&&
    acts_paper_equity_monitor($db,PHP_INT_MAX,$now+60000)['state']==='DENIED'&&
    count(PaperEquitySnapshots($db,$owner,'INR'))===2&&PaperEquitySnapshots($db,$owner,'USDT')===[],
    'Owner monitor, deduplication, and quote isolation failed.');
$report=acts_paper_sampled_drawdown(PaperEquitySnapshots($db,$owner,'INR'),1000);
dd_expect($report['samples']===2&&$report['current_bps']===1&&$report['max_bps']===1,'Fixed fee drawdown missing.');
// A newly funded priced wallet changes the comparison population.
$pair='I-DDTEST_INR';$price='100000.00';$at=$now+120000;
$fixture=static fn(string $kind,array $q):array=>$kind==='markets'?
    [['pair'=>$pair,'status'=>'active','target_currency_short_name'=>'DDTEST','base_currency_short_name'=>'INR']]:
    [['time'=>$at-60000,'open'=>$price,'high'=>$price,'low'=>$price,'close'=>$price,'volume'=>'1']];
dd_expect(acts_priced_paper_buy($db,$session,$strategy,$pair,1,bin2hex(random_bytes(16)),$fixture,$at)['filled'],'Priced paper fixture failed.');
dd_expect(acts_paper_capture_equity($db,$session,'INR',$at)['state']==='REVIEW_REQUIRED'&&
    count(PaperEquitySnapshots($db,$owner,'INR'))===2,'Missing candle created unverified equity.');
$bar=acts_history_bar($pair,'1m',['open_time_ms'=>$at-60000,'open'=>$price,'high'=>$price,'low'=>$price,'close'=>$price,'volume'=>'1'],$at);
dd_expect(acts_paper_equity_monitor($db,$owner,$at)['state']==='REVIEW_REQUIRED'&&
    count(PaperEquitySnapshots($db,$owner,'INR'))===2,'Missing candle monitor must not record zero or authorize a trade.');
dd_expect($bar!==null&&CandleHistoryNew($db,$bar)&&
    ($new=acts_paper_equity_monitor($db,$owner,$at))['state']==='REVIEW_REQUIRED'&&$new['quotes'][0]['capture']==='CAPTURED',
    'Verified priced equity not stored.');
$rows=PaperEquitySnapshots($db,$owner,'INR');
dd_expect(count($rows)===3&&acts_paper_sampled_drawdown($rows,1000)['samples']===1&&
    acts_paper_capture_equity($db,$session,'INR',$at+60000)['state']==='REVIEW_REQUIRED',
    'New cash injection compared against old population or stale candle used.');
dd_expect(RiskControlStat($db,0,$admin,1),'Could not restore paper pause.');
mysqli_close($db);
echo "PASS: DB equity snapshots, authorization, dedup, fixed fee and stale/unknown price refusal.\n";
