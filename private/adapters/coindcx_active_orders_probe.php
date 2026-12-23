<?php
declare(strict_types=1);
require_once __DIR__.'/../services/api_profile.php';

/* Fixed, signed per-market read of reported open/partially-filled order count.
   The count is advisory, not a complete account snapshot or execution permission. */
function acts_coindcx_active_market(string $market):bool
{
    return preg_match('/\A[A-Z0-9]{2,30}(?:INR|USDT)\z/',$market)===1;
}
function acts_coindcx_active_request(array $credentials,string $market,int $now):array
{
    if(!acts_api_valid('coindcx',$credentials)||!acts_coindcx_active_market($market)||$now<1){
        throw new InvalidArgumentException('Invalid local active-order probe input.');
    }
    $body=json_encode(['market'=>$market,'statuses'=>['open','partially_filled'],'timestamp'=>$now],JSON_THROW_ON_ERROR);
    return ['url'=>'https://api.coindcx.com/exchange/v1/orders/active_orders_count','body'=>$body,
        'headers'=>['Content-Type: application/json','Accept: application/json','X-AUTH-APIKEY: '.$credentials['key'],
            'X-AUTH-SIGNATURE: '.hash_hmac('sha256',$body,$credentials['secret'])]];
}
function acts_coindcx_active_classify(int $http,string $body):array
{
    $ret=static fn(string $state,?int $count=null):array=>['state'=>$state,'reported_count'=>$count];
    if(in_array($http,[401,403],true)){return $ret('ACCESS_REJECTED');}
    if($http===429){return $ret('RATE_LIMITED');}
    if($http===0){return $ret('CONNECTION_FAILED');}
    if($http!==200){return $ret('EXCHANGE_UNAVAILABLE');}
    if(strlen($body)>65536){return $ret('UNVERIFIED_RESPONSE');}
    try{$o=json_decode($body,false,8,JSON_THROW_ON_ERROR|JSON_BIGINT_AS_STRING);}
    catch(Throwable $e){return $ret('UNVERIFIED_RESPONSE');}
    if(!$o instanceof stdClass||($o->status??null)!==200||!is_int($o->count??null)||$o->count<0){
        return $ret('UNVERIFIED_RESPONSE');
    }
    return $ret($o->count===0?'ZERO_REPORTED_REVIEW_REQUIRED':'OPEN_ORDERS_REPORTED_REVIEW_REQUIRED',$o->count);
}
function acts_coindcx_active_orders_probe(string $market,?callable $fixture=null,?int $fixtureNow=null):array
{
    $result=static fn(string $state,bool $requested=false,?int $count=null):array=>['state'=>$state,
        'requested'=>$requested,'reported_count'=>$count,'review_required'=>true,'execution_allowed'=>false,'retry_allowed'=>false];
    if(!acts_coindcx_active_market($market)){return $result('INVALID_MARKET');}
    $env=getenv('ACTS_ENV');
    if(PHP_SAPI!=='cli'||!in_array($env,['local','test'],true)||getenv('ACTS_ENABLE_COINDCX_ACTIVE_PROBE')!=='1'||
        ($env==='test'&&$fixture===null)||($env!=='test'&&($fixture!==null||$fixtureNow!==null))){
        return $result('PROBE_DISABLED');
    }
    $credentials=acts_api_credentials('coindcx');
    if($credentials===null){return $result('KEY_MISSING_OR_INVALID');}
    try{$request=acts_coindcx_active_request($credentials,$market,$fixtureNow??(int)floor(microtime(true)*1000));}
    catch(Throwable $e){return $result('INVALID_REQUEST');}
    if($fixture!==null){
        try{$reply=$fixture($request);}catch(Throwable $e){return $result('CONNECTION_FAILED',true);}
        if(!is_array($reply)||!is_int($reply['status']??null)||!is_string($reply['body']??null)){
            return $result('UNVERIFIED_RESPONSE',true);
        }
        $match=acts_coindcx_active_classify($reply['status'],$reply['body']);
        return $result($match['state'],true,$match['reported_count']);
    }
    if(!extension_loaded('curl')){return $result('CURL_MISSING');}
    $h=curl_init($request['url']);if($h===false){return $result('CONNECTION_FAILED');}
    $body='';
    try{
        $ok=curl_setopt_array($h,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$request['body'],CURLOPT_HTTPHEADER=>$request['headers'],
            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION=>false,CURLOPT_NOPROXY=>'*',CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>12,
            CURLOPT_WRITEFUNCTION=>static function($h,string $chunk)use(&$body):int{
                if(strlen($body)+strlen($chunk)>65536){return 0;}
                $body.=$chunk;return strlen($chunk);
            }]);
        if(!$ok){return $result('CONNECTION_FAILED');}
        if(curl_exec($h)===false){return $result('CONNECTION_FAILED',true);}
        $match=acts_coindcx_active_classify((int)curl_getinfo($h,CURLINFO_RESPONSE_CODE),$body);
        return $result($match['state'],true,$match['reported_count']);
    }catch(Throwable $e){return $result('CONNECTION_FAILED',true);}
    finally{curl_close($h);}
}
