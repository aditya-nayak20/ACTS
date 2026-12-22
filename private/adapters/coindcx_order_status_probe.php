<?php
declare(strict_types=1);
require_once __DIR__.'/../services/api_profile.php';

/* Explicit local read of a pre-existing spot limit order. Not an order gateway. */
function acts_coindcx_status_identity(string $id,string $market,string $side):bool
{
    return preg_match('/\A[1-9][0-9]{0,17}\z/',$id)===1&&
        preg_match('/\A[A-Z0-9]{2,30}(?:INR|USDT)\z/',$market)===1&&in_array($side,['buy','sell'],true);
}
function acts_coindcx_status_request(array $credentials,string $id,string $market,string $side,int $now):array
{
    if(!acts_api_valid('coindcx',$credentials)||!acts_coindcx_status_identity($id,$market,$side)||$now<1){
        throw new InvalidArgumentException('Invalid local probe input.');
    }
    $body=json_encode(['id'=>(int)$id,'timestamp'=>$now],JSON_THROW_ON_ERROR);
    return ['url'=>'https://api.coindcx.com/exchange/v1/orders/status','body'=>$body,
        'headers'=>['Content-Type: application/json','Accept: application/json',
            'X-AUTH-APIKEY: '.$credentials['key'],'X-AUTH-SIGNATURE: '.hash_hmac('sha256',$body,$credentials['secret'])]];
}
/* A reported status is not proof of quantity, fills, fees, ledger reconciliation
   or safe retry. No raw response or sensitive order fields are returned. */
function acts_coindcx_status_classify(int $http,string $body,string $id,string $market,string $side,int $now):array
{
    $fail=static fn(string $state):array=>['state'=>$state,'reported_status'=>null];
    if(!acts_coindcx_status_identity($id,$market,$side)||$now<1){return $fail('INVALID_ORDER_IDENTITY');}
    if(in_array($http,[401,403],true)){return $fail('ACCESS_REJECTED');}
    if($http===404){return $fail('ORDER_NOT_VERIFIED');}
    if($http===429){return $fail('RATE_LIMITED');}
    if($http===0){return $fail('CONNECTION_FAILED');}
    if($http!==200){return $fail('EXCHANGE_UNAVAILABLE');}
    if(strlen($body)>1048576){return $fail('UNVERIFIED_RESPONSE');}
    try{$o=json_decode($body,false,16,JSON_THROW_ON_ERROR|JSON_BIGINT_AS_STRING);}
    catch(Throwable $e){return $fail('UNVERIFIED_RESPONSE');}
    if(!$o instanceof stdClass){return $fail('UNVERIFIED_RESPONSE');}
    $rid=$o->id??null;
    if((!is_string($rid)&&!is_int($rid))||(string)$rid!==$id||
        ($o->market??null)!==$market||($o->side??null)!==$side||($o->order_type??null)!=='limit_order'){
        return $fail('ORDER_IDENTITY_MISMATCH');
    }
    $status=$o->status??null;$created=$o->created_at??null;$updated=$o->updated_at??null;
    if(!in_array($status,['init','open','partially_filled','filled','partially_cancelled','cancelled','rejected'],true)||
        !is_int($created)||!is_int($updated)||$created<1000000000000||$updated<$created||
        $updated>$now+60000){return $fail('UNVERIFIED_RESPONSE');}
    return ['state'=>'STATUS_REPORTED_REVIEW_REQUIRED','reported_status'=>$status];
}
function acts_coindcx_order_status_probe(string $id,string $market,string $side,?callable $fixture=null,?int $fixtureNow=null):array
{
    $result=static fn(string $state,bool $requested=false,?string $status=null):array=>['state'=>$state,
        'requested'=>$requested,'reported_status'=>$status,'review_required'=>true,'execution_allowed'=>false,'retry_allowed'=>false];
    if(!acts_coindcx_status_identity($id,$market,$side)){return $result('INVALID_ORDER_IDENTITY');}
    $env=getenv('ACTS_ENV');
    if(PHP_SAPI!=='cli'||!in_array($env,['local','test'],true)||getenv('ACTS_ENABLE_COINDCX_STATUS_PROBE')!=='1'||
        ($env==='test'&&$fixture===null)||($env!=='test'&&($fixture!==null||$fixtureNow!==null))){
        return $result('PROBE_DISABLED');
    }
    $credentials=acts_api_credentials('coindcx');
    if($credentials===null){return $result('KEY_MISSING_OR_INVALID');}
    $now=$fixtureNow??(int)floor(microtime(true)*1000);
    try{$request=acts_coindcx_status_request($credentials,$id,$market,$side,$now);}
    catch(Throwable $e){return $result('INVALID_REQUEST');}
    if($fixture!==null){
        try{$reply=$fixture($request);}catch(Throwable $e){return $result('CONNECTION_FAILED',true);}
        if(!is_array($reply)||!is_int($reply['status']??null)||!is_string($reply['body']??null)){
            return $result('UNVERIFIED_RESPONSE',true);
        }
        $match=acts_coindcx_status_classify($reply['status'],$reply['body'],$id,$market,$side,$now);
        return $result($match['state'],true,$match['reported_status']);
    }
    if(!extension_loaded('curl')){return $result('CURL_MISSING');}
    $h=curl_init($request['url']);if($h===false){return $result('CONNECTION_FAILED');}
    $body='';
    try{
        $ok=curl_setopt_array($h,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$request['body'],CURLOPT_HTTPHEADER=>$request['headers'],
            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION=>false,CURLOPT_NOPROXY=>'*',CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>12,
            CURLOPT_WRITEFUNCTION=>static function($h,string $chunk)use(&$body):int{
                if(strlen($body)+strlen($chunk)>1048576){return 0;}
                $body.=$chunk;return strlen($chunk);
            }]);
        if(!$ok){return $result('CONNECTION_FAILED');}
        if(curl_exec($h)===false){return $result('CONNECTION_FAILED',true);}
        $match=acts_coindcx_status_classify((int)curl_getinfo($h,CURLINFO_RESPONSE_CODE),$body,$id,$market,$side,$now);
        return $result($match['state'],true,$match['reported_status']);
    }catch(Throwable $e){return $result('CONNECTION_FAILED',true);}
    finally{curl_close($h);}
}
