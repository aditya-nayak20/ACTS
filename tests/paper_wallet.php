<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || getenv('ACTS_ENV')!=='test' ||
    !preg_match('/\Aacts_test(?:_[a-z0-9_]+)?\z/',(string)getenv('ACTS_DB_NAME'))) { exit(1); }
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/strategy.php';
require __DIR__ . '/../private/services/paper_wallet.php';
function verify_wallet(bool $ok, string $m): void
{
    if (!$ok) { fwrite(STDERR,$m . PHP_EOL); exit(1); }
}
$db = acts_app_db();
$r=mysqli_execute_query($db,"SELECT id,email FROM app_user WHERE email IN ('a@example.invalid','b@example.invalid','c@example.invalid')");
$ids=array_column(mysqli_fetch_all($r,MYSQLI_ASSOC),'id','email');
$a=(int)($ids['a@example.invalid']??0); $b=(int)($ids['b@example.invalid']??0); $admin=(int)($ids['c@example.invalid']??0);
$sa=['acts_user_id'=>$a]; $sb=['acts_user_id'=>$b];
$row=Strategies($db,[])[0]??null; $strategy=(int)($row['id']??0);
verify_wallet(min($a,$b,$admin,$strategy)>0,'Fixture accounts and approved strategy missing.');
verify_wallet(acts_paper_open_wallet($db,$sa) && acts_paper_open_wallet($db,$sa) &&
    acts_paper_open_wallet($db,$sb),'Wallet setup failed.');
verify_wallet(count(PaperLedgers($db,['owner'=>$a]))===1,'Demo wallet funded twice.');
verify_wallet(acts_strategy_action($db,$sa,'enable',$strategy,'250.00'),'Paper strategy not enabled.');
$k=str_repeat('a',32);
verify_wallet(acts_paper_simulate($db,$sa,$strategy,'buy',2,$k)['reason']==='STOPPED_OR_UNVERIFIED','Pause did not block a fill.');
verify_wallet(RiskControlStat($db,1,$admin,0),'Failed to resume fixture paper checks.');
verify_wallet(acts_paper_simulate($db,$sb,$strategy,'buy',1,$k)['reason']==='STRATEGY_UNAPPROVED_OR_DISABLED','Second user inherited approval.');
$buy=acts_paper_simulate($db,$sa,$strategy,'buy',2,$k);
verify_wallet($buy['filled'] && $buy['live']===false,'Demo buy did not fill.');
verify_wallet(acts_paper_simulate($db,$sa,$strategy,'buy',2,$k)['reason']==='ALREADY_SIMULATED','Replay not detected.');
verify_wallet(acts_paper_simulate($db,$sa,$strategy,'buy',3,$k)['reason']==='REQUEST_KEY_CONFLICT','Conflicting key not refused.');
verify_wallet(PaperOrder($db,$b,$k)===null,'Another user read the order.');
verify_wallet(acts_paper_simulate($db,$sa,$strategy,'sell',3,str_repeat('b',32))['reason']==='INSUFFICIENT_PAPER_HOLDINGS','Oversell was allowed.');
verify_wallet(acts_paper_simulate($db,$sa,$strategy,'sell',1,str_repeat('c',32))['filled'],'Demo sell did not fill.');
$w=PaperWallet($db,$a);
verify_wallet((int)$w['cash_minor']===998980 && (int)$w['demo_units']===1 &&
    count(PaperOrders($db,['owner'=>$a]))===2 && count(PaperLedgers($db,['owner'=>$a]))===3,'Ledger and balances do not match fills.');
verify_wallet((int)PaperWallet($db,$b)['cash_minor']===1000000,'Second user cash changed.');
verify_wallet(RiskControlStat($db,0,$admin,1),'Emergency stop failed.');
verify_wallet(acts_paper_simulate($db,$sa,$strategy,'buy',1,str_repeat('d',32))['reason']==='STOPPED_OR_UNVERIFIED','Emergency stop did not prevent new order.');
mysqli_close($db);
echo "PASS: paper funding, buy and sell, order idempotency, oversell, tenant isolation, ledger and emergency stop.\n";
