<?php
declare(strict_types=1);
require_once __DIR__.'/demo_exchange.php';
require_once __DIR__.'/../services/candle_history.php';

function acts_demo_market_read(string $provider,string $symbol): array
{
    if (PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='local'||getenv('ACTS_ENABLE_DEMO_EXCHANGES')!=='1') {return ['status'=>0,'body'=>''];}
    return acts_demo_public_candles_read($provider,$symbol,'1m',5);
}

// Public GET only. Never uses an API key or order endpoint.
function acts_demo_public_candles_read(string $provider,string $symbol,string $interval,int $limit): array
{
    $bybit=['1m'=>'1','15m'=>'15','1h'=>'60','1d'=>'D'];
    if (getenv('ACTS_ENV')!=='local'||!acts_demo_provider($provider)||!acts_demo_symbol($symbol)||
        !isset($bybit[$interval])||$limit<1||$limit>100||!extension_loaded('curl')) {return ['status'=>0,'body'=>''];}
    $url=$provider==='binance_testnet'?'https://testnet.binance.vision/api/v3/klines?'.http_build_query(['symbol'=>$symbol,'interval'=>$interval,'limit'=>$limit]):
        'https://api-demo.bybit.com/v5/market/kline?'.http_build_query(['category'=>'spot','symbol'=>$symbol,'interval'=>$bybit[$interval],'limit'=>$limit]);
    $h=curl_init($url);$body='';
    if ($h===false) { return ['status'=>0,'body'=>'']; }
    try {
        if (!curl_setopt_array($h,[CURLOPT_HTTPGET=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_NOPROXY=>'*',CURLOPT_CONNECTTIMEOUT_MS=>3000,CURLOPT_TIMEOUT_MS=>8000,
            CURLOPT_WRITEFUNCTION=>static function($h,string $chunk)use(&$body):int{
                if(strlen($body)+strlen($chunk)>65536){return 0;}$body.=$chunk;return strlen($chunk);
            }])||curl_exec($h)===false) { return ['status'=>0,'body'=>'']; }
        return ['status'=>(int)curl_getinfo($h,CURLINFO_RESPONSE_CODE),'body'=>$body];
    } catch (Throwable $e) { return ['status'=>0,'body'=>'']; } finally { curl_close($h); }
}
function acts_demo_market_candles(string $provider,string $symbol,array $reply,int $now): ?array
{
    if (!acts_demo_provider($provider)||!acts_demo_symbol($symbol)||($reply['status']??null)!==200||
        !is_string($reply['body']??null)||strlen($reply['body'])>65536) { return null; }
    try{$data=json_decode($reply['body'],true,16,JSON_THROW_ON_ERROR|JSON_BIGINT_AS_STRING);}catch(Throwable $e){return null;}
    if ($provider==='bybit_demo') {
        if (($data['retCode']??null)!==0||($data['result']['category']??null)!=='spot'||($data['result']['symbol']??null)!==$symbol) { return null; }
        $data=$data['result']['list']??null;
    }
    if (!is_array($data)||!array_is_list($data)||count($data)>5) { return null; }
    $bars=[];$seen=[];
    foreach ($data as $r) {
        if (!is_array($r)||!array_is_list($r)||count($r)<7) { return null; }
        $t=$r[0];if (is_string($t)&&preg_match('/\A[0-9]{13}\z/',$t)) { $t=(int)$t; }
        if (!is_int($t)||$t<1000000000000||$t>$now||$t%60000!==0||isset($seen[$t])||
            ($provider==='binance_testnet'&&(int)$r[6]!==$t+59999)) { return null; }
        $seen[$t]=true;
        $bar=['open_time_ms'=>$t,'open'=>$r[1],'high'=>$r[2],'low'=>$r[3],'close'=>$r[4],'volume'=>$r[5]];
        if ($t+60000>$now) { continue; }
        if (acts_history_bar('B-'.substr($symbol,0,-4).'_USDT','1m',$bar,$now)===null||
            !is_string($bar['close'])||acts_live_contract_quantity($bar['close'])===null) { return null; }
        $bars[$t]=$bar;
    }
    krsort($bars,SORT_NUMERIC);$closed=array_slice(array_values($bars),0,3);
    if(count($closed)!==3||$closed[0]['open_time_ms']-$closed[1]['open_time_ms']!==60000||
        $closed[1]['open_time_ms']-$closed[2]['open_time_ms']!==60000||$now-$closed[0]['open_time_ms']-60000>120000) { return null; }
    return ['data_state'=>'fresh','closed_candles'=>$closed];
}
