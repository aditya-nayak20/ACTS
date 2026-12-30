<?php
declare(strict_types=1);
require_once __DIR__.'/demo_exchange.php';
function acts_demo_instrument_url(string $provider,string $symbol):?string
{
    if(!acts_demo_provider($provider)||!acts_demo_symbol($symbol)){return null;}
    return $provider==='binance_testnet'?'https://testnet.binance.vision/api/v3/exchangeInfo?'.http_build_query(['symbol'=>$symbol]):
        'https://api-demo.bybit.com/v5/market/instruments-info?'.http_build_query(['category'=>'spot','symbol'=>$symbol]);
}
// Credential-free fixed sandbox GET. No direct mainnet or trading endpoint.
function acts_demo_band_url(string $provider,string $symbol):?string
{
    if(!acts_demo_provider($provider)||!acts_demo_symbol($symbol)){return null;}
    return $provider==='binance_testnet'?'https://testnet.binance.vision/api/v3/referencePrice?'.http_build_query(['symbol'=>$symbol]):
        'https://api-demo.bybit.com/v5/market/price-limit?'.http_build_query(['category'=>'spot','symbol'=>$symbol]);
}
function acts_demo_exit_book_url(string $provider,string $symbol):?string
{
    if(!acts_demo_provider($provider)||!acts_demo_symbol($symbol)){return null;}
    return $provider==='binance_testnet'?'https://testnet.binance.vision/api/v3/ticker/bookTicker?'.http_build_query(['symbol'=>$symbol]):
        'https://api-demo.bybit.com/v5/market/orderbook?'.http_build_query(['category'=>'spot','symbol'=>$symbol,'limit'=>1]);
}
function acts_demo_instrument_read(string $provider,string $symbol,bool $band=false,bool $book=false):array
{
    if($band&&$book){return ['status'=>0,'body'=>''];}
    $url=$book?acts_demo_exit_book_url($provider,$symbol):($band?acts_demo_band_url($provider,$symbol):acts_demo_instrument_url($provider,$symbol));
    if(PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='local'||getenv('ACTS_ENABLE_DEMO_EXCHANGES')!=='1'||$url===null||!extension_loaded('curl')){return ['status'=>0,'body'=>''];}
    $h=curl_init($url);$body='';
    if($h===false){return ['status'=>0,'body'=>''];}
    try{
        if(!curl_setopt_array($h,[CURLOPT_HTTPGET=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_NOPROXY=>'*',CURLOPT_CONNECTTIMEOUT_MS=>3000,CURLOPT_TIMEOUT_MS=>8000,
            CURLOPT_WRITEFUNCTION=>static function($h,string $chunk)use(&$body):int{
                if(strlen($body)+strlen($chunk)>65536){return 0;}$body.=$chunk;return strlen($chunk);
            }])||curl_exec($h)===false){return ['status'=>0,'body'=>''];}
        return ['status'=>(int)curl_getinfo($h,CURLINFO_RESPONSE_CODE),'body'=>$body];
    }catch(Throwable $e){return ['status'=>0,'body'=>''];}finally{curl_close($h);}
}
