<?php
declare(strict_types=1);
require_once __DIR__.'/api_profile.php';

// Future journal metadata only; no new network or authority. Called within
// existing locked admission using credentials already validated by gateway.
function acts_demo_order_creation_scope($db,int $owner,string $provider,string $digest,array $intent,array $baseline,array $keys,bool $fixture,string $origin):?array
{
    $env=getenv('ACTS_ENV');
    if($owner<1||!acts_demo_provider($provider)||!acts_demo_symbol($intent['symbol']??null)||!acts_demo_client_id($intent['client_id']??null)||
        !in_array($origin,['DEMO_GATEWAY','PROTECTIVE_FIXTURE'],true)||!in_array($env,['test','local'],true)||
        ($env==='test'&&(!$fixture||getenv('ACTS_DB_NAME')!=='acts_test'||mysqli_fetch_row(mysqli_query($db,'SELECT DATABASE()'))[0]!=='acts_test'))||
        ($env==='local'&&($fixture||$origin!=='DEMO_GATEWAY'))||acts_api_source()!=='database'||
        !acts_api_valid($provider,$keys)||hash('sha256',$provider.':'.$keys['key'])!==$digest||
        (int)$baseline['user']!==$owner||$baseline['provider']!==$provider||$baseline['key_digest']!==$digest||
        acts_demo_wallet_baseline_data($baseline,true)===null){return null;}
    $profile=ApiProfile($db,$provider);
    if($profile===null||(int)$profile['status']!==1||(int)$profile['id']<1||(int)$profile['profile_revision']<1||
        acts_api_unseal($provider,$profile['encrypted_credentials'])!==$keys){return null;}
    $body=json_encode(['version'=>'demo_order_creation_scope_v1','mode'=>$fixture?'TEST_FIXTURE_ONLY':'LOCAL_SANDBOX_GATEWAY',
        'origin'=>$origin,'owner'=>$owner,'provider'=>$provider,'key_digest'=>$digest,'profile_id'=>(int)$profile['id'],
        'profile_revision'=>(int)$profile['profile_revision'],'profile_seal_sha256'=>hash('sha256',$profile['encrypted_credentials']),
        'opening_sha256'=>$baseline['evidence_sha256'],'client_id'=>$intent['client_id'],'symbol'=>$intent['symbol'],'side'=>$intent['side'],
        'quantity'=>$intent['quantity'],'limit_price'=>$intent['limit_price'],'execution_authority'=>false],JSON_THROW_ON_ERROR);
    return ['body'=>$body,'sha'=>hash('sha256',$body),'mode'=>$fixture?'TEST_FIXTURE_ONLY':'LOCAL_SANDBOX_GATEWAY'];
}
// Historical structural verification; no decrypted credentials or current
// generation assumption. Missing/invalid old records never get retrofitted.
function acts_demo_order_creation_scope_verify(array $r):?array
{
    $body=$r['creation_scope_body']??null;$sha=$r['creation_scope_sha256']??null;
    if(!is_string($body)||strlen($body)>4096||!is_string($sha)||!hash_equals($sha,hash('sha256',$body))){return null;}
    try{$x=json_decode($body,true,16,JSON_THROW_ON_ERROR);}catch(Throwable $e){return null;}
    if(!is_array($x)||($x['version']??null)!=='demo_order_creation_scope_v1'||($x['execution_authority']??null)!==false||
        !in_array($x['mode']??null,['LOCAL_SANDBOX_GATEWAY','TEST_FIXTURE_ONLY'],true)||
        (($r['creation_transport_mode']??null)!==null&&$r['creation_transport_mode']!==$x['mode'])||
        !in_array($x['origin']??null,['DEMO_GATEWAY','PROTECTIVE_FIXTURE'],true)||
        ($x['origin']==='PROTECTIVE_FIXTURE'&&$x['mode']!=='TEST_FIXTURE_ONLY')||
        ($x['owner']??null)!==(int)$r['user']||(int)$r['user']<1||(int)$r['by']!==(int)$r['user']||
        !is_int($x['profile_id']??null)||$x['profile_id']<1||!is_int($x['profile_revision']??null)||$x['profile_revision']<1||
        !preg_match('/\\A[a-f0-9]{64}\\z/',$x['profile_seal_sha256']??'')||!preg_match('/\\A[a-f0-9]{64}\\z/',$x['opening_sha256']??'')||
        !preg_match('/\\A[a-f0-9]{64}\\z/',$x['key_digest']??'')){return null;}
    foreach(['provider','key_digest','client_id','symbol','side','quantity','limit_price'] as $k){
        if(($x[$k]??null)!==($r[$k]??null)||!is_string($x[$k])){return null;}}
    return $x;
}
// No generation is promoted merely because the key digest stays the same.
function acts_demo_order_creation_scope_classify(array $r,array $profile,string $opening,string $mode):string
{
    if(($r['creation_scope_body']??null)===null&&($r['creation_scope_sha256']??null)===null&&($r['creation_transport_mode']??null)===null){return 'LEGACY_UNATTESTED';}
    $x=acts_demo_order_creation_scope_verify($r);
    if($x===null){return 'INTEGRITY_REVIEW_REQUIRED';}
    if($x['opening_sha256']!==$opening){return 'BASELINE_REVIEW_REQUIRED';}
    if($x['profile_id']!==(int)$profile['id']||$x['profile_revision']!==(int)$profile['profile_revision']||
        $x['profile_seal_sha256']!==$profile['seal']){return 'EARLIER_PROFILE_GENERATION';}
    if($mode==='TEST_FIXTURE_ONLY'&&$x['mode']==='TEST_FIXTURE_ONLY'){return 'CURRENT_FIXTURE_ONLY';}
    if($mode==='LOCAL_READ_ONLY'&&$x['mode']==='LOCAL_SANDBOX_GATEWAY'){return 'CURRENT_LOCAL_JOURNAL_ONLY';}
    return 'MODE_REVIEW_REQUIRED';
}
