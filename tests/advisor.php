<?php
declare(strict_types=1);
require __DIR__ . '/../private/services/advisor.php';
function verify_advisor(bool $ok,string $message): void
{
    if (!$ok) { fwrite(STDERR,$message . PHP_EOL); exit(1); }
}
$calls=0;
$valid=static function(array $candidate) use (&$calls): string {
    $calls++;
    verify_advisor($candidate===['context'=>'paper_review','quote'=>'INR','candidate_ids'=>[2,7]],'Provider input leaked or malformed.');
    return '{"strategy_id":2,"reason":"approved_candidate"}';
};
foreach ([[false,'fresh',[2,7]], [true,'stale',[2,7]], [true,'fresh',[]]] as [$open,$state,$ids]) {
    verify_advisor(acts_advisor_select($open,$state,'INR',$ids,$valid)['decision']==='NO_RECOMMENDATION','Invalid precondition accepted.');
}
verify_advisor($calls===0,'Provider called while gated.');
$ok=acts_advisor_select(true,'fresh','INR',[2,7],$valid);
verify_advisor($ok['decision']==='REVIEW_ONLY' && $ok['strategy_id']===2 && $ok['execution_allowed']===false,'Valid paper review rejected or execution enabled.');
foreach ([
    '{"strategy_id":999,"reason":"approved_candidate"}',
    '{"strategy_id":"2","reason":"approved_candidate"}',
    '{"strategy_id":2,"reason":"approved_candidate","order":"buy"}',
    '{"strategy_id":2,"reason":"abstain"}',
    '{"strategy_id":null,"reason":"abstain"}',
    'not-json',
] as $invalid) {
    $out=acts_advisor_select(true,'fresh','INR',[2,7],static fn(array $in):string=>$invalid);
    verify_advisor($out['decision']==='NO_RECOMMENDATION' && $out['strategy_id']===null &&
        $out['execution_allowed']===false,'Malformed or unapproved model choice accepted.');
}
$out=acts_advisor_select(true,'fresh','INR',[2],static function(array $in):string { throw new RuntimeException('test outage'); });
verify_advisor($out['reason']==='MODEL_UNAVAILABLE','Provider outage not handled.');
echo "PASS: advisor gate, minimized prompt, approved output only, outage and no execution.\n";

if (acts_ollama_normalize_choice('{"strategy_id":7}',[7])!=='{"strategy_id":7,"reason":"approved_candidate"}' ||
    acts_ollama_normalize_choice('{"strategy_id":null}',[7])!=='{"strategy_id":null,"reason":"abstain"}' ||
    acts_ollama_normalize_choice('{"strategy_id":"7"}',[7])!=='' ||
    acts_ollama_normalize_choice('{"strategy_id":8}',[7])!=='' ||
    acts_ollama_normalize_choice('{"strategy_id":7,"side":"buy"}',[7])!=='') {
    fwrite(STDERR,"Ollama response normalization was not fail-closed.\n");
    exit(1);
}
echo "PASS: Ollama response normalization rejects unknown, string and extra fields.\n";
