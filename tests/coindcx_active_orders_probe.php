<?php
declare(strict_types=1);
require __DIR__.'/../private/adapters/coindcx_active_orders_probe.php';
function active_expect(bool $ok,string $message):void{if(!$ok){throw new RuntimeException($message);}}
putenv('ACTS_ENV=test');putenv('ACTS_API_SETTINGS_SOURCE=env');putenv('ACTS_COINDCX_API_KEY=fake-demo-key');
putenv('ACTS_COINDCX_API_SECRET=fake-demo-secret');putenv('ACTS_ENABLE_COINDCX_ACTIVE_PROBE');
$now=1800000000000;
$fixture=static function(array $r):array{
    active_expect($r['url']==='https://api.coindcx.com/exchange/v1/orders/active_orders_count'&&
        $r['body']==='{"market":"BTCINR","statuses":["open","partially_filled"],"timestamp":1800000000000}'&&
        $r['headers'][2]==='X-AUTH-APIKEY: fake-demo-key'&&
        $r['headers'][3]==='X-AUTH-SIGNATURE: '.hash_hmac('sha256',$r['body'],'fake-demo-secret'),'Unexpected signed request.');
    return ['status'=>200,'body'=>'{"status":200,"count":2}'];
};
active_expect(acts_coindcx_active_orders_probe('BTCINR',$fixture,$now)['state']==='PROBE_DISABLED','Default enabled.');
putenv('ACTS_ENABLE_COINDCX_ACTIVE_PROBE=1');
$r=acts_coindcx_active_orders_probe('BTCINR',$fixture,$now);
active_expect($r===['state'=>'OPEN_ORDERS_REPORTED_REVIEW_REQUIRED','requested'=>true,'reported_count'=>2,
    'review_required'=>true,'execution_allowed'=>false,'retry_allowed'=>false],'Unexpected or unsafe result.');
$zero=acts_coindcx_active_orders_probe('ETHUSDT',static fn(array $r):array=>['status'=>200,'body'=>'{"status":200,"count":0}'],$now);
active_expect($zero['state']==='ZERO_REPORTED_REVIEW_REQUIRED'&&$zero['reported_count']===0&&$zero['review_required']&&
    !$zero['execution_allowed']&&!$zero['retry_allowed'],'Zero count granted permission.');
active_expect(!acts_coindcx_active_orders_probe('BTCINR',null,$now)['requested'],'Test attempted real transport.');
foreach(['BTCUSD','btcINR','B-BTC_USDT','https://x/USDT','INR'] as $bad){
    active_expect(!acts_coindcx_active_orders_probe($bad,$fixture,$now)['requested'],'Invalid market used transport.');
}
foreach(['{}','[]','{"status":200,"count":"0"}','{"status":200,"count":0.0}','{"status":200,"count":-1}',
    '{"status":500,"count":0}','{"count":0}','{"status":"200","count":0}','invalid'] as $bad){
    active_expect(acts_coindcx_active_classify(200,$bad)['reported_count']===null,'Invalid count accepted.');
}
foreach([401,403,429,500,0] as $http){
    active_expect(acts_coindcx_active_classify($http,'{"status":200,"count":0}')['reported_count']===null,'Failure interpreted as clear.');
}
putenv('ACTS_ENV=local');
active_expect(!acts_coindcx_active_orders_probe('BTCINR',$fixture,$now)['requested'],'Local fixture accepted.');
echo "PASS: fixed signed active-order count endpoint, unknown/zero require review, no execution or retry.\n";
