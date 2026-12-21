<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='test'){exit(1);}
require __DIR__.'/../private/services/demo_chart.php';
function chart_demo_expect(bool $ok,string $m):void{if(!$ok)throw new RuntimeException($m);}
$now=1800000000000+30000;
foreach(['binance_testnet','bybit_demo'] as $provider){
    $sym='BTCUSDT';$bars=[];
    foreach([1800000000000-180000,1800000000000-60000,1800000000000] as $t){
        $bars[]=[$provider==='bybit_demo'?(string)$t:$t,'12','13','11','12.5','0.12345678',$provider==='binance_testnet'?$t+59999:'100.0'];
    }
    $reply=static fn(array $r):array=>['status'=>200,'body'=>json_encode($provider==='bybit_demo'?['retCode'=>0,'result'=>['category'=>'spot','symbol'=>$sym,'list'=>array_reverse($r)]]:$r,JSON_THROW_ON_ERROR)];
    $p=acts_demo_chart_parse($provider,$sym,'1m',$reply($bars),$now);
    chart_demo_expect($p!==null&&count($p['candles'])===2&&$p['gaps']===1&&$p['state']==='fresh'&&!$p['execution_allowed']&&!$p['live'],'Closed candles or gap rejected.');
    chart_demo_expect($p['candles'][0]['open_time_ms']===1800000000000-180000&&$p['candles'][0]['volume']==='0.123456780000000000','Order or precision mismatch.');
    chart_demo_expect(acts_demo_chart_parse($provider,$sym,'1m',$reply($bars),$now+360000)['state']==='stale','Stale result labelled fresh.');
    chart_demo_expect(acts_demo_chart_parse($provider,$sym,'1m',$reply([$bars[0],$bars[0]]),$now)===null,'Duplicate accepted.');
    $bad=$bars;$bad[0][2]='9';
    chart_demo_expect(acts_demo_chart_parse($provider,$sym,'1m',$reply($bad),$now)===null,'Invalid OHLC accepted.');
    chart_demo_expect(acts_demo_chart_parse($provider,$sym,'1m',['status'=>403,'body'=>'{}'],$now)===null,'HTTP failure accepted.');
    chart_demo_expect(acts_demo_chart_parse($provider,$sym,'2m',$reply($bars),$now)===null,'Unknown interval accepted.');
}
chart_demo_expect(acts_demo_public_candles_read('binance_testnet','BTCUSDT','1m',100)['status']===0,'Test must never fetch network.');
echo "PASS: both sandbox charts, exact OHLCV, closed candles only, gap and stale handling, invalid data rejected.\n";
