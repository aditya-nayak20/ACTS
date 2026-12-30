<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { exit(1); }
require __DIR__.'/../private/services/priced_wallet_funding.php';
function funding_expect(bool $ok,string $label): void { if (!$ok) { fwrite(STDERR,$label.PHP_EOL);exit(1); } echo 'PASS: '.$label.PHP_EOL; }
$owner=7;$pair='I-BTC_INR';$id=91;$created=1800000000;$opening=750000;
$wallet=['wallet_id'=>$id,'user'=>$owner,'pair'=>$pair,'wallet_created_at'=>$created,'cash_minor'=>$opening+27,'lots'=>0,
    'receipt_wallet_id'=>$id,'receipt_user'=>$owner,'receipt_status'=>1,'receipt_pair'=>$pair,'receipt_quote'=>'INR',
    'opening_minor'=>$opening,'receipt_created_at'=>$created,'receipt_sha256'=>acts_priced_funding_digest($owner,$id,$pair,'INR',$opening,$created)];
$fills=[];
foreach ([['buy',2,41000000000,820,1,0],['sell',1,42000000000,420,1,410],['sell',1,43000000000,430,1,411]] as $i=>$spec) {
    [$side,$lots,$price,$amount,$fee,$cost]=$spec;
    $fills[]=['id'=>$i+1,'user'=>$owner,'pair'=>$pair,'status'=>4,'created_at'=>$created+$i,'side'=>$side,'lots'=>$lots,
        'close_micros'=>$price,'notional_minor'=>$amount,'fee_minor'=>$fee,'released_cost_minor'=>$cost];
}
$out=acts_priced_funding_evidence($wallet,$fills);
funding_expect($out['state']==='RECORDED_OPENING_RECONCILED'&&$out['opening_minor']===$opening&&!$out['execution_allowed']&&!$out['live'],
    'Non-default principal and weighted partial exits reconcile exactly, never authorize execution');
funding_expect(acts_priced_funding_digest($owner,$id,$pair,'USDT',$opening,$created)===null&&
    acts_priced_funding_digest($owner,$id,$pair,'INR',0,$created)===null,'Invalid currency or principal rejected');
foreach (['receipt_wallet_id'=>92,'receipt_user'=>8,'receipt_pair'=>'I-ETH_INR','receipt_quote'=>'USDT','receipt_created_at'=>$created+1,
    'opening_minor'=>$opening+1,'receipt_status'=>0,'receipt_sha256'=>str_repeat('0',64)] as $key=>$wrong) {
    $out=acts_priced_funding_evidence(array_replace($wallet,[$key=>$wrong]),$fills);
    funding_expect($out['state']==='OPENING_RECEIPT_MISMATCH'&&$out['opening_minor']===null,'Reject changed opening receipt '.$key);
}
foreach (['fee_minor'=>2,'notional_minor'=>821,'released_cost_minor'=>1,'status'=>0,'user'=>8,'pair'=>'I-ETH_INR','created_at'=>$created-1] as $field=>$wrong) {
    $bad=$fills;$bad[0][$field]=$wrong;
    funding_expect(acts_priced_funding_evidence($wallet,$bad)['state']==='RECORDED_OPENING_LEDGER_MISMATCH','Reject malformed fill '.$field);
}
funding_expect(!acts_priced_funding_replay($wallet,array_reverse($fills),$opening),'Unsafe ledger replay ordering rejected');
funding_expect(acts_priced_funding_evidence(array_replace($wallet,['cash_minor'=>$opening+28]),$fills)['state']==='RECORDED_OPENING_LEDGER_MISMATCH',
    'Changed cash detected');
$unattested=array_replace($wallet,array_fill_keys(['receipt_wallet_id','receipt_user','receipt_status','receipt_pair','receipt_quote','opening_minor','receipt_created_at','receipt_sha256'],null),['cash_minor'=>1000027]);
funding_expect(acts_priced_funding_evidence(array_replace($unattested,['receipt_user'=>$owner]),$fills)['state']==='OPENING_RECEIPT_MISMATCH','Partial opening receipt cannot masquerade as absent');
$out=acts_priced_funding_evidence($unattested,$fills);
funding_expect($out['state']==='UNATTESTED_HISTORY_MATCHES_LEGACY_POLICY'&&$out['opening_minor']===null,
    'Legacy reconciles arithmetically but cannot attest or return a verified opening');
