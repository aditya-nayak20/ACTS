<?php
declare(strict_types=1);
require __DIR__.'/../private/services/paper_drawdown.php';
function funded_expect(bool $ok,string $label): void { if (!$ok) { throw new RuntimeException($label); } echo "PASS: $label\n"; }
funded_expect(!PaperEquityEvidenceUpdate(null,[])&&!PaperEquityEvidenceStat(null,1,0),'Evidence is append-only');
$funding=['X'=>['wallet'=>['cash_minor'=>1,'lots'=>0],'identity'=>[1,'X',1,1,str_repeat('a',64)],'fills'=>[]]];
$scope=['wallet_count'=>1,'wallet_set'=>str_repeat('b',64),'bucket_ms'=>1800000000000,'equity_minor'=>1,
    'marks'=>['X'=>['cash'=>1,'lots'=>0,'price'=>0,'fetched'=>0]]];
$built=acts_funded_equity_build(1,'INR',$scope,$funding,1800000000000);
funded_expect($built!==null&&$built['principal_minor']===1&&strlen($built['evidence_sha256'])===64,'Canonical sample binds principal');
funded_expect(acts_funded_equity_build(1,'INR',array_replace($scope,['equity_minor'=>2]),$funding,1800000000000)===null&&
    acts_funded_equity_build(1,'INR',$scope,[],1800000000000)===null,'Missing members or incorrect total cannot create evidence');
if (($argv[1]??'')!=='--db') { exit(0); }
if (PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='test'||getenv('ACTS_DB_NAME')!=='acts_test') { exit(1); }
require __DIR__.'/../private/config/db.php';
require_once __DIR__.'/../private/services/strategy.php';
$db=acts_app_db();
$owner=UserNew($db,['email'=>'funded-equity@example.invalid','display_name'=>'Equity proof fixture','role'=>'user','password_hash'=>password_hash(bin2hex(random_bytes(20)),PASSWORD_BCRYPT)]);
$admin=(int)mysqli_fetch_row(mysqli_query($db,"SELECT id FROM app_user WHERE email='c@example.invalid'"))[0];
$strategy=(int)mysqli_fetch_row(mysqli_query($db,"SELECT id FROM app_strategy WHERE strategy_key='DEMO_PAPER' AND version=1"))[0];
$session=['acts_user_id'=>$owner];$pairs=['I-EQUITYA_INR','I-EQUITYB_INR'];$now=1800000000000;
$catalog=[];foreach ($pairs as $i=>$pair) { $catalog[]=['pair'=>$pair,'status'=>'active','target_currency_short_name'=>'EQUITY'.chr(65+$i),'base_currency_short_name'=>'INR']; }
$src=static fn(int $time,string $price):callable=>static fn(string $kind,array $q):array=>$kind==='markets'?$catalog:[
    ['time'=>$time-60000,'open'=>$price,'high'=>$price,'low'=>$price,'close'=>$price,'volume'=>'1']];
$saveBar=static function(string $pair,int $time,string $price) use($db):bool {
    $bar=acts_history_bar($pair,'1m',['open_time_ms'=>$time-60000,'open'=>$price,'high'=>$price,'low'=>$price,'close'=>$price,'volume'=>'1'],$time);
    return $bar!==null&&CandleHistoryNew($db,$bar);
};
$report=static fn():array=>acts_funded_equity_report($db,$owner,'INR');
funded_expect($owner>0&&acts_strategy_action($db,$session,'enable',$strategy,'100.00')&&
    acts_priced_funding_save($db,$session,'INR',50000)&&RiskControlStat($db,1,$admin,0),'Owner-specific paper fixture');
funded_expect(acts_priced_paper_buy($db,$session,$strategy,$pairs[0],1,bin2hex(random_bytes(16)),$src($now,'40000.00'),$now)['filled']&&
    $report()['state']==='BASELINE_REQUIRED'&&$saveBar($pairs[0],$now,'40000.00'),'No fabricated previous sample');
funded_expect(acts_paper_capture_equity($db,$session,'INR',$now)['state']==='CAPTURED'&&
    acts_paper_capture_equity($db,$session,'INR',$now+1000)['state']==='ALREADY_CAPTURED'&&
    count(PaperEquityEvidences($db,$owner,'INR'))===1,'Atomic snapshot and evidence, no duplicate');
$first=$report();
funded_expect($first['state']==='RECORDED_SAMPLES_VERIFIED'&&$first['current_principal_minor']===50000&&
    $first['adjusted_sampled_peak_minor']===50000&&$first['baseline_state']==='FILLS_BEFORE_FIRST_SAMPLE_REVIEW_REQUIRED'&&!$first['guard_ready']&&!$first['live'],'First verified realized sample, no execution authorization');
$secondTime=$now+60000;
funded_expect($saveBar($pairs[0],$secondTime,'50000.00')&&acts_paper_capture_equity($db,$session,'INR',$secondTime)['state']==='CAPTURED'&&
    $report()['adjusted_sampled_peak_minor']===50099,'Verified historical gain retained');
