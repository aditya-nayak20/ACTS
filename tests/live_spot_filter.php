<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='test'){exit(1);}
require __DIR__.'/../private/services/live_spot_filter.php';
function filter_expect(bool $ok,string $m):void{if(!$ok)throw new RuntimeException($m);}
$row=['pair'=>'I-BTC_INR','symbol'=>'BTCINR','coindcx_name'=>'BTCINR','ecode'=>'I','status'=>'active',
 'base_currency_short_name'=>'INR','target_currency_short_name'=>'BTC','base_currency_precision'=>2,'target_currency_precision'=>3,
 'min_quantity'=>0.001,'max_quantity'=>0.2,'min_price'=>1,'max_price'=>10000000,'min_notional'=>100,'step'=>0.002,'order_types'=>['limit_order']];
$reply=static fn(array $rows):array=>['status'=>200,'body'=>json_encode($rows,JSON_THROW_ON_ERROR)];
$f=$reply([$row]);
$r=acts_live_spot_filter_preview('I-BTC_INR','0.004','100000.25',$f);
filter_expect($r['filter_match']&&!$r['execution_allowed']&&!$r['live']&&$r['filters']['step']==='0.002','Verified fixture rejected or executable.');
foreach([
 ['0.0009','100000','QUANTITY_RANGE'],['0.201','100000','QUANTITY_RANGE'],['0.004','10000001','PRICE_RANGE'],
 ['0.0021','100000','DECIMAL_PRECISION'],['0.004','100000.001','DECIMAL_PRECISION'],['0.003','100000','QUANTITY_INCREMENT'],
 ['0.002','10000','MINIMUM_NOTIONAL'],['0','10000','INVALID_INPUT']
] as [$q,$p,$reason]){
 $r=acts_live_spot_filter_preview('I-BTC_INR',$q,$p,$f);
 filter_expect($r['reason']===$reason&&!$r['filter_match']&&!$r['execution_allowed'],'Failed '.$reason);
}
foreach([
 $reply([$row,$row]),$reply([array_replace($row,['status'=>'inactive'])]),$reply([array_replace($row,['step'=>0])]),
 $reply([array_replace($row,['symbol'=>'ETHINR'])]),$reply([array_replace($row,['order_types'=>['market_order']])]),
 ['status'=>403,'body'=>'{}'],['status'=>200,'body'=>str_replace('"step":0.002','"step":0.002,"step":0.003',$f['body'])]
] as $invalid){filter_expect(acts_live_spot_filter_preview('I-BTC_INR','0.004','100000',$invalid)['reason']==='PUBLIC_FILTERS_UNVERIFIED','Unverified metadata accepted.');}
filter_expect(acts_live_spot_mod('999999999999999999999999','3')==='0'&&acts_live_spot_mod('999999999999999999999998','3')==='2','Large exact remainder failed.');
filter_expect(acts_spot_filter_catalog_read()['status']===0,'Fixture must not make network requests.');
echo "PASS: public exchange filters, exact quantity increments, no rounding or execution, ambiguity and outage blocked.\n";
