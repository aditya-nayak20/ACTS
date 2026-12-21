<?php
declare(strict_types=1);
require_once __DIR__.'/../services/api_profile.php';

/* Fixed balance-read endpoint. This adapter cannot submit or cancel an order. */
function acts_coindcx_probe_request(string $key,string $secret,int $now): array
{
    if ($now<1 || strlen($key)<8 || strlen($key)>512 || strlen($secret)<8 || strlen($secret)>512 ||
        preg_match('/[^\x21-\x7e]/',$key) || preg_match('/[\x00-\x1f\x7f]/',$secret)) {
        throw new InvalidArgumentException('Local credentials have an unsupported format.');
    }
    $body=json_encode(['timestamp'=>$now],JSON_THROW_ON_ERROR);
    return ['url'=>'https://api.coindcx.com/exchange/v1/users/balances','body'=>$body,
        'headers'=>['Content-Type: application/json','Accept: application/json','X-AUTH-APIKEY: '.$key,
            'X-AUTH-SIGNATURE: '.hash_hmac('sha256',$body,$secret)]];
}

function acts_coindcx_probe_state(int $status,string $body): string
{
    if (in_array($status,[401,403],true)) { return 'ACCESS_REJECTED'; }
    if ($status===429) { return 'RATE_LIMITED'; }
    if ($status===0) { return 'CONNECTION_FAILED'; }
    if ($status!==200) { return 'EXCHANGE_UNAVAILABLE'; }
    if (strlen($body)>1048576) { return 'UNVERIFIED_RESPONSE'; }
    try { $rows=json_decode($body,true,16,JSON_THROW_ON_ERROR); }
    catch (Throwable $e) { return 'UNVERIFIED_RESPONSE'; }
    if (!is_array($rows) || !array_is_list($rows) || count($rows)>10000) { return 'UNVERIFIED_RESPONSE'; }
    foreach ($rows as $row) {
        if (!is_array($row) || !is_string($row['currency']??null) ||
            !preg_match('/\A[A-Z0-9._-]{1,24}\z/',$row['currency'])) { return 'UNVERIFIED_RESPONSE'; }
        foreach (['balance','locked_balance'] as $name) {
            $value=$row[$name]??null;
            $valid=is_int($value) && $value>=0 || is_float($value) && is_finite($value) && $value>=0 ||
                is_string($value) && preg_match('/\A[0-9]{1,40}(?:\.[0-9]{1,40})?\z/',$value);
            if (!$valid) { return 'UNVERIFIED_RESPONSE'; }
        }
    }
    return 'ACCOUNT_CONNECTION_VERIFIED';
}

function acts_coindcx_account_probe(?callable $fixture=null,?int $fixtureNow=null): array
{
    $result=static fn(string $state,bool $requested=false): array=>['state'=>$state,'requested'=>$requested,'live'=>false];
    if (PHP_SAPI!=='cli' || !in_array(getenv('ACTS_ENV'),['local','test'],true) ||
        (($fixture!==null || $fixtureNow!==null) && getenv('ACTS_ENV')!=='test') ||
        getenv('ACTS_ENABLE_COINDCX_ACCOUNT_PROBE')!=='1') { return $result('PROBE_DISABLED'); }
    // Never use real transport in test mode.
    if (getenv('ACTS_ENV')==='test' && $fixture===null) { return $result('PROBE_DISABLED'); }
    $credentials=acts_api_source()==='env' ? ['key'=>getenv('ACTS_COINDCX_API_KEY'),'secret'=>getenv('ACTS_COINDCX_API_SECRET')] : acts_api_credentials('coindcx');
    $key=$credentials['key']??null; $secret=$credentials['secret']??null;
    if (!is_string($key) || !is_string($secret)) { return $result('KEY_MISSING'); }
    try { $request=acts_coindcx_probe_request($key,$secret,$fixtureNow??(int)floor(microtime(true)*1000)); }
    catch (InvalidArgumentException $e) { return $result('KEY_INVALID'); }
    if ($fixture!==null) {
        $reply=$fixture($request);
        return $result(acts_coindcx_probe_state($reply['status'],$reply['body']),true);
    }
    if (!extension_loaded('curl')) { return $result('CURL_MISSING'); }
    $h=curl_init($request['url']);
    if ($h===false) { return $result('CONNECTION_FAILED'); }
    $response='';
    try {
        $ok=curl_setopt_array($h,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$request['body'],
            CURLOPT_HTTPHEADER=>$request['headers'],CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_NOPROXY=>'*',
            CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>12,
            CURLOPT_WRITEFUNCTION=>static function($h,string $chunk) use (&$response):int {
                if (strlen($response)+strlen($chunk)>1048576) { return 0; }
                $response.=$chunk; return strlen($chunk);
            }]);
        if (!$ok) { return $result('CONNECTION_FAILED'); }
        if (curl_exec($h)===false) { return $result('CONNECTION_FAILED',true); }
        return $result(acts_coindcx_probe_state((int)curl_getinfo($h,CURLINFO_RESPONSE_CODE),$response),true);
    } catch (Throwable $e) { return $result('CONNECTION_FAILED',true); }
    finally { curl_close($h); }
}
