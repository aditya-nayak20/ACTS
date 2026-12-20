<?php
declare(strict_types=1);
require_once __DIR__ . '/../adapters/openrouter_advisor.php';

function acts_openrouter_probe(?callable $fixture=null): array
{
    $result=static fn(string $state,bool $requested=false):array=>['state'=>$state,'requested'=>$requested];
    if ($fixture!==null && (PHP_SAPI!=='cli' || getenv('ACTS_ENV')!=='test')) {
        return $result('invalid_test_context');
    }
    if (getenv('ACTS_ENABLE_OPENROUTER')!=='1') { return $result('advisor_off'); }
    $key=acts_openrouter_key();
    if ($key===null) { return $result('key_missing_or_invalid'); }
    if (!extension_loaded('curl') && $fixture===null) { return $result('php_curl_missing'); }
    try {
        // Fixed synthetic context only: no database, user, wallet, quote feed or strategy data.
        $response=($fixture??'acts_openrouter_exchange')($key,'INR',1);
    } catch (Throwable $e) {
        return $result('connection_failed',true);
    }
    if (($response['connected']??false)!==true) { return $result('connection_failed',true); }
    $code=$response['status']??0;
    if ($code!==200) {
        return $result(match ($code) {
            401,403=>'access_rejected',
            402=>'free_request_not_authorized',
            429=>'free_rate_limit',
            404,408,502,503,504=>'free_route_unavailable',
            default=>'request_rejected',
        },true);
    }
    try {
        acts_openrouter_slot($response['body']??'',1);
        return $result('free_reply_verified',true);
    } catch (Throwable $e) {
        return $result('reply_not_verified',true);
    }
}
