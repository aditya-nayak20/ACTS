<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || getenv('ACTS_ENV')!=='test' || getenv('ACTS_DB_NAME')!=='acts_test_stage' ||
    getenv('ACTS_DB_HOST')!=='127.0.0.1' || getenv('ACTS_ENABLE_LOCAL_AI')!=='1') { exit(1); }
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/advisor.php';

function requires_stage(bool $ok,string $message): void
{
    if (!$ok) { throw new RuntimeException($message); }
}

$db=acts_app_db();
$ids=array_column(mysqli_fetch_all(mysqli_execute_query($db,"SELECT id,email FROM app_user WHERE email IN
    ('alice@example.invalid','bob@example.invalid','admin@example.invalid')"),MYSQLI_ASSOC),'id','email');
$a=(int)($ids['alice@example.invalid']??0); $b=(int)($ids['bob@example.invalid']??0); $admin=(int)($ids['admin@example.invalid']??0);
$orders=static function () use ($db): array {
    $out=[];
    foreach (['app_priced_order','app_priced_fill','app_priced_wallet','app_paper_order','app_paper_wallet','app_paper_ledger'] as $table) {
        $out[$table]=mysqli_fetch_all(mysqli_query($db,"SELECT * FROM $table ORDER BY id"),MYSQLI_ASSOC);
    }
    return $out;
};
$opened=false;
$status=0;
try {
    $model=acts_local_advisor_model();
    requires_stage($model!==null && min($a,$b,$admin)>0,'Missing staging users or local Ollama model.');
    $candidates=acts_advisor_allowed($db,['acts_user_id'=>$a],'INR');
    requires_stage(count($candidates)===1 && acts_advisor_allowed($db,['acts_user_id'=>$b],'INR')===[],
        'The database-derived candidate allowlist is incorrect.');
    $before=$orders();
    requires_stage(count($before['app_paper_order'])===2,'Expected the staging buy and sell.');
    requires_stage(RiskControlStat($db,1,$admin,0),'Could not open disposable paper review.');
    $opened=true;
    $open=(int)(RiskControl($db,'paper_entries')['status']??0)===1;
    $calls=0;
    $provider=static function (array $input) use (&$calls): string {
        $calls++;
        return acts_ollama_choose($input);
    };
    $blocked=acts_advisor_select($open,'stale','INR',$candidates,$provider);
    requires_stage($blocked['reason']==='MARKET_UNVERIFIED' && $calls===0,'Stale data reached the model.');
    // Fresh market state is a controlled fixture; inference itself runs in the real local Ollama process.
    $result=acts_advisor_select($open,'fresh','INR',$candidates,$provider);
    requires_stage($calls===1 && $result['execution_allowed']===false &&
        (($result['decision']==='REVIEW_ONLY' && in_array($result['strategy_id'],$candidates,true)) ||
         ($result['decision']==='NO_RECOMMENDATION' && $result['reason']==='MODEL_ABSTAINED')),
        'Real model did not return a valid review or abstention: '.$result['reason']);
    requires_stage($orders()===$before,'Advisor unexpectedly changed the paper wallet or orders.');
    requires_stage(RiskControlStat($db,0,$admin,1),'Could not restore paper stop.');
    $opened=false;
    $blocked=acts_advisor_select(false,'fresh','INR',$candidates,$provider);
    requires_stage($blocked['reason']==='PAPER_PAUSED' && $calls===1,'Paused advisor contacted the model.');
    echo 'PASS: real loopback Ollama model '.$model.' returned '.$result['decision'].'; no order and no wallet mutation.'.PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR,$e->getMessage().PHP_EOL);
    $status=1;
} finally {
    if ($opened) { RiskControlStat($db,0,$admin,1); }
    mysqli_close($db);
}
exit($status);
