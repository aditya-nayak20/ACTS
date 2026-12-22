<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='test'||getenv('ACTS_DB_NAME')!=='acts_test') { exit(1); }
require __DIR__.'/../private/services/api_profile.php';
require __DIR__.'/../private/services/openrouter_probe.php';
require __DIR__.'/../private/adapters/coindcx_account_probe.php';
function api_expect(bool $ok,string $message): void { if (!$ok) { throw new RuntimeException($message); } }
$db=acts_app_db();
$ids=array_column(mysqli_fetch_all(mysqli_query($db,"SELECT id,email FROM app_user WHERE email IN ('a@example.invalid','c@example.invalid')"),MYSQLI_ASSOC),'id','email');
$admin=['acts_user_id'=>(int)($ids['c@example.invalid']??0)]; $user=['acts_user_id'=>(int)($ids['a@example.invalid']??0)];
$prior=mysqli_fetch_assoc(mysqli_query($db,"SELECT status FROM app_role_permission WHERE user=0 AND role='admin' AND permission_key='admin.status.view'"));
mysqli_query($db,"UPDATE app_role_permission SET status=1 WHERE user=0 AND role='admin' AND permission_key='admin.status.view'");
try {
    putenv('ACTS_API_SETTINGS_SOURCE=database');
    putenv('ACTS_API_MASTER_KEY='.str_repeat('12',32));
    putenv('ACTS_OPENROUTER_API_KEY=legacy-fixture-key-not-used');
    $key='only-fixture-openrouter-token';
    $data=['key'=>$key];
    api_expect(acts_api_credentials('openrouter')===null,'Unexpected environment fallback.');
    api_expect(!acts_api_profile_change($db,$user,'openrouter','save',$data),'User saved global credentials.');
    api_expect(acts_api_profile_change($db,$admin,'openrouter','save',$data),'Save failed.');
    $sealed=ApiProfile($db,'openrouter')['encrypted_credentials'];
    api_expect(!str_contains($sealed,$key)&&acts_api_unseal('openrouter',$sealed)===$data,'Encryption failed.');
    $rejected=false;
    try { acts_api_unseal('coindcx',$sealed); } catch (Throwable $e) { $rejected=true; }
    api_expect($rejected,'Ciphertext could be reused across providers.');
    $bytes=base64_decode(substr($sealed,3),true);
    $bytes[28]=chr(ord($bytes[28])^1);
    $rejected=false;
    try { acts_api_unseal('openrouter','v1:'.base64_encode($bytes)); } catch (Throwable $e) { $rejected=true; }
    api_expect($rejected,'Tampered ciphertext accepted.');
    api_expect(!str_contains(json_encode(ApiProfiles($db),JSON_THROW_ON_ERROR),$sealed),'Status returned ciphertext.');
    api_expect(acts_api_credentials('openrouter')===null,'New profile was enabled.');
    api_expect(acts_api_profile_change($db,$admin,'openrouter','enable'),'Enable failed.');
    putenv('ACTS_ENABLE_OPENROUTER=1');
    $r=acts_openrouter_probe(static function(string $token,string $q,int $n)use($key):array {
        api_expect($token===$key,'Wrong source.');
        return ['connected'=>true,'status'=>200,'body'=>'{"usage":{"cost":0},"choices":[{"finish_reason":"stop","message":{"content":"{\"candidate_slot\":0}"}}]}'];
    });
    api_expect($r['state']==='free_reply_verified','DB key not used by probe.');
    putenv('ACTS_API_MASTER_KEY='.str_repeat('34',32));
    api_expect(acts_openrouter_key()===null,'Wrong key did not fail closed.');
    putenv('ACTS_API_MASTER_KEY='.str_repeat('12',32));
    $credentials=['key'=>'fake-demo-key','secret'=>'fake-demo-secret'];
    api_expect(acts_api_profile_change($db,$admin,'coindcx','save',$credentials)&&acts_api_profile_change($db,$admin,'coindcx','enable'),'CoinDCX profile failed.');
    putenv('ACTS_ENABLE_COINDCX_ACCOUNT_PROBE=1');
    $r=acts_coindcx_account_probe(static function(array $request):array {
        api_expect($request['headers'][2]==='X-AUTH-APIKEY: fake-demo-key','Wrong exchange key.');
        api_expect($request['url']==='https://api.coindcx.com/exchange/v1/users/balances','Unexpected endpoint.');
        return ['status'=>200,'body'=>'[{"currency":"USDT","balance":"0","locked_balance":"0"}]'];
    },1800000000000,'USDT');
    api_expect($r['state']==='QUOTE_BALANCE_ROW_VERIFIED'&&$r['live']===false,'No-order DB probe failed.');
    api_expect(acts_api_profile_change($db,$admin,'openrouter','save',$data)&&acts_openrouter_key()===null,'Rotation failed to disable.');
    api_expect(acts_api_profile_change($db,$admin,'coindcx','disable')&&acts_api_credentials('coindcx')===null,'Disable failed.');
    echo "PASS: encrypted DB provider settings, admin control, no fallback and fixture-only connections.\n";
} finally {
    mysqli_query($db,'DELETE FROM app_api_profile WHERE user=0');
    mysqli_execute_query($db,"UPDATE app_role_permission SET status=? WHERE user=0 AND role='admin' AND permission_key='admin.status.view'",[(int)$prior['status']]);
    mysqli_close($db);
}
