<?php
declare(strict_types=1);
require_once __DIR__.'/../config/db.php';
require_once __DIR__.'/../models/api_profile.php';
require_once __DIR__.'/rbac.php';

function acts_api_source(): string
{
    $mode=getenv('ACTS_API_SETTINGS_SOURCE');
    return $mode===false || $mode==='' || $mode==='env' ? 'env' : ($mode==='database' ? 'database' : 'invalid');
}

function acts_api_valid(string $provider,array $data): bool
{
    $key=$data['key']??null;
    if (!is_string($key)) { return false; }
    if ($provider==='openrouter') { return count($data)===1 && preg_match('/\A[!-~]{16,256}\z/',$key)===1; }
    $secret=$data['secret']??null;
    return in_array($provider,['coindcx','bybit_demo','binance_testnet'],true) && count($data)===2 && is_string($secret) &&
        preg_match('/\A[!-~]{8,512}\z/',$key)===1 && preg_match('/\A[\x20-\x7e]{8,512}\z/',$secret)===1;
}

function acts_api_master(): string
{
    $hex=getenv('ACTS_API_MASTER_KEY');
    if (!is_string($hex) || preg_match('/\A[0-9a-fA-F]{64}\z/',$hex)!==1 || !extension_loaded('openssl')) {
        throw new RuntimeException('Local encryption key unavailable.');
    }
    return hex2bin($hex);
}
function acts_api_seal(string $provider,array $data): string
{
    if (!acts_api_valid($provider,$data)) { throw new InvalidArgumentException('Invalid credentials.'); }
    $iv=random_bytes(12);
    $tag='';
    $encrypted=openssl_encrypt(json_encode($data,JSON_THROW_ON_ERROR),'aes-256-gcm',acts_api_master(),OPENSSL_RAW_DATA,
        $iv,$tag,'ACTS:api-profile:v1:'.$provider,16);
    if ($encrypted===false || strlen($tag)!==16) { throw new RuntimeException('Encryption unavailable.'); }
    return 'v1:'.base64_encode($iv.$tag.$encrypted);
}
function acts_api_unseal(string $provider,string $sealed): array
{
    $raw=str_starts_with($sealed,'v1:') ? base64_decode(substr($sealed,3),true) : false;
    if ($raw===false || strlen($raw)<=28 || strlen($raw)>3000) { throw new RuntimeException('Invalid encrypted record.'); }
    $plain=openssl_decrypt(substr($raw,28),'aes-256-gcm',acts_api_master(),OPENSSL_RAW_DATA,
        substr($raw,0,12),substr($raw,12,16),'ACTS:api-profile:v1:'.$provider);
    if ($plain===false) { throw new RuntimeException('Encrypted record not verified.'); }
    $data=json_decode($plain,true,4,JSON_THROW_ON_ERROR);
    if (!is_array($data) || !acts_api_valid($provider,$data)) { throw new RuntimeException('Invalid encrypted record.'); }
    return $data;
}
function acts_api_credentials(string $provider): ?array
{
    if (acts_api_source()==='env') {
        $data=match($provider) {
            'openrouter'=>['key'=>getenv('ACTS_OPENROUTER_API_KEY')],
            'coindcx'=>['key'=>getenv('ACTS_COINDCX_API_KEY'),'secret'=>getenv('ACTS_COINDCX_API_SECRET')],
            default=>[],
        };
        return acts_api_valid($provider,$data) ? $data : null;
    }
    if (acts_api_source()!=='database') { return null; }
    try {
        $db=acts_app_db();
        try { $row=ApiProfile($db,$provider); }
        finally { mysqli_close($db); }
        return (int)($row['status']??0)===1 ? acts_api_unseal($provider,$row['encrypted_credentials']) : null;
    } catch (Throwable $e) { return null; } // Never fall back to environment secrets after DB-mode failure.
}
function acts_api_profile_change($db,array $session,string $provider,string $action,array $data=[]): bool
{
    if (!acts_can($db,$session,'admin.status.view') || !in_array($provider,['openrouter','coindcx','bybit_demo','binance_testnet'],true) ||
        acts_api_source()!=='database') { return false; }
    $actor=$session['acts_user_id'];$lock=null;
    // Serialize demo key rotation/disable with the same provider lock used
    // by admission and sandbox transport; no key values are logged.
    if(in_array($provider,['binance_testnet','bybit_demo'],true)){
        $name=(string)mysqli_fetch_row(mysqli_query($db,'SELECT DATABASE()'))[0];
        $lock='acts_demo_'.substr(hash('sha256',$name.':'.$provider),0,40);
        if((int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT GET_LOCK(?,0)',[$lock]))[0]!==1){return false;}
    }
    try{
        if(!acts_can($db,$session,'admin.status.view')){return false;}
        $row=ApiProfile($db,$provider);
        if ($action==='save') {
            $f=['actor'=>$actor,'provider'=>$provider,'sealed'=>acts_api_seal($provider,$data)];
            return $row===null ? ApiProfileNew($db,$f) : ApiProfileUpdate($db,$f);
        }
        if ($row===null || !in_array($action,['enable','disable'],true) || (int)$row['status']===100) { return false; }
        if ($action==='enable') { acts_api_unseal($provider,$row['encrypted_credentials']); }
        return ApiProfileStat($db,$provider,$action==='enable'?1:0,$actor,$row['encrypted_credentials']);
    }finally{if($lock!==null){try{mysqli_execute_query($db,'SELECT RELEASE_LOCK(?)',[$lock]);}catch(Throwable $e){}}}
}