funded_expect(RiskControlStat($db,0,$admin,1)&&acts_priced_funding_save($db,$session,'INR',65000)&&RiskControlStat($db,1,$admin,0),'Future capital changed only while paused');
$third=$now+120000;
funded_expect(acts_priced_paper_buy($db,$session,$strategy,$pairs[1],1,bin2hex(random_bytes(16)),$src($third,'40000.00'),$third)['filled']&&
    $saveBar($pairs[0],$third,'40000.00')&&$saveBar($pairs[1],$third,'40000.00')&&
    acts_paper_capture_equity($db,$session,'INR',$third)['state']==='CAPTURED','Second wallet with distinct opening principal captured');
$out=$report();
funded_expect($out['state']==='RECORDED_SAMPLES_VERIFIED'&&$out['verified_samples']===3&&$out['current_principal_minor']===115000&&
    $out['adjusted_sampled_peak_minor']===115099,'New funding preserves normalized old peak rather than resetting it');
funded_expect(PaperEquityEvidence($db,$admin,'INR',$now)===null&&PaperEquityEvidences($db,$owner,'USDT')===[],'Owner/quote isolation');
$prior=PaperEquityEvidence($db,$owner,'INR',$secondTime);
try {
    mysqli_execute_query($db,'UPDATE app_paper_equity_evidence SET evidence_sha256=? WHERE user=? AND quote=\'INR\' AND bucket_ms=?',[str_repeat('0',64),$owner,$secondTime]);
    funded_expect($report()['state']==='HISTORICAL_EVIDENCE_REVIEW_REQUIRED','Changed historical evidence rejected');
} finally {
    mysqli_execute_query($db,'UPDATE app_paper_equity_evidence SET evidence_sha256=? WHERE user=? AND quote=\'INR\' AND bucket_ms=?',[$prior['evidence_sha256'],$owner,$secondTime]);
}
try {
    mysqli_execute_query($db,'UPDATE app_paper_equity_snapshot SET equity_minor=equity_minor+1 WHERE user=? AND quote=\'INR\' AND bucket_ms=?',[$owner,$now]);
    funded_expect($report()['state']==='HISTORICAL_EVIDENCE_REVIEW_REQUIRED','Changed historical sample total rejected');
} finally { mysqli_execute_query($db,'UPDATE app_paper_equity_snapshot SET equity_minor=equity_minor-1 WHERE user=? AND quote=\'INR\' AND bucket_ms=?',[$owner,$now]); }
try {
    mysqli_execute_query($db,'UPDATE app_priced_wallet_funding SET receipt_sha256=? WHERE user=? AND pair=?',[str_repeat('0',64),$owner,$pairs[0]]);
    funded_expect($report()['state']==='FUNDING_REVIEW_REQUIRED','Changed current funding receipt cannot reset history');
} finally { 
    $w=PricedWallet($db,$owner,$pairs[0]);
    $sha=acts_priced_funding_digest($owner,(int)$w['wallet_id'],$w['pair'],'INR',50000,(int)$w['wallet_created_at']);
    mysqli_execute_query($db,'UPDATE app_priced_wallet_funding SET receipt_sha256=? WHERE user=? AND pair=?',[$sha,$owner,$pairs[0]]);
}
funded_expect($report()===$out,'Restored evidence is stable');
$fourth=$now+180000;
funded_expect($saveBar($pairs[0],$fourth,'40000.00')&&$saveBar($pairs[1],$fourth,'40000.00'),'New marks available for rollback test');
try {
    mysqli_query($db,'CREATE TEMPORARY TABLE app_paper_equity_evidence (dummy INT)');
    funded_expect(acts_paper_capture_equity($db,$session,'INR',$fourth)['state']==='REVIEW_REQUIRED'&&PaperEquitySnapshot($db,$owner,'INR',$fourth)===null,
        'Evidence append failure rolls back snapshot');
} finally { mysqli_query($db,'DROP TEMPORARY TABLE IF EXISTS app_paper_equity_evidence'); }
// Insert one old preview-only record for this isolated test; never backfill it.
funded_expect(PaperEquitySnapshotNew($db,$owner,'INR',['bucket_ms'=>$fourth,'wallet_set'=>str_repeat('f',64),'wallet_count'=>2,'equity_minor'=>1])&&
    $report()['state']==='LEGACY_OR_MISSING_EVIDENCE_REVIEW_REQUIRED'&&
    acts_paper_capture_equity($db,$session,'INR',$fourth)['state']==='ALREADY_CAPTURED'&&PaperEquityEvidence($db,$owner,'INR',$fourth)===null,
    'Earlier incomplete sample remains review-required, not silently re-created');
funded_expect(acts_priced_paper_trade($db,$session,$strategy,$pairs[0],1,bin2hex(random_bytes(16)),'sell',$src($fourth,'40000.00'),$fourth)['filled']&&
    RiskControlStat($db,0,$admin,1),'New monitoring evidence never blocks existing exit or changes Live');
mysqli_close($db);
