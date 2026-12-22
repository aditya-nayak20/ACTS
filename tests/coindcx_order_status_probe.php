<?php
declare(strict_types=1);
require __DIR__.'/../private/adapters/coindcx_order_status_probe.php';
function status_expect(bool $ok,string $message):void{if(!$ok){throw new RuntimeException($message);}}
putenv('ACTS_ENV=test');putenv('ACTS_API_SETTINGS_SOURCE=env');putenv('ACTS_COINDCX_API_KEY=fake-demo-key');
putenv('ACTS_COINDCX_API_SECRET=fake-demo-secret');putenv('ACTS_ENABLE_COINDCX_STATUS_PROBE');
$time=1800000000000;$id='815052513';$market='USDTINR';$side='sell';
$row=['id'=>$id,'market'=>$market,'side'=>$side,'order_type'=>'limit_order','status'=>'open',
    'created_at'=>$time-2000,'updated_at'=>$time-1000,'total_quantity'=>1,'remaining_quantity'=>1];
$fixture=static function(array $r)use($row,$time):array{
    status_expect($r['url']==='https://api.coindcx.com/exchange/v1/orders/status'&&
        $r['body']==='{"id":815052513,"timestamp":1800000000000}'&&
        $r['headers'][2]==='X-AUTH-APIKEY: fake-demo-key'&&
        $r['headers'][3]==='X-AUTH-SIGNATURE: '.hash_hmac('sha256',$r['body'],'fake-demo-secret'),'Unexpected signed request.');
    return ['status'=>200,'body'=>json_encode($row,JSON_THROW_ON_ERROR)];
};
status_expect(acts_coindcx_order_status_probe($id,$market,$side,$fixture,$time)['state']==='PROBE_DISABLED','Default enabled.');
putenv('ACTS_ENABLE_COINDCX_STATUS_PROBE=1');
$r=acts_coindcx_order_status_probe($id,$market,$side,$fixture,$time);
status_expect($r===['state'=>'STATUS_REPORTED_REVIEW_REQUIRED','requested'=>true,'reported_status'=>'open',
    'review_required'=>true,'execution_allowed'=>false,'retry_allowed'=>false],'Unsafe or unredacted response.');
status_expect(acts_coindcx_order_status_probe($id,$market,$side)['state']==='PROBE_DISABLED','Test used network.');
foreach(['-1','0','000123','1e3','uuid-1','1234567890123456789'] as $bad){
    status_expect(!acts_coindcx_order_status_probe($bad,$market,$side,$fixture,$time)['requested'],'Invalid numeric ID used transport.');
}
foreach([['id'=>'815052514'],['market'=>'BTCUSDT'],['side'=>'buy'],['order_type'=>'market_order'],
    ['status'=>'unknown'],['created_at'=>$time+1],['updated_at'=>$time+61000],['updated_at'=>'1800000000000']] as $change){
    $result=acts_coindcx_status_classify(200,json_encode(array_replace($row,$change),JSON_THROW_ON_ERROR),$id,$market,$side,$time);
    status_expect($result['reported_status']===null,'Contradictory status evidence was accepted.');
}
foreach(['filled','partially_filled','cancelled','partially_cancelled','rejected','init'] as $status){
    $r=acts_coindcx_order_status_probe($id,$market,$side,static fn(array $request):array=>['status'=>200,
        'body'=>json_encode(array_replace($row,['status'=>$status]),JSON_THROW_ON_ERROR)],$time);
    status_expect($r['reported_status']===$status&&$r['review_required']&&!$r['execution_allowed']&&!$r['retry_allowed'],'Status cleared review.');
}
foreach([401,403,404,429,500,0] as $http){
    status_expect(acts_coindcx_status_classify($http,json_encode($row),$id,$market,$side,$time)['reported_status']===null,'HTTP failure interpreted as order evidence.');
}
foreach(['[]','{}','not-json'] as $body){
    status_expect(acts_coindcx_status_classify(200,$body,$id,$market,$side,$time)['reported_status']===null,'Invalid JSON accepted.');
}
putenv('ACTS_ENV=local');
status_expect(!acts_coindcx_order_status_probe($id,$market,$side,$fixture,$time)['requested'],'Local fixture accepted.');
echo "PASS: signed fixed CoinDCX status endpoint, identity matching, redacted status, no order actions.\n";
