<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || getenv('ACTS_ENV')!=='test' || getenv('ACTS_DB_NAME')!=='acts_test') { exit(1); }
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/models/user.php';
require __DIR__ . '/../private/services/strategy.php';
require __DIR__ . '/../private/services/paper_dashboard.php';

function verify_account_risk(bool $ok,string $message): void
{
    if (!$ok) { fwrite(STDERR,$message.PHP_EOL); exit(1); }
}
$db=acts_app_db();
$ids=array_column(mysqli_fetch_all(mysqli_query($db,"SELECT id,email FROM app_user
    WHERE email IN ('b@example.invalid','c@example.invalid')"),MYSQLI_ASSOC),'id','email');
$b=(int)($ids['b@example.invalid']??0); $admin=(int)($ids['c@example.invalid']??0);
$d=UserNew($db,['email'=>'risk-fixture@example.invalid','display_name'=>'Risk demo fixture',
    'role'=>'user','password_hash'=>password_hash(bin2hex(random_bytes(20)),PASSWORD_BCRYPT)]);
$sb=['acts_user_id'=>$b]; $sd=['acts_user_id'=>$d];
$catalog=Strategies($db,[]);
$inr=0; $usdt=0;
foreach ($catalog as $strategy) {
    if ((int)$strategy['version']!==1) { continue; }
    if ($strategy['strategy_key']==='DEMO_PAPER') { $inr=(int)$strategy['id']; }
    if ($strategy['strategy_key']==='DEMO_PRICED_USDT') { $usdt=(int)$strategy['id']; }
}
verify_account_risk(min($b,$d,$admin,$inr,$usdt)>0 &&
    acts_strategy_action($db,$sb,'enable',$inr,'5000.00') &&
    acts_strategy_action($db,$sb,'enable',$usdt,'100.00') &&
    acts_strategy_action($db,$sd,'enable',$inr,'5000.00') &&
    RiskControlStat($db,1,$admin,0),'Missing account-risk fixtures.');
$pair1='I-ETH_INR'; $pair2='I-SOL_INR'; $pair3='I-ADA_INR'; $pairUsd='B-SOL_USDT';
$catalog=[];
foreach ([[$pair1,'ETH','INR'],[$pair2,'SOL','INR'],[$pair3,'ADA','INR'],[$pairUsd,'SOL','USDT']] as [$pair,$asset,$currency]) {
    $catalog[]=['pair'=>$pair,'status'=>'active','target_currency_short_name'=>$asset,'base_currency_short_name'=>$currency];
}
$now=1800000000000;
$quote=static fn(string $price):callable=>static fn(string $kind,array $q):array=>$kind==='markets'?$catalog:[
    ['time'=>$now-60000,'open'=>$price,'high'=>$price,'low'=>$price,'close'=>$price,'volume'=>'1']];
$base=$quote('10000000.00'); $low=$quote('9220000.00'); $usd=$quote('40000.00');
$key=static fn(int $v):string=>str_pad(dechex($v),32,'0',STR_PAD_LEFT);
$buy=static fn(array $s,string $pair,int $qty,int $k)=>acts_priced_paper_buy($db,$s,$inr,$pair,$qty,$key($k),$base,$now);

verify_account_risk(acts_paper_simulate($db,$sb,$inr,'buy',10,$key(700))['filled'] &&
    $buy($sb,$pair1,4,701)['filled'],'Fixed or priced INR buy failed.');
$r=acts_priced_paper_trade($db,$sb,$inr,$pair2,3,$key(702),'buy',$base,$now,reserve:true);
$id=(int)($r['id']??0);
verify_account_risk(($r['accepted']??false) &&
    acts_account_paper_risk($db,$b,'INR')['exposure']===710700 &&
    $buy($sb,$pair3,1,703)['reason']==='ACCOUNT_EXPOSURE_LIMIT',
    'Combined fixed, priced and reserved INR exposure did not cap the other pair.');
$indicators=acts_paper_risk_alerts(acts_account_paper_risk($db,$b,'INR'));
verify_account_risk($indicators['exposure']['state']==='near' && $indicators['exposure']['percent']==='94%' &&
    $indicators['exposure']['available']===39300 && $indicators['daily']['state']==='normal',
    'Dashboard warning did not reflect a genuine case with combined hold and exposure.');
verify_account_risk(acts_priced_paper_buy($db,$sb,$usdt,$pairUsd,1,$key(704),$usd,$now)['filled'] &&
    acts_account_paper_risk($db,$b,'USDT')['exposure']===401 &&
    acts_account_paper_risk($db,$b,'INR')['exposure']===710700,
    'INR caps leaked into the separate USDT scope.');
verify_account_risk(acts_priced_order_fill($db,$sb,$id,2,$key(705),$base,$now)['filled'] &&
    acts_account_paper_risk($db,$b,'INR')['exposure']===710700 &&
    acts_priced_order_cancel($db,$sb,$id) &&
    acts_account_paper_risk($db,$b,'INR')['exposure']===610600,'Partial settlement double-counted exposure or cancel did not release it.');

mysqli_execute_query($db,'UPDATE app_priced_wallet SET cash_minor=cash_minor+1 WHERE user=? AND pair=?',[$b,$pair1]);
verify_account_risk(acts_paper_risk_alerts(acts_account_paper_risk($db,$b,'INR'))===null &&
    $buy($sb,$pair3,1,706)['reason']==='ACCOUNT_RISK_UNVERIFIED',
    'Unverified balance in another INR pair did not fail closed.');
mysqli_execute_query($db,'UPDATE app_priced_wallet SET cash_minor=cash_minor-1 WHERE user=? AND pair=?',[$b,$pair1]);

verify_account_risk($buy($sd,$pair1,1,710)['filled'] && $buy($sd,$pair2,1,711)['filled'],
    'Independent loss fixtures could not buy.');
$sell=static fn(string $p,int $k)=>acts_priced_paper_trade($db,$sd,$inr,$p,1,$key($k),'sell',$low,$now);
verify_account_risk($sell($pair1,712)['filled'] && acts_account_paper_risk($db,$d,'INR')['daily_loss']===8193 &&
    $sell($pair2,713)['reason']==='ACCOUNT_DAILY_LOSS_LIMIT' && (int)PricedWallet($db,$d,$pair2)['lots']===1,
    'Combined UTC loss did not block a new sell below the per-pair loss cap.');
verify_account_risk(acts_account_paper_risk($db,$d,'USDT')['daily_loss']===0 &&
    acts_account_paper_risk($db,$b,'INR')['daily_loss']<8193 && RiskControlStat($db,0,$admin,1),
    'Daily limits crossed currency or account boundaries, or stop could not be restored.');
// Account loss history uses the UTC calendar, not the latest candle's timestamp.
// This fixture runs on the disposable CI schema only; move its own rows to a prior date.
$dates=acts_paper_period_bounds((string)mysqli_fetch_row(mysqli_query($db,'SELECT UTC_DATE()'))[0]);
$yesterday=(new DateTimeImmutable($dates['day'],new DateTimeZone('UTC')))->modify('-1 day')->format('Y-m-d');
$rules=['pair_exposure_minor'=>'5000.00','pair_daily_loss_minor'=>'10.00',
    'account_exposure_minor'=>'7500.00','account_daily_loss_minor'=>'10.00',
    'account_weekly_loss_minor'=>'12.00','account_monthly_loss_minor'=>'20.00','trade_risk_budget_minor'=>'5.00','min_reward_risk_hundredths'=>'1.00','max_drawdown_bps'=>'5.00',
    'stop_loss_bps'=>'2.00','take_profit_bps'=>'4.00'];
verify_account_risk(RiskControlStat($db,1,$admin,0),'Cannot enable fixture.');
$res=acts_priced_paper_trade($db,$sd,$inr,$pair3,1,$key(720),'buy',$base,$now,reserve:true);
verify_account_risk(($res['accepted']??false) && RiskControlStat($db,0,$admin,1),'Reserve or pause failed.');
mysqli_execute_query($db,'UPDATE app_priced_fill SET created=?,created_at=UNIX_TIMESTAMP(?) WHERE user=?',
    [$yesterday.' 12:00:00',$yesterday.' 12:00:00',$d]);
verify_account_risk(acts_paper_rule_save($db,$sd,'INR',$rules) && RiskControlStat($db,1,$admin,0),
    'Period settings could not be saved.');
$scope=acts_account_paper_risk($db,$d,'INR');
verify_account_risk($scope['daily_loss']===0 && $scope['weekly_cap']===1200 && $scope['monthly_cap']===2000 &&
    $scope['weekly_loss']===($yesterday>=$dates['week']?8193:0) &&
    $scope['monthly_loss']===($yesterday>=$dates['month']?8193:0),'History not grouped by UTC periods.');
if ($yesterday>=$dates['week'] || $yesterday>=$dates['month']) {
    $expected=$yesterday>=$dates['week']?'ACCOUNT_WEEKLY_LOSS_LIMIT':'ACCOUNT_MONTHLY_LOSS_LIMIT';
    verify_account_risk($buy($sd,$pair3,1,721)['reason']===$expected &&
        acts_priced_order_fill($db,$sd,(int)$res['id'],1,$key(722),$base,$now)['reason']===$expected &&
        acts_priced_paper_trade($db,$sd,$inr,$pair3,1,$key(723),'buy',$base,$now,reserve:true)['reason']===$expected,
        'Period caps did not block direct, reserved or settlement buys.');
    verify_account_risk(acts_priced_paper_trade($db,$sd,$inr,$pair2,1,$key(724),'sell',$base,$now)['filled'],
        'New period guards blocked a sell that passed existing checks.');
}
verify_account_risk(acts_account_paper_risk($db,$d,'USDT')['weekly_loss']===0 &&
    acts_account_paper_risk($db,$b,'INR')['weekly_cap']===45000 &&
    acts_priced_order_cancel($db,$sd,(int)$res['id']) && RiskControlStat($db,0,$admin,1),
    'Period risk leaked across currencies/owners or prevented reservation cancellation.');
mysqli_close($db);
echo "PASS: account exposure totals fixed INR, priced pairs and holds; UTC daily losses, reconciliation and quote isolation.\n";
