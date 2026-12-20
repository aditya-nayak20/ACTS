<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || getenv('ACTS_ENV')!=='test' || getenv('ACTS_DB_NAME')!=='acts_test') { exit(1); }
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/paper_wallet_health.php';

function verify_wallet_health(bool $ok,string $message): void
{
    if (!$ok) { throw new RuntimeException($message); }
}
function run_wallet_check(int $owner): array
{
    $output=[];
    exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/../scripts/check-paper-wallets.php').' '.$owner,$output,$status);
    return [$status,json_decode(implode("\n",$output),true,512,JSON_THROW_ON_ERROR)];
}
$db=acts_app_db();
$ids=array_column(mysqli_fetch_all(mysqli_query($db,"SELECT id,email FROM app_user
    WHERE email IN ('a@example.invalid','b@example.invalid','c@example.invalid')"),MYSQLI_ASSOC),'id','email');
$a=(int)($ids['a@example.invalid']??0); $b=(int)($ids['b@example.invalid']??0); $c=(int)($ids['c@example.invalid']??0);
verify_wallet_health(min($a,$b,$c)>0,'Fixture accounts missing.');
[$ok,$normal]=run_wallet_check($a);
[$otherOk,$other]=run_wallet_check($b);
[$emptyCode,$empty]=run_wallet_check($c);
verify_wallet_health($ok===0 && $normal['state']==='MATCHED' && $normal['wallets_checked']>=3 &&
    $otherOk===0 && $emptyCode===3 && $empty['state']==='NO_WALLETS','Healthy or empty wallet status is wrong.');
verify_wallet_health(acts_paper_wallet_health($db,$a,['acts_user_id'=>$a])===$normal,'Authorized web scope differed.');
$crossDenied=false;
try { acts_paper_wallet_health($db,$b,['acts_user_id'=>$a]); }
catch (InvalidArgumentException $e) { $crossDenied=true; }
verify_wallet_health($crossDenied,'The web check accepted another owner.');
$pair='B-BTC_USDT';
mysqli_execute_query($db,'UPDATE app_paper_wallet SET cash_minor=cash_minor+1 WHERE user=?',[$a]);
mysqli_execute_query($db,'UPDATE app_priced_wallet SET lots=lots+1 WHERE user=? AND pair=?',[$a,$pair]);
try {
    [$bad,$issues]=run_wallet_check($a);
    [$otherCode,$after]=run_wallet_check($b);
    $priced=array_column($issues['priced'],null,'pair');
    verify_wallet_health($bad===2 && $issues['state']==='REVIEW_REQUIRED' &&
        in_array('CASH_MISMATCH',$issues['fixed']['issues'],true) &&
        in_array('HOLDINGS_MISMATCH',$priced[$pair]['issues']??[],true),'Modified wallet not detected.');
    verify_wallet_health($otherCode===$otherOk && $after===$other,'Another owner was affected.');
    verify_wallet_health(acts_paper_wallet_health($db,$a,['acts_user_id'=>$a])===$issues &&
        run_wallet_check($a)===[$bad,$issues],'Read-only check changed the wallet or hid a problem.');
} finally {
    mysqli_execute_query($db,'UPDATE app_paper_wallet SET cash_minor=cash_minor-1 WHERE user=?',[$a]);
    mysqli_execute_query($db,'UPDATE app_priced_wallet SET lots=lots-1 WHERE user=? AND pair=?',[$a,$pair]);
}
mysqli_execute_query($db,'UPDATE app_priced_wallet SET status=100 WHERE user=? AND pair=?',[$a,$pair]);
try {
    [$orphanCode,$orphan]=run_wallet_check($a);
    verify_wallet_health($orphanCode===2 && in_array('PRICED_HISTORY_WITHOUT_WALLET',$orphan['issues'],true),
        'History without an active wallet was missed.');
} finally {
    mysqli_execute_query($db,'UPDATE app_priced_wallet SET status=1 WHERE user=? AND pair=?',[$a,$pair]);
}
verify_wallet_health(run_wallet_check($a)===[$ok,$normal],'Restored fixture not clean.');
echo "PASS: read-only wallet health CLI checks fixed and priced data, reports drift, and isolates accounts.\n";
