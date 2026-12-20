<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || getenv('ACTS_ENV')!=='test' || getenv('ACTS_DB_NAME')!=='acts_test') { exit(1); }
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/strategy.php';
require __DIR__ . '/../private/services/priced_paper.php';

function verify_reserved(bool $ok,string $message): void
{
    if (!$ok) { fwrite(STDERR,$message.PHP_EOL); exit(1); }
}
$db=acts_app_db();
$ids=array_column(mysqli_fetch_all(mysqli_execute_query($db,"SELECT id,email FROM app_user WHERE email IN
    ('a@example.invalid','b@example.invalid','c@example.invalid')"),MYSQLI_ASSOC),'id','email');
$a=(int)($ids['a@example.invalid']??0); $b=(int)($ids['b@example.invalid']??0); $admin=(int)($ids['c@example.invalid']??0);
$s=array_column(Strategies($db,[]),null,'strategy_key');
$inr=(int)($s['DEMO_PAPER']['id']??0); $usdt=(int)($s['DEMO_PRICED_USDT']['id']??0);
$sa=['acts_user_id'=>$a]; $sb=['acts_user_id'=>$b];
$pair='I-BTC_INR'; $pairUsdt='B-BTC_USDT'; $now=1800000000000;
$markets=[
    ['pair'=>$pair,'status'=>'active','target_currency_short_name'=>'BTC','base_currency_short_name'=>'INR'],
    ['pair'=>$pairUsdt,'status'=>'active','target_currency_short_name'=>'BTC','base_currency_short_name'=>'USDT']
];
$quote=static function (string $price,int $time) use ($markets): callable {
    return static fn(string $kind,array $q):array=>$kind==='markets'?$markets:[
        ['time'=>$time,'open'=>$price,'high'=>$price,'low'=>$price,'close'=>$price,'volume'=>'1']];
};
$fresh=$quote('40000.00',$now-60000); $higher=$quote('42000.00',$now-60000); $stale=$quote('40000.00',$now-240000);
$key=static fn(int $n):string=>str_pad(dechex($n),32,'0',STR_PAD_LEFT);
$reserve=static fn(int $strategy,string $p,int $n,int $k,string $side):array=>
    acts_priced_paper_trade($db,$sa,$strategy,$p,$n,$key($k),$side,$fresh,$now,reserve:true);
$fill=static fn(int $id,int $n,int $k,?callable $priced=null):array=>
    acts_priced_order_fill($db,$sa,$id,$n,$key($k),$priced??$fresh,$now);
$before=PricedWallet($db,$a,$pair); $other=PricedWallet($db,$a,$pairUsdt);
verify_reserved(min($a,$b,$admin,$inr,$usdt)>0 && $before!==null && $other!==null &&
    RiskControlStat($db,1,$admin,0),'Missing wallets or could not resume.');
$new=$reserve($inr,$pair,4,31,'buy');
$id=(int)($new['id']??0);
verify_reserved(($new['accepted']??false) && !$new['filled'] && !$new['live'] &&
    PricedWallet($db,$a,$pair)===$before && (int)acts_priced_order_holds($db,$a,$pair)['cash_held']===1604,
    'Reserve changed settled cash or held the wrong amount.');
verify_reserved($reserve($inr,$pair,4,31,'buy')['reason']==='ALREADY_RESERVED' &&
    $reserve($inr,$pair,3,31,'buy')['reason']==='REQUEST_KEY_CONFLICT','Reserve request replay unsafe.');
verify_reserved(!acts_priced_order_cancel($db,$sb,$id) &&
    acts_priced_order_fill($db,$sb,$id,1,$key(32),$fresh,$now)['reason']==='ORDER_UNAVAILABLE','Order leaked across users.');
verify_reserved($fill($id,5,32)['reason']==='ORDER_NOT_OPEN_OR_QUANTITY_EXCEEDED' &&
    $fill($id,1,32,$higher)['reason']==='OUTSIDE_RESERVED_PRICE' &&
    $fill($id,1,32,$stale)['reason']==='MARKET_UNVERIFIED','Overfill, bad price or stale quote accepted.');
verify_reserved($fill($id,1,32)['filled'] && $fill($id,1,32)['reason']==='ALREADY_SIMULATED',
    'Partial fill failed or repeat had a second effect.');
$after=PricedWallet($db,$a,$pair);
verify_reserved((int)$after['cash_minor']===(int)$before['cash_minor']-401 &&
    (int)$after['lots']===(int)$before['lots']+1 &&
    (int)PricedOrder($db,$a,$id)['remaining_lots']===3 &&
    (int)acts_priced_order_holds($db,$a,$pair)['cash_held']===1203,'Partial wallet or outstanding hold incorrect.');
verify_reserved(RiskControlStat($db,0,$admin,1) && $fill($id,1,33)['reason']==='STOPPED_OR_UNAUTHORIZED',
    'Emergency Stop failed to block partial settlement.');
verify_reserved(acts_priced_order_cancel($db,$sa,$id) && acts_priced_order_cancel($db,$sa,$id) &&
    (int)PricedOrder($db,$a,$id)['status']===6 &&
    (int)acts_priced_order_holds($db,$a,$pair)['cash_held']===0 &&
    PricedWallet($db,$a,$pair)===$after,'Cancel skipped the release, rewrote history or was not repeat-safe.');
verify_reserved(RiskControlStat($db,1,$admin,0) &&
    $fill($id,1,33)['reason']==='ORDER_NOT_OPEN_OR_QUANTITY_EXCEEDED','Cancelled order filled.');
$sell=$reserve($inr,$pair,(int)$after['lots'],34,'sell'); $sellId=(int)($sell['id']??0);
verify_reserved(($sell['accepted']??false) && (int)acts_priced_order_holds($db,$a,$pair)['sell_lots']===(int)$after['lots'] &&
    acts_priced_paper_trade($db,$sa,$inr,$pair,1,$key(35),'sell',$fresh,$now)['reason']==='INSUFFICIENT_PAPER_HOLDINGS',
    'Instant sell was able to consume reserved lots.');
verify_reserved($fill($sellId,1,36)['filled'] && acts_priced_order_cancel($db,$sa,$sellId) &&
    acts_priced_paper_trade($db,$sa,$inr,$pair,1,$key(35),'sell',$fresh,$now)['filled'],
    'Partial sell or release of remaining lots failed.');
verify_reserved(PricedWallet($db,$a,$pairUsdt)===$other,'INR orders changed USDT wallet.');
$u=$reserve($usdt,$pairUsdt,2,37,'buy'); $uid=(int)($u['id']??0);
verify_reserved(($u['accepted']??false) && $fill($uid,1,38)['filled'] && $fill($uid,1,39)['filled'] &&
    (int)PricedOrder($db,$a,$uid)['status']===4 && !acts_priced_order_cancel($db,$sa,$uid) &&
    (int)acts_priced_order_holds($db,$a,$pairUsdt)['cash_held']===0,'USDT full settlement or final release wrong.');
verify_reserved(RiskControlStat($db,0,$admin,1),'Cannot restore pause.');
mysqli_close($db);
echo "PASS: paper partial fills, reserved cash and lots, price bounds, owner-only cancel, emergency stop, retry and release.\n";
