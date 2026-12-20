<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || getenv('ACTS_ENV')!=='test' || getenv('ACTS_DB_NAME')!=='acts_test') { exit(1); }
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/strategy.php';
require __DIR__ . '/../private/services/paper_dashboard.php';

function verify_dash(bool $ok,string $message): void
{
    if (!$ok) { fwrite(STDERR,$message.PHP_EOL); exit(1); }
}
$db=acts_app_db();
$ids=array_column(mysqli_fetch_all(mysqli_execute_query($db,"SELECT id,email FROM app_user WHERE email IN
    ('a@example.invalid','b@example.invalid','c@example.invalid')"),MYSQLI_ASSOC),'id','email');
$a=(int)($ids['a@example.invalid']??0); $b=(int)($ids['b@example.invalid']??0); $admin=(int)($ids['c@example.invalid']??0);
$sa=['acts_user_id'=>$a]; $sb=['acts_user_id'=>$b]; $sc=['acts_user_id'=>$admin];
$s=array_column(Strategies($db,[]),null,'strategy_key');
$inr=(int)($s['DEMO_PAPER']['id']??0); $usdt=(int)($s['DEMO_PRICED_USDT']['id']??0);
verify_dash(min($a,$b,$admin,$inr,$usdt)>0 && RiskControlStat($db,1,$admin,0),'Missing dashboard fixtures.');
$pair='I-ETH_INR'; $other='B-ETH_USDT'; $now=1800000000000;
$catalog=[
    ['pair'=>$pair,'status'=>'active','target_currency_short_name'=>'ETH','base_currency_short_name'=>'INR'],
    ['pair'=>$other,'status'=>'active','target_currency_short_name'=>'ETH','base_currency_short_name'=>'USDT'],
];
$source=static fn(string $price):callable=>static fn(string $kind,array $q):array=>$kind==='markets'?$catalog:[
    ['time'=>$now-60000,'open'=>$price,'high'=>$price,'low'=>$price,'close'=>$price,'volume'=>'1']];
$four=$source('40000.00'); $five=$source('50000.00');
$key=static fn(int $n):string=>str_pad(dechex($n),32,'0',STR_PAD_LEFT);
$order=acts_priced_paper_trade($db,$sa,$inr,$pair,3,$key(501),'buy',$four,$now,reserve:true);
$id=(int)($order['id']??0);
verify_dash(($order['accepted']??false) &&
    acts_priced_order_fill($db,$sa,$id,1,$key(502),$four,$now)['filled'] &&
    acts_priced_paper_trade($db,$sa,$inr,$pair,1,$key(503),'sell',$five,$now)['filled'] &&
    acts_priced_paper_buy($db,$sa,$usdt,$other,1,$key(504),$four,$now)['filled'],'Unable to create dashboard fills.');
$before=[PricedWallet($db,$a,$pair),PricedWallet($db,$a,$other),PricedOrder($db,$a,$id)];
$dash=acts_paper_dashboard($db,$sa);
$inrWallet=array_column($dash['groups']['INR'],null,'pair')[$pair];
$usdtWallet=array_column($dash['groups']['USDT'],null,'pair')[$other];
verify_dash($dash['live']===false && $dash['paper_open'] && !$dash['review'] &&
    $inrWallet['cash']===1000098 && $inrWallet['cash_held']===802 &&
    $inrWallet['available_cash']===999296 && $inrWallet['open_orders']===1 &&
    $inrWallet['fees']===2 && $inrWallet['pnl']===98 && $inrWallet['available_lots']===0,
    'INR cash, reservations, fees or realized P&L do not match settlement.');
verify_dash($usdtWallet['cash']===99599 && $usdtWallet['available_lots']===1 &&
    $usdtWallet['fees']===1 && $usdtWallet['pnl']===0 && $usdtWallet['open_orders']===0,
    'USDT did not remain separate or open positions changed P&L.');
verify_dash(in_array($id,array_map('intval',array_column($dash['orders'],'id')),true) &&
    count($dash['fills'])>0 &&
    [PricedWallet($db,$a,$pair),PricedWallet($db,$a,$other),PricedOrder($db,$a,$id)]===$before,
    'Dashboard hid the open order or changed state.');
foreach ([$sb,$sc] as $viewer) {
    $onlyOwn=acts_paper_dashboard($db,$viewer);
    verify_dash($onlyOwn!==null && $onlyOwn['groups']===['INR'=>[],'USDT'=>[]] &&
        $onlyOwn['orders']===[] && $onlyOwn['fills']===[],'Viewer obtained another user’s demo data.');
}
verify_dash(acts_paper_dashboard($db,[])===null,'Unauthenticated dashboard call admitted.');

mysqli_execute_query($db,'UPDATE app_priced_wallet SET cash_minor=cash_minor+1 WHERE user=? AND pair=?',[$a,$pair]);
$bad=acts_paper_dashboard($db,$sa);
$wallet=array_column($bad['groups']['INR'],null,'pair')[$pair];
verify_dash($bad['review'] && !$wallet['verified'] && $wallet['available_cash']===null && $wallet['pnl']===null,
    'Dashboard exposed misleading totals for a mismatched wallet.');
mysqli_execute_query($db,'UPDATE app_priced_wallet SET cash_minor=cash_minor-1 WHERE user=? AND pair=?',[$a,$pair]);
verify_dash(acts_priced_order_cancel($db,$sa,$id) && RiskControlStat($db,0,$admin,1),'Could not restore demo control.');
mysqli_close($db);
echo "PASS: paper dashboard isolates owners/currencies; balances, holds, fees and realized P&L match; no writes.\n";
