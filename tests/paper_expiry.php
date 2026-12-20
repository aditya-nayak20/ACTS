<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || getenv('ACTS_ENV')!=='test' || getenv('ACTS_DB_NAME')!=='acts_test') { exit(1); }
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/strategy.php';
require __DIR__ . '/../private/services/paper_dashboard.php';

function verify_expiry(bool $ok,string $message): void
{
    if (!$ok) { fwrite(STDERR,$message.PHP_EOL); exit(1); }
}
$db=acts_app_db();
$ids=array_column(mysqli_fetch_all(mysqli_query($db,"SELECT id,email FROM app_user
    WHERE email IN ('a@example.invalid','b@example.invalid','c@example.invalid')"),MYSQLI_ASSOC),'id','email');
$a=(int)($ids['a@example.invalid']??0); $b=(int)($ids['b@example.invalid']??0); $admin=(int)($ids['c@example.invalid']??0);
$s=['acts_user_id'=>$a]; $other=['acts_user_id'=>$b];
$strategy=(int)(Strategies($db,[])[0]['id']??0);
verify_expiry(min($a,$b,$admin,$strategy)>0 && RiskControlStat($db,1,$admin,0),'Missing expiry fixtures.');
$pair='I-LTC_INR'; $now=1800000000000;
$markets=[['pair'=>$pair,'status'=>'active','target_currency_short_name'=>'LTC','base_currency_short_name'=>'INR']];
$bar=['time'=>$now-60000,'open'=>'40000.00','high'=>'40000.00','low'=>'40000.00','close'=>'40000.00','volume'=>'1'];
$quote=static fn(string $kind,array $query):array=>$kind==='markets'?$markets:[$bar];
$key=static fn(int $i):string=>str_pad(dechex($i),32,'0',STR_PAD_LEFT);
$reserve=static fn(int $lots,int $k,string $side,int $ttl):array=>
    acts_priced_paper_trade($db,$s,$strategy,$pair,$lots,$key($k),$side,$quote,$now,reserve:true,ttl:$ttl);
verify_expiry($reserve(4,801,'buy',5)['reason']==='INVALID_OR_UNAUTHORIZED','Invalid TTL accepted.');
$r=$reserve(4,801,'buy',15); $id=(int)($r['id']??0);
verify_expiry(($r['accepted']??false) && (int)PricedOrder($db,$a,$id)['ttl_minutes']===15 &&
    $reserve(4,801,'buy',60)['reason']==='REQUEST_KEY_CONFLICT','TTL not stored or replay accepted a different deadline.');
verify_expiry(acts_priced_order_fill($db,$s,$id,1,$key(802),$quote,$now)['filled'],'Partial demo fill failed.');
$wallet=PricedWallet($db,$a,$pair); $risk=acts_account_paper_risk($db,$a,'INR');
verify_expiry((int)acts_priced_order_holds($db,$a,$pair)['cash_held']===1203 && (int)$wallet['lots']===1,
    'Pre-expiry reservation or settled wallet wrong.');

mysqli_execute_query($db,'UPDATE app_priced_order SET created_at=UNIX_TIMESTAMP()-900 WHERE id=? AND user=?',[$id,$a]);
verify_expiry(acts_priced_order_fill($db,$s,$id,1,$key(803),$quote,$now)['reason']==='ORDER_EXPIRED' &&
    acts_priced_order_fill($db,$other,$id,1,$key(803),$quote,$now)['reason']==='ORDER_UNAVAILABLE' &&
    acts_priced_order_fill($db,$s,$id,1,$key(802),$quote,$now)['reason']==='ALREADY_SIMULATED',
    'Deadline or pre-existing fill replay behaved incorrectly.');
verify_expiry((int)acts_priced_order_holds($db,$a,$pair)['cash_held']===0 &&
    !in_array($id,array_map('intval',array_column(PricedOrders($db,['owner'=>$a,'open_only'=>true]),'id')),true) &&
    acts_account_paper_risk($db,$a,'INR')['exposure']===$risk['exposure']-1203 &&
    PricedWallet($db,$a,$pair)===$wallet,'Expiry did not release only the unfilled cash before the sweep.');

$sell=$reserve(1,804,'sell',240); $sellId=(int)($sell['id']??0);
verify_expiry(($sell['accepted']??false) && (int)acts_priced_order_holds($db,$a,$pair)['sell_lots']===1,'Sell hold missing.');
mysqli_execute_query($db,'UPDATE app_priced_order SET created_at=UNIX_TIMESTAMP()-14400 WHERE id=? AND user=?',[$sellId,$a]);
verify_expiry((int)acts_priced_order_holds($db,$a,$pair)['sell_lots']===0 &&
    acts_priced_paper_trade($db,$s,$strategy,$pair,1,$key(805),'sell',$quote,$now)['filled'],
    'An expired sell reservation still held its fictional lot.');

$future=$reserve(1,806,'buy',60); $futureId=(int)($future['id']??0);
verify_expiry(($future['accepted']??false) && RiskControlStat($db,0,$admin,1),'Could not set up an unaffected order and pause.');
$before=PricedWallet($db,$a,$pair); $fillCount=count(PricedFills($db,['owner'=>$a]));
$first=acts_priced_order_sweep($db); $second=acts_priced_order_sweep($db);
$closed=PricedOrder($db,$a,$id); $endSell=PricedOrder($db,$a,$sellId); $stillOpen=PricedOrder($db,$a,$futureId);
verify_expiry($first['expired']===2 && $second['expired']===0 && !$first['live'] &&
    (int)$closed['status']===6 && (int)$closed['expired_ms']>0 && (int)$closed['remaining_lots']===3 &&
    (int)$endSell['status']===6 && (int)$endSell['expired_ms']>0 &&
    (int)$stillOpen['status']===3 && $stillOpen['expired_ms']===null &&
    PricedWallet($db,$a,$pair)===$before && count(PricedFills($db,['owner'=>$a]))===$fillCount,
    'Expiry sweep was not idempotent, altered settled rows or touched an unexpired order.');
verify_expiry(acts_priced_order_cancel($db,$s,$futureId),'Cannot cancel the remaining fixture order.');
mysqli_close($db);
echo "PASS: paper expiry blocks late fills, excludes expired cash/lots before cleanup, and preserves settled history.\n";
