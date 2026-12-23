<?php
declare(strict_types=1);
require __DIR__.'/../private/adapters/coindcx_trade_history_probe.php';
function history_expect(bool $ok,string $message):void{if(!$ok){throw new RuntimeException($message);}}
putenv('ACTS_ENV=test');putenv('ACTS_API_SETTINGS_SOURCE=env');putenv('ACTS_COINDCX_API_KEY=fake-demo-key');
putenv('ACTS_COINDCX_API_SECRET=fake-demo-secret');putenv('ACTS_ENABLE_COINDCX_HISTORY_PROBE');
$now=1800000000000;$from=$now-60000;$to=$now-1000;$id='284195365';$market='USDTINR';$side='buy';
$row=['id'=>252949810,'order_id'=>$id,'side'=>$side,'fee_amount'=>2.9469615,'ecode'=>'I','quantity'=>4.97,
    'price'=>100.5,'symbol'=>$market,'timestamp'=>$from+1000];
$body=json_encode([$row,array_replace($row,['id'=>252949811,'order_id'=>'284195366'])],JSON_THROW_ON_ERROR);
$fixture=static function(array $r)use($body):array{
    history_expect($r['url']==='https://api.coindcx.com/exchange/v1/orders/trade_history'&&
        $r['body']==='{"limit":500,"timestamp":1800000000000,"sort":"asc","from_timestamp":1799999940000,"to_timestamp":1799999999000,"symbol":"USDTINR"}'&&
        $r['headers'][2]==='X-AUTH-APIKEY: fake-demo-key'&&$r['headers'][3]==='X-AUTH-SIGNATURE: '.hash_hmac('sha256',$r['body'],'fake-demo-secret'),
        'Unexpected request or signature.');
    return ['status'=>200,'body'=>$body];
};
history_expect(acts_coindcx_trade_history_probe($id,$market,$side,$from,$to,$fixture,$now)['state']==='PROBE_DISABLED','Enabled by default.');
putenv('ACTS_ENABLE_COINDCX_HISTORY_PROBE=1');
$r=acts_coindcx_trade_history_probe($id,$market,$side,$from,$to,$fixture,$now);
history_expect($r===['state'=>'MATCHING_ROWS_REVIEW_REQUIRED','requested'=>true,'matching_rows'=>1,'review_required'=>true,
    'reconciliation_verified'=>false,'execution_allowed'=>false,'retry_allowed'=>false],'Unexpected or private result.');
history_expect(!acts_coindcx_trade_history_probe($id,$market,$side,$from,$to,null,$now)['requested'],'Test used network.');
foreach([[$from,$from],[$from,$now+1],[$now-604800001,$now]] as [$a,$b]){
    history_expect(acts_coindcx_trade_history_probe($id,$market,$side,$a,$b,$fixture,$now)['state']==='INVALID_HISTORY_SCOPE','Invalid scope accepted.');
}
foreach([['id'=>0],['order_id'=>'x'],['symbol'=>'BTCINR'],['side'=>'sell'],['timestamp'=>$from-1],['quantity'=>0],
    ['price'=>'bad'],['fee_amount'=>-1],['fee_amount'=>null]] as $change){
    $r=acts_coindcx_history_classify(200,json_encode([array_replace($row,$change)]),$id,$market,$side,$from,$to,$now);
    history_expect($r['matching_rows']===null,'Invalid or contradictory row accepted.');
}
history_expect(acts_coindcx_history_classify(200,json_encode([$row,$row]),$id,$market,$side,$from,$to,$now)['state']==='UNVERIFIED_RESPONSE','Duplicate trade accepted.');
history_expect(acts_coindcx_history_classify(200,'[]',$id,$market,$side,$from,$to,$now)['state']==='NO_MATCHING_EVIDENCE_REVIEW_REQUIRED','Empty treated as final.');
$many=[];for($i=1;$i<=500;$i++){$many[]=array_replace($row,['id'=>$i]);}
history_expect(acts_coindcx_history_classify(200,json_encode($many),$id,$market,$side,$from,$to,$now)['state']==='PAGE_LIMIT_REVIEW_REQUIRED','Full page treated complete.');
foreach([401,403,429,500,0] as $http){history_expect(acts_coindcx_history_classify($http,$body,$id,$market,$side,$from,$to,$now)['matching_rows']===null,'Error treated evidence.');}
putenv('ACTS_ENV=local');
history_expect(!acts_coindcx_trade_history_probe($id,$market,$side,$from,$to,$fixture,$now)['requested'],'Local fixture accepted.');
echo "PASS: scoped read-only trade history, duplicate and malformed evidence rejected, no reconciliation or execution.\n";