$out=acts_priced_funding_evidence(array_replace($unattested,['cash_minor'=>1000028]),$fills);
funding_expect($out['state']==='UNATTESTED_HISTORY_REVIEW_REQUIRED'&&$out['opening_minor']===null,'Unattested mismatch flagged');
funding_expect(!PricedWalletFundingUpdate(null,[])&&!PricedWalletFundingStat(null,7,91,0),'Funding model refuses update and deactivation');
if (($argv[1]??'')!=='--db') { exit(0); }
if (getenv('ACTS_ENV')!=='test'||getenv('ACTS_DB_NAME')!=='acts_test') { exit(1); }
require __DIR__.'/../private/config/db.php';
require_once __DIR__.'/../private/services/priced_paper.php';
$db=acts_app_db();
$ids=array_column(mysqli_fetch_all(mysqli_query($db,"SELECT id,email FROM app_user WHERE email IN
    ('a@example.invalid','b@example.invalid','c@example.invalid')"),MYSQLI_ASSOC),'id','email');
$a=(int)($ids['a@example.invalid']??0);$b=(int)($ids['b@example.invalid']??0);$admin=(int)($ids['c@example.invalid']??0);
$report=acts_priced_funding_report($db,$a,['acts_user_id'=>$a]);
funding_expect($report['state']==='RECORDED_AND_RECONCILED'&&count($report['wallets'])===2&&!$report['drawdown_enforced'],
    'Actual paper lifecycle committed both opening receipts and all fees/fills replay');
$capital=array_column($report['wallets'],'opening_minor','pair');
funding_expect($capital===['B-BTC_USDT'=>100000,'I-BTC_INR'=>1000000],'Quote-specific recorded virtual capital');
funding_expect(acts_priced_funding_report($db,$b)['state']==='NO_PRICED_WALLETS','Other account has no leaked funding receipt');
$denied=false;try { acts_priced_funding_report($db,$a,['acts_user_id'=>$b]); } catch (InvalidArgumentException $e) { $denied=true; }
funding_expect($denied,'Signed-in scope rejects another owner');
$pair='I-FUNDTEST_INR';
mysqli_begin_transaction($db);
try {
    PricedWalletNew($db,['owner'=>$a,'pair'=>$pair,'opening_cash'=>777777]);
    $wid=(int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT id FROM app_priced_wallet WHERE user=? AND pair=?',[$a,$pair]))[0];
    $r=PricedWalletFunding($db,$a,$wid);
    funding_expect($r!==null&&(int)$r['opening_minor']===777777&&PricedWalletFunding($db,$b,$wid)===null,
        'Model records exact opening actually inserted, not the global fixed amount');
} finally { mysqli_rollback($db); }
funding_expect(PricedWallet($db,$a,$pair)===null&&PricedWalletFunding($db,$a,$wid)===null,'Uncommitted wallet and receipt both roll back');
$existing=(int)mysqli_fetch_row(mysqli_execute_query($db,"SELECT id FROM app_priced_wallet WHERE user=? AND pair='I-BTC_INR'",[$a]))[0];
$receipt=PricedWalletFunding($db,$a,$existing);
try {
    mysqli_execute_query($db,'UPDATE app_priced_wallet_funding SET receipt_sha256=? WHERE user=? AND wallet_id=?',[str_repeat('0',64),$a,$existing]);
    $bad=acts_priced_funding_report($db,$a);
    $states=array_column($bad['wallets'],'state','pair');
    funding_expect($bad['state']==='REVIEW_REQUIRED'&&$states['I-BTC_INR']==='OPENING_RECEIPT_MISMATCH'&&
        $states['B-BTC_USDT']==='RECORDED_OPENING_RECONCILED','Stored receipt corruption detected without changing other wallet');
} finally { mysqli_execute_query($db,'UPDATE app_priced_wallet_funding SET receipt_sha256=? WHERE user=? AND wallet_id=?',[$receipt['receipt_sha256'],$a,$existing]); }
funding_expect(acts_priced_funding_report($db,$a)===$report,'Read-only audit repeat stable and restored fixture matches');
// Force only the append operation to fail; no old db table is changed.
$strategy=(int)mysqli_fetch_row(mysqli_query($db,"SELECT id FROM app_strategy WHERE strategy_key='DEMO_PAPER' AND status=11 LIMIT 1"))[0];
$market=[['pair'=>$pair,'status'=>'active','target_currency_short_name'=>'FUNDTEST','base_currency_short_name'=>'INR']];
$now=1800000000000;$candle=['time'=>$now-60000,'open'=>'40000.00','high'=>'40000.00','low'=>'40000.00','close'=>'40000.00','volume'=>'1'];
$fixture=static fn(string $kind,array $q):array=>$kind==='markets'?$market:[$candle];
funding_expect(RiskControlStat($db,1,$admin,0),'Fixture resumes paper only');
try {
    mysqli_query($db,'CREATE TEMPORARY TABLE app_priced_wallet_funding (dummy INT)');
    $failure=acts_priced_paper_trade($db,['acts_user_id'=>$a],$strategy,$pair,1,str_repeat('7',32),'buy',$fixture,$now);
    funding_expect($failure['reason']==='SIMULATOR_UNAVAILABLE'&&PricedWallet($db,$a,$pair)===null&&
        PricedFill($db,$a,str_repeat('7',32))===null,'Actual settlement rolls back new wallet and fill if receipt append fails');
} finally { mysqli_query($db,'DROP TEMPORARY TABLE IF EXISTS app_priced_wallet_funding');RiskControlStat($db,0,$admin,1); }
funding_expect(acts_priced_funding_report($db,$a)===$report,'Receipt failure changed no committed funding evidence');
mysqli_close($db);
