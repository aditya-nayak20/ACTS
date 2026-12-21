<?php
declare(strict_types=1);
require_once __DIR__.'/coindcx_spot_fixture.php';

// Public, fixed, credential-free HTTPS GET only. No order route or authentication.
function acts_spot_filter_catalog_read():array
{
    if(getenv('ACTS_ENV')!=='local'||!extension_loaded('curl')){return ['status'=>0,'body'=>''];}
    $h=curl_init('https://api.coindcx.com/exchange/v1/markets_details');$body='';
    if($h===false){return ['status'=>0,'body'=>''];}
    try{
        if(!curl_setopt_array($h,[CURLOPT_HTTPGET=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_CONNECTTIMEOUT_MS=>3000,CURLOPT_TIMEOUT_MS=>10000,
            CURLOPT_HTTPHEADER=>['Accept: application/json'],CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk)use(&$body):int{
                if(strlen($body)+strlen($chunk)>4194304){return 0;}$body.=$chunk;return strlen($chunk);
            }])||curl_exec($h)===false){return ['status'=>0,'body'=>''];}
        return ['status'=>(int)curl_getinfo($h,CURLINFO_RESPONSE_CODE),'body'=>$body];
    }catch(Throwable $e){return ['status'=>0,'body'=>''];}finally{curl_close($h);}
}
