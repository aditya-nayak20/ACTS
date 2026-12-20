<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || getenv('ACTS_ENV')!=='test' ||
    !preg_match('/\Aacts_test(?:_[a-z0-9_]+)?\z/',(string)getenv('ACTS_DB_NAME'))) { exit(1); }
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/strategy.php';
require __DIR__ . '/../private/services/paper_wallet.php';
function verify_reconcile(bool $ok,string $m): void
{
    if (!$ok) { fwrite(STDERR,$m . PHP_EOL); exit(1); }
}
$db=acts_app_db();
$r=mysqli_execute_query($db,"SELECT id,email FROM app_user WHERE email IN ('a@example.invalid','b@example.invalid','c@example.invalid')");
$ids=array_column(mysqli_fetch_all($r,MYSQLI_ASSOC),'id','email');
$a=(int)($ids['a@example.invalid']??0); $b=(int)($ids['b@example.invalid']??0); $admin=(int)($ids['c@example.invalid']??0);
$strategy=(int)(Strategies($db,[])[0]['id']??0);
verify_reconcile(min($a,$b,$admin,$strategy)>0,'Fixture identities missing.');
$report=acts_paper_reconcile($db,$a,PaperWallet($db,$a));
verify_reconcile($report['matched'] && $report['orders_checked']===2,'Expected a matching wallet with two fills.');
verify_reconcile(acts_paper_reconcile($db,$b,PaperWallet($db,$b))['matched'],'Other user wallet failed check.');
verify_reconcile(RiskControlStat($db,1,$admin,0),'Failed to open isolated test paper control.');
/* Intentionally perturb one DB value only in the disposable CI database. */
mysqli_execute_query($db,'UPDATE app_paper_wallet SET cash_minor=cash_minor+1 WHERE user=?',[$a]);
$report=acts_paper_reconcile($db,$a,PaperWallet($db,$a));
verify_reconcile(!$report['matched'] && in_array('CASH_MISMATCH',$report['issues'],true),'Balance mismatch was missed.');
$blocked=acts_paper_simulate($db,['acts_user_id'=>$a],$strategy,'buy',1,str_repeat('e',32));
verify_reconcile(!$blocked['filled'] && $blocked['reason']==='PAPER_LEDGER_MISMATCH' &&
    count(PaperOrders($db,['owner'=>$a]))===2,'Simulator did not fail closed.');
verify_reconcile(acts_paper_reconcile($db,$b,PaperWallet($db,$b))['matched'],'Mismatch leaked across owners.');
mysqli_execute_query($db,'UPDATE app_paper_wallet SET cash_minor=cash_minor-1 WHERE user=?',[$a]);
/* A wrong ledger entry is detected even if aggregate cash is also adjusted to match it. */
mysqli_execute_query($db,"UPDATE app_paper_ledger SET cash_delta_minor=cash_delta_minor+1
    WHERE user=? AND entry_key=?",[$a,str_repeat('a',32)]);
mysqli_execute_query($db,'UPDATE app_paper_wallet SET cash_minor=cash_minor+1 WHERE user=?',[$a]);
$report=acts_paper_reconcile($db,$a,PaperWallet($db,$a));
verify_reconcile($report['issues']===['ORDER_LEDGER_MISMATCH'],'Order-to-ledger shift with matching totals was missed.');
mysqli_execute_query($db,"UPDATE app_paper_ledger SET cash_delta_minor=cash_delta_minor-1
    WHERE user=? AND entry_key=?",[$a,str_repeat('a',32)]);
mysqli_execute_query($db,'UPDATE app_paper_wallet SET cash_minor=cash_minor-1 WHERE user=?',[$a]);
verify_reconcile(acts_paper_reconcile($db,$a,PaperWallet($db,$a))['matched'],'Fixture reset did not reconcile.');
verify_reconcile(RiskControlStat($db,0,$admin,1),'Restore test stop failed.');
mysqli_close($db);
echo "PASS: paper reconciliation matches normal settlement, blocks tampered balances and catches incorrect order ledger entries.\n";
