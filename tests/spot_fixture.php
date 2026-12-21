<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='test'||getenv('ACTS_DB_NAME')!=='acts_test') { exit(1); }
require __DIR__.'/../private/config/db.php';
require __DIR__.'/../private/services/spot_fixture_recovery.php';
function spot_expect(bool $ok,string $m): void { if (!$ok) { throw new RuntimeException($m); } }
$intent=['client_order_id'=>'acts-'.str_repeat('a',32),'market'=>'BTCUSDT','side'=>'buy','total_quantity'=>'1.25000000','price_per_unit'=>'100.00'];
$stamp=1800000000000;
$request=acts_spot_fixture_request('create',$intent,$stamp);
$expected='{"side":"buy","order_type":"limit_order","market":"BTCUSDT","price_per_unit":100.00,"total_quantity":1.25000000,"timestamp":1800000000000,"client_order_id":"'.$intent['client_order_id'].'"}';
spot_expect($request['method']==='POST'&&$request['path']==='/exchange/v1/orders/create'&&$request['body']===$expected&&
    $request['headers']['X-AUTH-APIKEY']==='fixture-key-not-real'&&$request['headers']['X-AUTH-SIGNATURE']==='f54ed5e7d444538e946d2903a158ee99fef841951245dc8cd31dd97b23ceaeb6'&&
    !$request['transport_allowed']&&!$request['execution_allowed'],'Synthetic request shape or signature changed.');
$status=acts_spot_fixture_request('status',$intent,$stamp);
spot_expect($status['path']==='/exchange/v1/orders/status'&&json_decode($status['body'],true)===['client_order_id'=>$intent['client_order_id'],'timestamp'=>$stamp],
    'Status fixture must use recorded client ID.');
foreach (['cancel','arbitrary'] as $operation) {
    $blocked=false;try { acts_spot_fixture_request($operation,$intent,$stamp); } catch (InvalidArgumentException $e) { $blocked=true; }
    spot_expect($blocked,'Unknown operation accepted.');
}
putenv('ACTS_ENV=local');$blocked=false;
try { acts_spot_fixture_request('create',$intent,$stamp); } catch (RuntimeException $e) { $blocked=true; }
spot_expect($blocked,'Fixture signing worked in local mode.');putenv('ACTS_ENV=test');
$open='{"id":"987654321098765432109876543210","client_order_id":"'.$intent['client_order_id'].'","market":"BTCUSDT","side":"buy",
    "order_type":"limit_order","status":"open","total_quantity":1.25e0,"remaining_quantity":1.2500,"price_per_unit":1e2,"updated_at":1800000000000}';
$o=acts_spot_fixture_observation('status',$intent,200,$open);
spot_expect($o!==null&&$o['id']==='987654321098765432109876543210'&&$o['total_quantity']==='1.25'&&$o['price_per_unit']==='100','Numeric lexemes not preserved.');
spot_expect(acts_spot_fixture_observation('create',$intent,201,'{"orders":['.$open.']}')===$o,'Create response envelope not supported.');
foreach ([str_replace('"status":"open"','"status":"rejected","status":"open"',$open),
    str_replace('"status":"open"','"status":"rejected","statu\u0073":"open"',$open),
    str_replace('"remaining_quantity":1.2500','"remaining_quantity":1.250000001',$open),
    str_replace('"market":"BTCUSDT"','"market":"ETHUSDT"',$open),
    str_replace('"price_per_unit":1e2','"price_per_unit":1e100',$open),
    str_replace('"id":"987654321098765432109876543210"','"id":"not-numeric"',$open),
    str_replace('"updated_at":1800000000000','"updated_at":1.8e12',$open)] as $bad) {
    spot_expect(acts_spot_fixture_observation('status',$intent,200,$bad)===null,'Ambiguous or invalid payload accepted.');
}
spot_expect(acts_spot_fixture_observation('create',$intent,200,'{"orders":['.$open.','.$open.']}')===null&&
    acts_spot_fixture_observation('status',$intent,429,$open)===null&&acts_spot_fixture_observation('status',$intent,0,'')===null,
    'Multiple order, timeout or rate limit assumed known.');
spot_expect(acts_spot_decimal('1.25e-2')==='0.0125'&&acts_spot_decimal('7.007e-9')===null&&acts_spot_decimal('1e100')===null,'Decimal exponent normalization incorrect.');
$db=acts_app_db();
$owner=(int)(mysqli_fetch_row(mysqli_query($db,"SELECT id FROM app_user WHERE email='a@example.invalid'"))[0]??0);
$staged=acts_live_journal_stage($db,$owner,$intent);
$unknown=acts_spot_fixture_recover($db,$owner,$intent['client_order_id'],'create',503,'{"message":"unavailable"}');
spot_expect($unknown['state']==='REVIEW_REQUIRED'&&!$unknown['retry_allowed']&&!$unknown['execution_allowed'],'Unknown request authorized execution/retry.');
$recovered=acts_spot_fixture_recover($db,$owner,$intent['client_order_id'],'status',200,$open);
spot_expect($recovered['state']==='EXCHANGE_OPEN'&&$recovered['revision']===2&&count(LiveOrderEvents($db,$owner,$staged['id']))===3,
    'Status fixture did not recover durable order history.');
$duplicate=acts_spot_fixture_recover($db,$owner,$intent['client_order_id'],'status',200,$open);
spot_expect($duplicate===$recovered,'Repeat observation created extra event.');
mysqli_close($db);
echo "PASS: fixture signatures, exact response normalization, duplicate/timeout safety and durable recovery; no transport.\n";
