<?php
declare(strict_types=1);
require __DIR__.'/../private/services/paper_drawdown.php';
require_once __DIR__.'/../private/services/paper_drawdown_optin.php';
function bootstrap_expect(bool $ok,string $label): void { if (!$ok) { throw new RuntimeException($label); } echo "PASS: $label\n"; }
$epoch=1800000000;$sha=acts_drawdown_bootstrap_digest(7,'USDT',$epoch,50000,500);
$row=['user'=>7,'status'=>1,'created_at'=>$epoch,'modified_at'=>$epoch,'by'=>7,'quote'=>'USDT','opening_policy_minor'=>50000,
    'drawdown_cap_bps'=>500,'approval_sha256'=>$sha];
bootstrap_expect($sha!==null&&acts_drawdown_bootstrap_record($row,7,'USDT',$epoch)!==null,'Canonical approval binds exact owner, quote, timestamp and policy');
bootstrap_expect(acts_drawdown_bootstrap_record($row,8,'USDT',$epoch)===null&&acts_drawdown_bootstrap_record($row,7,'INR',$epoch)===null,
    'Wrong owner or currency cannot claim approval');
bootstrap_expect(acts_drawdown_bootstrap_record($row,7,'USDT',$epoch-1)===null&&
    acts_drawdown_bootstrap_record(array_replace($row,['opening_policy_minor'=>60000]),7,'USDT',$epoch)===null&&
    acts_drawdown_bootstrap_record(array_replace($row,['modified_at'=>$epoch+1]),7,'USDT',$epoch+1)===null,
    'Future record, tampered policy and historical reset rejected');
bootstrap_expect(acts_drawdown_bootstrap_digest(7,'USDT',$epoch,100001,500)===null&&
    acts_drawdown_bootstrap_digest(7,'USDT',$epoch,50000,1001)===null&&
    !PaperDrawdownBootstrapUpdate(null,[])&&!PaperDrawdownBootstrapStat(null,1,0),'Safety ceilings and immutable model');
$po=acts_drawdown_pristine_optin_digest(7,'USDT',$epoch,$sha,500);
$por=['user'=>7,'status'=>1,'created_at'=>$epoch,'modified_at'=>$epoch,'by'=>7,'quote'=>'USDT','bootstrap_sha256'=>$sha,'cap_bps'=>500,'optin_sha256'=>$po];
bootstrap_expect($po!==null&&acts_drawdown_pristine_optin_record($por,7,'USDT',$epoch)!==null&&
    acts_drawdown_pristine_optin_record($por,8,'USDT',$epoch)===null&&acts_drawdown_pristine_optin_record($por,7,'INR',$epoch)===null&&
    acts_drawdown_pristine_optin_record(array_replace($por,['cap_bps'=>499]),7,'USDT',$epoch)===null&&
    !PaperDrawdownPristineOptinUpdate(null,[])&&!PaperDrawdownPristineOptinStat(null,1,0),'Separate pristine opt-in digest and immutability');
