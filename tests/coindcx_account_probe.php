<?php
declare(strict_types=1);
require __DIR__.'/../private/adapters/coindcx_account_probe.php';
function probe_expect(bool $ok,string $m): void { if (!$ok) { throw new RuntimeException($m); } }
putenv('ACTS_ENV=test'); putenv('ACTS_ENABLE_COINDCX_ACCOUNT_PROBE');
$fixture=static function(array $request):array {
    probe_expect($request['url']==='https://api.coindcx.com/exchange/v1/users/balances' &&
        $request['body']==='{"timestamp":1800000000000}' &&
        $request['headers'][2]==='X-AUTH-APIKEY: fake-demo-key' &&
        $request['headers'][3]==='X-AUTH-SIGNATURE: '.hash_hmac('sha256',$request['body'],'fake-demo-secret'),
        'Unexpected request target or signature.');
    return ['status'=>200,'body'=>'[{"currency":"BTC","balance":1.167,"locked_balance":2.1}]'];
};
probe_expect(acts_coindcx_account_probe($fixture,1800000000000)['state']==='PROBE_DISABLED','Probe enabled by default.');
putenv('ACTS_ENABLE_COINDCX_ACCOUNT_PROBE=1'); putenv('ACTS_COINDCX_API_KEY=fake-demo-key'); putenv('ACTS_COINDCX_API_SECRET=fake-demo-secret');
$r=acts_coindcx_account_probe($fixture,1800000000000);
probe_expect($r===['state'=>'ACCOUNT_CONNECTION_VERIFIED','requested'=>true,'live'=>false],'Unexpected or private probe result.');
probe_expect(acts_coindcx_account_probe()['state']==='PROBE_DISABLED','Test mode could use real transport.');
foreach ([[401,'{}','ACCESS_REJECTED'],[429,'{}','RATE_LIMITED'],[0,'','CONNECTION_FAILED'],
    [500,'{}','EXCHANGE_UNAVAILABLE'],[200,'{"balance":1}','UNVERIFIED_RESPONSE'],
    [200,'[{"currency":"BTC","balance":"bad","locked_balance":0}]','UNVERIFIED_RESPONSE']] as [$code,$body,$expected]) {
    probe_expect(acts_coindcx_probe_state($code,$body)===$expected,'Wrong response classification.');
}
echo "PASS: CoinDCX account probe fixed endpoint, signed timestamp, opt-in and redacted results; no real calls.\n";
