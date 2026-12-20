<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || getenv('ACTS_ENV')!=='test') { exit(1); }
require __DIR__ . '/../private/services/openrouter_probe.php';

function verify_probe(bool $ok,string $message): void
{
    if (!$ok) { fwrite(STDERR,$message.PHP_EOL); exit(1); }
}
$key='test-fixture-kept-local-only';
$attempts=0;
$f=static function(string $token,string $q,int $n) use ($key,&$attempts): array {
    $attempts++;
    verify_probe($token===$key && $q==='INR' && $n===1,'Probe sent unexpected request context.');
    return ['connected'=>true,'status'=>200,'body'=>json_encode([
        'usage'=>['cost'=>0],'choices'=>[['finish_reason'=>'stop','message'=>['content'=>'{"candidate_slot":0}']]],
    ],JSON_THROW_ON_ERROR)];
};
putenv('ACTS_ENABLE_OPENROUTER');
putenv('ACTS_OPENROUTER_API_KEY='.$key);
verify_probe(acts_openrouter_probe($f)===['state'=>'advisor_off','requested'=>false] && $attempts===0,
    'Probe contacted the provider while disabled.');
putenv('ACTS_ENABLE_OPENROUTER=1');
putenv('ACTS_OPENROUTER_API_KEY');
verify_probe(acts_openrouter_probe($f)===['state'=>'key_missing_or_invalid','requested'=>false] && $attempts===0,
    'Missing key was incorrectly sent.');
putenv('ACTS_OPENROUTER_API_KEY='.$key);
verify_probe(acts_openrouter_probe($f)===['state'=>'free_reply_verified','requested'=>true] && $attempts===1,
    'Valid free reply was not verified or retried unexpectedly.');
foreach ([401=>'access_rejected',403=>'access_rejected',402=>'free_request_not_authorized',
          429=>'free_rate_limit',503=>'free_route_unavailable',400=>'request_rejected'] as $http=>$state) {
    $result=acts_openrouter_probe(static fn():array=>['connected'=>true,'status'=>$http,'body'=>'Sensitive provider fixture '.$key]);
    verify_probe($result===['state'=>$state,'requested'=>true] && !str_contains(json_encode($result),$key),
        'Incorrect classification or response exposed provider data.');
}
$bad=static fn():array=>['connected'=>true,'status'=>200,'body'=>'{"usage":{"cost":0.01},"choices":[]}'];
verify_probe(acts_openrouter_probe($bad)['state']==='reply_not_verified' &&
    acts_openrouter_probe(static fn():array=>['connected'=>false,'status'=>0,'body'=>''])['state']==='connection_failed',
    'Paid response or broken transport was treated as ready.');
putenv('ACTS_ENABLE_OPENROUTER');
putenv('ACTS_OPENROUTER_API_KEY');
echo "PASS: opt-in Free API probe, one synthetic request, safe 401/429/503 statuses and zero-cost check.\n";
