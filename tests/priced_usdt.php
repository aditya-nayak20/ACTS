<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || getenv('ACTS_ENV')!=='test' || getenv('ACTS_DB_NAME')!=='acts_test') { exit(1); }
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/strategy.php';
require __DIR__ . '/../private/services/priced_paper.php';

function verify_usdt(bool $ok,string $message): void
{
    if (!$ok) { fwrite(STDERR,$message.PHP_EOL); exit(1); }
}

$db=acts_app_db();
$ids=array_column(mysqli_fetch_all(mysqli_execute_query($db,"SELECT id,email FROM app_user WHERE email IN
    ('a@example.invalid','b@example.invalid','c@example.invalid')"),MYSQLI_ASSOC),'id','email');
$a=(int)($ids['a@example.invalid']??0); $b=(int)($ids['b@example.invalid']??0); $admin=(int)($ids['c@example.invalid']??0);
$rows=array_column(Strategies($db,['reviewer'=>true]),null,'strategy_key');
$inr=(int)($rows['DEMO_PAPER']['id']??0); $usdt=(int)($rows['DEMO_PRICED_USDT']['id']??0);
verify_usdt(min($a,$b,$admin,$inr,$usdt)>0 && (int)$rows['DEMO_PRICED_USDT']['status']===2 &&
    $rows['DEMO_PRICED_USDT']['quote_currency']==='USDT','Pending USDT seed missing.');
$inrPair='I-BTC_INR'; $usdtPair='B-BTC_USDT'; $now=1800000000000;
$catalog=[
    ['pair'=>$inrPair,'status'=>'active','target_currency_short_name'=>'BTC','base_currency_short_name'=>'INR'],
    ['pair'=>$usdtPair,'status'=>'active','target_currency_short_name'=>'BTC','base_currency_short_name'=>'USDT'],
];
$candle=['time'=>$now-60000,'open'=>'40000.00','high'=>'40000.00','low'=>'40000.00','close'=>'40000.00','volume'=>'1'];
$quote=static fn(string $kind,array $q):array=>$kind==='markets'?$catalog:[$candle];
$sa=['acts_user_id'=>$a]; $sb=['acts_user_id'=>$b]; $sc=['acts_user_id'=>$admin];
$key1=str_repeat('1',32); $key2=str_repeat('2',32);
$trade=static fn(array $who,int $strategy,string $pair,int $lots,string $key,string $side='buy'):array=>
    acts_priced_paper_trade($db,$who,$strategy,$pair,$lots,$key,$side,$quote,$now);
$oldInr=PricedWallet($db,$a,$inrPair);
verify_usdt($oldInr!==null && RiskControlStat($db,1,$admin,0),'INR fixture or resume missing.');
verify_usdt($trade($sa,$usdt,$usdtPair,2,$key1)['reason']==='STRATEGY_UNAPPROVED_OR_DISABLED',
    'Pending USDT strategy permitted settlement.');
verify_usdt(acts_strategy_action($db,$sc,'approve',$usdt),'Admin could not approve USDT strategy.');
verify_usdt($trade($sa,$usdt,$usdtPair,2,$key1)['reason']==='STRATEGY_UNAPPROVED_OR_DISABLED',
    'USDT settlement ran without user opt-in.');
verify_usdt(acts_strategy_action($db,$sa,'enable',$usdt,'12.00'),'USDT limit could not be set.');
verify_usdt($trade($sa,$inr,$usdtPair,2,$key1)['reason']==='STRATEGY_UNAPPROVED_OR_DISABLED' &&
    $trade($sa,$usdt,$inrPair,2,$key1)['reason']==='STRATEGY_UNAPPROVED_OR_DISABLED',
    'Wrong strategy currency permitted settlement.');
verify_usdt($trade($sb,$usdt,$usdtPair,2,$key1)['reason']==='STRATEGY_UNAPPROVED_OR_DISABLED',
    'Another user inherited USDT permissions.');
verify_usdt($trade($sa,$usdt,$usdtPair,4,$key1)['reason']==='ORDER_LIMIT' &&
    PricedWallet($db,$a,$usdtPair)===null,'USDT limit did not block or seeded a failed trade.');
$out=$trade($sa,$usdt,$usdtPair,2,$key1);
$w=PricedWallet($db,$a,$usdtPair);
verify_usdt($out['filled'] && $out['live']===false && (int)$w['cash_minor']===99199 && (int)$w['lots']===2,
    'USDT paper buy, opening cash or fee wrong.');
verify_usdt($trade($sa,$inr,$inrPair,2,$key1)['reason']==='REQUEST_KEY_CONFLICT','Cross-currency duplicate not blocked.');
verify_usdt($trade($sa,$usdt,$usdtPair,1,$key2,'sell')['filled'],'USDT paper sell did not settle.');
$w=PricedWallet($db,$a,$usdtPair);
verify_usdt((int)$w['cash_minor']===99598 && (int)$w['lots']===1 &&
    PricedWallet($db,$a,$inrPair)===$oldInr && PricedWallet($db,$b,$usdtPair)===null,'Currency/owner balances mixed.');
verify_usdt(RiskControlStat($db,0,$admin,1),'Simulation pause could not be restored.');
mysqli_close($db);
echo "PASS: INR and USDT wallet isolation, currency strategy approval, user limit, and USDT buy/sell fees.\n";
