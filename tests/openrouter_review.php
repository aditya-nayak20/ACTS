<?php
declare(strict_types=1);
require __DIR__ . '/../private/services/openrouter_review.php';

function verify_free(bool $ok,string $message): void
{
    if (!$ok) { fwrite(STDERR,$message.PHP_EOL); exit(1); }
}

putenv('ACTS_ENABLE_OPENROUTER');
putenv('ACTS_OPENROUTER_API_KEY=fake-dev-only-not-an-api-key');
verify_free(acts_openrouter_key()===null,'Free advisor not disabled by default.');
putenv('ACTS_ENABLE_OPENROUTER=1');
verify_free(acts_openrouter_key()!==null,'Valid test key not recognized.');
putenv("ACTS_OPENROUTER_API_KEY=bad\r\nfixture-key-value");
verify_free(acts_openrouter_key()===null,'Header newline was admitted.');
putenv('ACTS_OPENROUTER_API_KEY');
putenv('ACTS_ENABLE_OPENROUTER');

$p=acts_openrouter_payload('INR',2);
$context=json_decode($p['messages'][1]['content'],true);
verify_free($p['model']==='openrouter/free' && !isset($p['models'],$p['tools']) &&
    $p['provider']['max_price']===['prompt'=>0,'completion'=>0,'request'=>0] &&
    $p['provider']['data_collection']==='deny' && $p['provider']['require_parameters']===true &&
    $context===['context'=>'fictional_paper_review','quote'=>'INR','maximum_slot'=>2],
    'Free-only routing or request data minimization regressed.');
$wrap=static fn(string $content,mixed $cost=0,string $finish='stop'):string => json_encode([
    'usage'=>['cost'=>$cost],'choices'=>[['finish_reason'=>$finish,'message'=>['content'=>$content]]]],JSON_THROW_ON_ERROR);
verify_free(acts_openrouter_slot($wrap('{"candidate_slot":2}'),2)===2 &&
    acts_openrouter_slot($wrap('{"candidate_slot":0}','0.00'),2)===0,'Valid review/abstention failed.');
foreach ([$wrap('{"candidate_slot":3}'),$wrap('{"candidate_slot":"1"}'),$wrap('{"candidate_slot":1,"order":"buy"}'),
          $wrap('{"candidate_slot":1}',0.001),$wrap('{"candidate_slot":1}',null),
          $wrap('{"candidate_slot":1}',0,'length')] as $invalid) {
    try { acts_openrouter_slot($invalid,2); verify_free(false,'Non-free or invalid response admitted.'); }
    catch (RuntimeException $e) { /* rejection required */ }
}
$calls=0;
$provider=static function(string $quote,int $count) use (&$calls):int {
    $calls++;
    verify_free($quote==='INR' && $count===2,'Private strategy identifiers reached transport.');
    return 2;
};
verify_free(acts_free_review_select(false,'fresh','INR',[81,92],$provider)['reason']==='PAPER_PAUSED' &&
    acts_free_review_select(true,'stale','INR',[81,92],$provider)['reason']==='MARKET_UNVERIFIED' && $calls===0,
    'Provider was reached when market or paper stop was unverified.');
$out=acts_free_review_select(true,'fresh','INR',[81,92],$provider);
verify_free($calls===1 && $out['strategy_id']===92 && $out['decision']==='REVIEW_ONLY' && !$out['execution_allowed'],
    'Valid anonymous slot did not map to an approved review only.');
$out=acts_free_review_select(true,'fresh','INR',[81,92],static function():int { throw new RuntimeException('rate limit'); });
verify_free($out['decision']==='NO_RECOMMENDATION' && !$out['execution_allowed'],'Unavailable provider did not fail closed.');
echo "PASS: free-only OpenRouter request, anonymous slots, zero cost response, and no execution (mocked transport).\n";
