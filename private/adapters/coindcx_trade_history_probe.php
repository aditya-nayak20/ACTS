<?php
declare(strict_types=1);
require_once __DIR__.'/coindcx_order_status_probe.php';

/* Read-only diagnostic for a bounded page of an existing order's trade evidence.
   No assumptions about completeness, fee denomination, balances or execution. */
function acts_coindcx_history_window(int $from,int $to,int $now):bool
{
    return $from>=1000000000000&&$to>$from&&$to<=$now&&$to-$from<=604800000;
}
function acts_coindcx_history_request(array $credentials,string $id,string $market,string $side,int $from,int $to,int $now):array
{
    if(!acts_api_valid('coindcx',$credentials)||!acts_coindcx_status_identity($id,$market,$side)||
        !acts_coindcx_history_window($from,$to,$now)){throw new InvalidArgumentException('Invalid local history probe input.');}
    $body=json_encode(['limit'=>500,'timestamp'=>$now,'sort'=>'asc','from_timestamp'=>$from,'to_timestamp'=>$to,'symbol'=>$market],JSON_THROW_ON_ERROR);
    return ['url'=>'https://api.coindcx.com/exchange/v1/orders/trade_history','body'=>$body,
        'headers'=>['Content-Type: application/json','Accept: application/json','X-AUTH-APIKEY: '.$credentials['key'],
            'X-AUTH-SIGNATURE: '.hash_hmac('sha256',$body,$credentials['secret'])]];
}
function acts_coindcx_history_number(mixed $v,bool $positive):bool
{
    if(is_int($v)||is_float($v)){return is_finite((float)$v)&&($positive?$v>0:$v>=0);}
    return is_string($v)&&preg_match('/\A[0-9]{1,40}(?:\.[0-9]{1,40})?\z/',$v)===1&&
        (!$positive||preg_match('/[1-9]/',$v)===1);
}
function acts_coindcx_history_classify(int $http,string $body,string $id,string $market,string $side,int $from,int $to,int $now):array
{
    $ret=static fn(string $state,?int $count=null):array=>['state'=>$state,'matching_rows'=>$count];
    if(!acts_coindcx_status_identity($id,$market,$side)||!acts_coindcx_history_window($from,$to,$now)){return $ret('INVALID_HISTORY_SCOPE');}
    if(in_array($http,[401,403],true)){return $ret('ACCESS_REJECTED');}
    if($http===429){return $ret('RATE_LIMITED');}
    if($http===0){return $ret('CONNECTION_FAILED');}
    if($http!==200){return $ret('EXCHANGE_UNAVAILABLE');}
    if(strlen($body)>1048576){return $ret('UNVERIFIED_RESPONSE');}
    try{$rows=json_decode($body,false,16,JSON_THROW_ON_ERROR|JSON_BIGINT_AS_STRING);}
    catch(Throwable $e){return $ret('UNVERIFIED_RESPONSE');}
    if(!is_array($rows)||count($rows)>500){return $ret('UNVERIFIED_RESPONSE');}
    $seen=[];$count=0;
    foreach($rows as $r){
        if(!$r instanceof stdClass){return $ret('UNVERIFIED_RESPONSE');}
        $trade=$r->id??null;$order=$r->order_id??null;$time=$r->timestamp??null;
        if((!is_int($trade)&&!is_string($trade))||preg_match('/\A[1-9][0-9]{0,17}\z/',(string)$trade)!==1||
            (!is_int($order)&&!is_string($order))||preg_match('/\A[1-9][0-9]{0,17}\z/',(string)$order)!==1||
            isset($seen[(string)$trade])||($r->symbol??null)!==$market||!in_array($r->side??null,['buy','sell'],true)||
            !is_int($time)||$time<$from||$time>$to||
            !acts_coindcx_history_number($r->quantity??null,true)||!acts_coindcx_history_number($r->price??null,true)||
            !acts_coindcx_history_number($r->fee_amount??null,false)){
            return $ret('UNVERIFIED_RESPONSE');
        }
        $seen[(string)$trade]=true;
        if((string)$order===$id){
            if($r->side!==$side){return $ret('ORDER_IDENTITY_MISMATCH');}
            $count++;
        }
    }
    if(count($rows)===500){return $ret('PAGE_LIMIT_REVIEW_REQUIRED',$count);}
    return $count===0?$ret('NO_MATCHING_EVIDENCE_REVIEW_REQUIRED',0):$ret('MATCHING_ROWS_REVIEW_REQUIRED',$count);
}
function acts_coindcx_trade_history_probe(string $id,string $market,string $side,int $from,int $to,?callable $fixture=null,?int $fixtureNow=null):array
{
    $result=static fn(string $state,bool $requested=false,?int $count=null):array=>['state'=>$state,
        'requested'=>$requested,'matching_rows'=>$count,'review_required'=>true,'reconciliation_verified'=>false,
        'execution_allowed'=>false,'retry_allowed'=>false];
    $now=$fixtureNow??(int)floor(microtime(true)*1000);
    if(!acts_coindcx_status_identity($id,$market,$side)||!acts_coindcx_history_window($from,$to,$now)){
        return $result('INVALID_HISTORY_SCOPE');
    }
    $env=getenv('ACTS_ENV');
    if(PHP_SAPI!=='cli'||!in_array($env,['local','test'],true)||getenv('ACTS_ENABLE_COINDCX_HISTORY_PROBE')!=='1'||
        ($env==='test'&&$fixture===null)||($env!=='test'&&($fixture!==null||$fixtureNow!==null))){
        return $result('PROBE_DISABLED');
    }
    $credentials=acts_api_credentials('coindcx');
    if($credentials===null){return $result('KEY_MISSING_OR_INVALID');}
    try{$request=acts_coindcx_history_request($credentials,$id,$market,$side,$from,$to,$now);}
    catch(Throwable $e){return $result('INVALID_REQUEST');}
    if($fixture!==null){
        try{$reply=$fixture($request);}catch(Throwable $e){return $result('CONNECTION_FAILED',true);}
        if(!is_array($reply)||!is_int($reply['status']??null)||!is_string($reply['body']??null)){
            return $result('UNVERIFIED_RESPONSE',true);
        }
        $match=acts_coindcx_history_classify($reply['status'],$reply['body'],$id,$market,$side,$from,$to,$now);
        return $result($match['state'],true,$match['matching_rows']);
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
        $match=acts_coindcx_history_classify((int)curl_getinfo($h,CURLINFO_RESPONSE_CODE),$body,$id,$market,$side,$from,$to,$now);
        return $result($match['state'],true,$match['matching_rows']);
    }catch(Throwable $e){return $result('CONNECTION_FAILED',true);}
    finally{curl_close($h);}
}