if (($argv[1]??'')!=='--db') { exit(0); }
if (PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='test'||getenv('ACTS_DB_NAME')!=='acts_test') { exit(1); }
require __DIR__.'/../private/config/db.php';
require_once __DIR__.'/../private/services/strategy.php';
$db=acts_app_db();
$owner=UserNew($db,['email'=>'pristine-bootstrap@example.invalid','display_name'=>'Pristine baseline fixture','role'=>'user','password_hash'=>password_hash(bin2hex(random_bytes(20)),PASSWORD_BCRYPT)]);
$admin=(int)mysqli_fetch_row(mysqli_query($db,"SELECT id FROM app_user WHERE email='c@example.invalid'"))[0];
$strategy=(int)mysqli_fetch_row(mysqli_query($db,"SELECT id FROM app_strategy WHERE strategy_key='DEMO_PAPER' AND version=1"))[0];
$session=['acts_user_id'=>$owner];$pair='I-BOOTSTRAP_INR';$now=1800000000000;
$authorize=static fn(string $quote='INR',bool $confirm=true):array=>acts_drawdown_bootstrap_authorize($db,$session,$quote,$confirm);
$opt=static fn(string $quote='INR',bool $confirm=true):array=>acts_drawdown_pristine_optin_authorize($db,$session,$quote,$confirm);
$optCurrent=static fn(string $quote='INR'):array=>acts_drawdown_pristine_optin_current($db,$owner,$quote);
$report=static function(string $quote='INR') use($db,$owner):array {
    mysqli_query($db,'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    mysqli_begin_transaction($db,MYSQLI_TRANS_START_READ_ONLY|MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
    try { $out=acts_funded_equity_report($db,$owner,$quote);mysqli_commit($db);return $out; }
    catch(Throwable $e) { mysqli_rollback($db);throw $e; }
};
bootstrap_expect($owner>0&&$report()['baseline_state']==='UNFUNDED_NO_BASELINE'&&PaperDrawdownBootstraps($db,$owner)===[],'New owner has no silent consent or baseline');
bootstrap_expect($authorize('INR',false)['state']==='DENIED'&&acts_drawdown_bootstrap_authorize($db,[],'INR',true)['state']==='DENIED'&&
    $authorize('BTC')['state']==='DENIED'&&PaperDrawdownBootstraps($db,$owner)===[],'Explicit consent, authenticated owner and supported quote required');
bootstrap_expect(RiskControlStat($db,1,$admin,0)&&$authorize()['state']==='PAPER_PAUSE_REQUIRED_OR_DENIED'&&
    PaperDrawdownBootstraps($db,$owner)===[]&&RiskControlStat($db,0,$admin,1),'Cannot authorize while paper entries open');
bootstrap_expect(acts_priced_funding_save($db,$session,'INR',50000)&&acts_strategy_action($db,$session,'enable',$strategy,'100.00'),'Dynamic prospective policy and approved strategy configured separately');
bootstrap_expect($opt('INR',false)['state']==='DENIED'&&$opt()['state']==='PRISTINE_OPTIN_EVIDENCE_REVIEW_REQUIRED'&&
    PaperDrawdownPristineOptin($db,$owner,'INR')===null,'No pre-entry opt-in before baseline authorization');
$r=$authorize();
$record=PaperDrawdownBootstrap($db,$owner,'INR');
bootstrap_expect($r['state']==='PRISTINE_BOOTSTRAP_AUTHORIZED'&&!$r['guard_ready']&&!$r['execution_allowed']&&!$r['live']&&
    $record!==null&&(int)$record['opening_policy_minor']===50000&&(int)$record['drawdown_cap_bps']===acts_paper_rule_current($db,$owner,'INR')['max_drawdown_bps'],
    'Explicit paused approval saves exact dynamic policy audit values only');
$pre=$opt();
bootstrap_expect($pre['state']==='PRISTINE_OPTIN_EMPTY_MONITOR_ONLY'&&!$pre['guard_ready']&&!$pre['execution_allowed']&&!$pre['live']&&
    $pre['record']['bootstrap_sha256']===$record['approval_sha256']&&$pre['record']['cap_bps']===(int)$record['drawdown_cap_bps']&&
    $opt()===$pre&&$optCurrent()===$pre&&PaperDrawdownPristineOptin($db,$owner,'USDT')===null&&
    PaperDrawdownPristineOptin($db,$admin,'INR')===null,'Explicit pre-entry opt-in is immutable and owner/quote isolated');
bootstrap_expect(acts_drawdown_optin_authorize($db,$session,'INR',true)['state']==='PRISTINE_OPTIN_ALREADY_EXISTS_REVIEW'&&
    PaperDrawdownOptin($db,$owner,'INR')===null,'No second sampled opt-in can overwrite a pristine readiness declaration');
$empty=$report();
bootstrap_expect($empty['state']==='PRISTINE_SCOPE_UNFUNDED'&&$empty['baseline_state']==='AUTHORIZED_PRISTINE_UNFUNDED'&&
    $empty['current_principal_minor']===null&&$empty['adjusted_sampled_peak_minor']===null&&
    PricedWalletFundings($db,['owner'=>$owner])===[]&&PaperEquitySnapshots($db,$owner,'INR')===[]&&
    PaperEquityEvidences($db,$owner,'INR')===[]&&!$empty['guard_ready'],'Approval fabricates no wallet, opening principal, equity or peak');
bootstrap_expect($authorize()['state']==='ALREADY_AUTHORIZED'&&PaperDrawdownBootstrap($db,$owner,'INR')===$record&&
    PaperDrawdownBootstrap($db,$admin,'INR')===null&&$report('USDT')['baseline_state']==='UNFUNDED_NO_BASELINE','Repeat is idempotent and owner/quote isolated');
bootstrap_expect(acts_priced_funding_save($db,$session,'INR',65000)&&PaperDrawdownBootstrap($db,$owner,'INR')===$record,
    'Future settings can change without rewriting approval');
$catalog=[['pair'=>$pair,'status'=>'active','target_currency_short_name'=>'BOOTSTRAP','base_currency_short_name'=>'INR']];
$src=static fn(int $time,string $price):callable=>static fn(string $kind,array $q):array=>$kind==='markets'?$catalog:[
    ['time'=>$time-60000,'open'=>$price,'high'=>$price,'low'=>$price,'close'=>$price,'volume'=>'1']];
bootstrap_expect(RiskControlStat($db,1,$admin,0)&&acts_priced_paper_buy($db,$session,$strategy,$pair,1,bin2hex(random_bytes(16)),$src($now,'40000.00'),$now)['filled']&&
    acts_priced_wallet_opening(PricedWallet($db,$owner,$pair))===65000&&
    $report()['baseline_state']==='AUTHORIZED_BASELINE_AWAITING_SAMPLES'&&$optCurrent()['state']==='PRISTINE_OPTIN_AWAITING_VERIFIED_SAMPLE','First actual virtual opening follows approval, uses current DB setting and immutable receipt');
$bar=acts_history_bar($pair,'1m',['open_time_ms'=>$now-60000,'open'=>'40000.00','high'=>'40000.00','low'=>'40000.00','close'=>'40000.00','volume'=>'1'],$now);
bootstrap_expect($bar!==null&&CandleHistoryNew($db,$bar)&&acts_paper_capture_equity($db,$session,'INR',$now)['state']==='CAPTURED'&&
    ($first=$report())['state']==='RECORDED_SAMPLES_VERIFIED'&&$first['baseline_state']==='AUTHORIZED_PRISTINE_BASELINE_SAMPLED_ONLY'&&
    $first['current_principal_minor']===65000&&!$first['guard_ready']&&$optCurrent()['state']==='PRISTINE_OPTIN_SAMPLED_MONITOR_ONLY'&&$optCurrent()['record']===$pre['record'],'Verified actual first sample remains monitoring-only');
try {
    mysqli_execute_query($db,'UPDATE app_paper_drawdown_bootstrap SET approval_sha256=? WHERE user=? AND quote=\'INR\'',[str_repeat('0',64),$owner]);
    bootstrap_expect(acts_drawdown_bootstrap_current($db,$owner,'INR')['state']==='BOOTSTRAP_RECORD_REVIEW_REQUIRED'&&
        $report()['baseline_state']==='BOOTSTRAP_RECORD_REVIEW_REQUIRED'&&$optCurrent()['state']==='PRISTINE_OPTIN_REVIEW_REQUIRED','Changed approval rejected instead of resetting it');
} finally {
    mysqli_execute_query($db,'UPDATE app_paper_drawdown_bootstrap SET approval_sha256=? WHERE user=? AND quote=\'INR\'',[$record['approval_sha256'],$owner]);
}
$fill=mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT id,created_at FROM app_priced_fill WHERE user=? AND pair=? LIMIT 1',[$owner,$pair]));
try {
    mysqli_execute_query($db,'UPDATE app_priced_fill SET created_at=? WHERE id=?',[(int)$record['created_at']-1,$fill['id']]);
    bootstrap_expect(acts_drawdown_bootstrap_current($db,$owner,'INR')['state']==='PREAPPROVAL_HISTORY_REVIEW_REQUIRED','Preapproval historical activity detected');
} finally { mysqli_execute_query($db,'UPDATE app_priced_fill SET created_at=? WHERE id=?',[$fill['created_at'],$fill['id']]); }
try {
    mysqli_execute_query($db,"UPDATE app_paper_drawdown_pristine_optin SET cap_bps=cap_bps-1 WHERE user=? AND quote='INR'",[$owner]);
    bootstrap_expect($optCurrent()['state']==='PRISTINE_OPTIN_REVIEW_REQUIRED','Tampered pristine record cannot be accepted');
} finally { mysqli_execute_query($db,"UPDATE app_paper_drawdown_pristine_optin SET cap_bps=cap_bps+1 WHERE user=? AND quote='INR'",[$owner]); }
bootstrap_expect($report()===$first&&$optCurrent()['record']===$pre['record'],'Restoration confirms prior approval and samples unchanged');
bootstrap_expect(acts_priced_paper_trade($db,$session,$strategy,$pair,1,bin2hex(random_bytes(16)),'sell',$src($now+60000,'40000.00'),$now+60000)['filled']&&
    RiskControlStat($db,0,$admin,1),'Normal existing protective/manual settlement remains unaffected');
bootstrap_expect($authorize()['state']==='ALREADY_AUTHORIZED'&&PaperDrawdownBootstrap($db,$owner,'INR')===$record&&
    $authorize('USDT')['state']==='PRISTINE_BOOTSTRAP_AUTHORIZED','New quote may be pristine; existing approval cannot be re-created');
$legacy=(int)mysqli_fetch_row(mysqli_query($db,"SELECT id FROM app_user WHERE email='all-equity-history@example.invalid'"))[0];
bootstrap_expect($legacy>0&&acts_drawdown_bootstrap_authorize($db,['acts_user_id'=>$legacy],'INR',true)['state']==='EXISTING_HISTORY_REVIEW_REQUIRED'&&
    PaperDrawdownBootstrap($db,$legacy,'INR')===null&&acts_drawdown_pristine_optin_authorize($db,['acts_user_id'=>$legacy],'INR',true)['state']==='PRISTINE_OPTIN_EVIDENCE_REVIEW_REQUIRED'&&
    acts_drawdown_bootstrap_authorize($db,['acts_user_id'=>$legacy],'USDT',true)['state']==='EXISTING_HISTORY_REVIEW_REQUIRED',
    'Existing funded or preview-only legacy histories cannot be retroactively approved');
mysqli_close($db);
