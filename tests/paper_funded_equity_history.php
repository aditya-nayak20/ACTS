<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='test'||getenv('ACTS_DB_NAME')!=='acts_test') { exit(1); }
require __DIR__.'/../private/config/db.php';
require_once __DIR__.'/../private/services/paper_drawdown.php';
require_once __DIR__.'/../private/services/strategy.php';
function history_expect(bool $ok,string $label): void { if (!$ok) { throw new RuntimeException($label); } echo "PASS: $label\n"; }
$db=acts_app_db();
$owner=UserNew($db,['email'=>'all-equity-history@example.invalid','display_name'=>'All-history equity fixture','role'=>'user','password_hash'=>password_hash(bin2hex(random_bytes(20)),PASSWORD_BCRYPT)]);
$admin=(int)mysqli_fetch_row(mysqli_query($db,"SELECT id FROM app_user WHERE email='c@example.invalid'"))[0];
$strategy=(int)mysqli_fetch_row(mysqli_query($db,"SELECT id FROM app_strategy WHERE strategy_key='DEMO_PAPER' AND version=1"))[0];
$session=['acts_user_id'=>$owner];$pair='I-EQUITYHISTORY_INR';$now=1800000000000;
$report=static function(string $quote='INR') use($db,$owner):array {
    mysqli_query($db,'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    mysqli_begin_transaction($db,MYSQLI_TRANS_START_READ_ONLY|MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
    try { $out=acts_funded_equity_report($db,$owner,$quote);mysqli_commit($db);return $out; }
    catch(Throwable $e) { mysqli_rollback($db);throw $e; }
};
history_expect($owner>0&&$report()['state']==='PRISTINE_SCOPE_UNFUNDED'&&!$report()['guard_ready']&&
    $report()['current_principal_minor']===null,'Untouched scope identified without fabricating funding or authorization');
history_expect(PaperEquitySnapshotNew($db,$owner,'USDT',['bucket_ms'=>$now,'wallet_set'=>str_repeat('f',64),'wallet_count'=>1,'equity_minor'=>1])&&
    $report('USDT')['state']==='HISTORY_WITHOUT_ATTESTED_WALLETS_REVIEW_REQUIRED'&&$report()['state']==='PRISTINE_SCOPE_UNFUNDED',
    'Prior historical record prevents empty bootstrap and is quote-isolated');
$catalog=[['pair'=>$pair,'status'=>'active','target_currency_short_name'=>'EQUITYHISTORY','base_currency_short_name'=>'INR']];
$src=static fn(int $time,string $price):callable=>static fn(string $kind,array $q):array=>$kind==='markets'?$catalog:[
    ['time'=>$time-60000,'open'=>$price,'high'=>$price,'low'=>$price,'close'=>$price,'volume'=>'1']];
history_expect(acts_strategy_action($db,$session,'enable',$strategy,'100.00')&&acts_priced_funding_save($db,$session,'INR',50000)&&
    RiskControlStat($db,1,$admin,0)&&acts_priced_paper_buy($db,$session,$strategy,$pair,1,bin2hex(random_bytes(16)),$src($now,'40000.00'),$now)['filled'],
    'Genuine owner-scoped paper entry fixture');
$peakTime=$now+60000;
$bar=acts_history_bar($pair,'1m',['open_time_ms'=>$peakTime-60000,'open'=>'50000.00','high'=>'50000.00','low'=>'50000.00','close'=>'50000.00','volume'=>'1'],$peakTime);
history_expect($bar!==null&&CandleHistoryNew($db,$bar)&&acts_paper_capture_equity($db,$session,'INR',$peakTime)['state']==='CAPTURED'&&
    $report()['adjusted_sampled_peak_minor']===50099,'First independently verified historical peak');
$next=$peakTime+60000;
history_expect(acts_priced_paper_trade($db,$session,$strategy,$pair,1,bin2hex(random_bytes(16)),'sell',$src($next,'40000.00'),$next)['filled']&&
    RiskControlStat($db,0,$admin,1),'Exited position and paused paper entries normally');
// CI-only exact, monotonically timestamped sample fixture. No production
// backfill: all rows are appended in a single owner-locked transaction using
// the real reconciled closed position and canonical evidence model.
mysqli_begin_transaction($db);
try {
    mysqli_fetch_assoc(mysqli_query($db,"SELECT status FROM app_risk_control WHERE user=0 AND control_key='paper_entries' FOR UPDATE"));
    history_expect(acts_paper_lock_identity($db,$owner),'Fixture uses existing account lock');
    $scope=acts_paper_equity_scope($db,$owner,'INR',$next);$population=acts_funded_equity_population($db,$owner,'INR');
    history_expect($scope!==null&&$population!==null&&$scope['equity_minor']===49998,'Verified closed-position cash from real settlement');
    for ($i=1;$i<=2050;$i++) {
        $t=$peakTime+$i*60000;$scope['bucket_ms']=$t;
        $proof=acts_funded_equity_build($owner,'INR',$scope,$population,$t);
        if ($proof===null||!PaperEquitySnapshotNew($db,$owner,'INR',$scope)||!PaperEquityEvidenceNew($db,$owner,'INR',$proof)) { throw new RuntimeException('Fixture append failed'); }
    }
    mysqli_commit($db);
} catch(Throwable $e) { mysqli_rollback($db);throw $e; }
$all=$report();
history_expect($all['state']==='RECORDED_SAMPLES_VERIFIED'&&$all['verified_samples']===2051&&$all['adjusted_sampled_peak_minor']===50099&&
    $all['baseline_state']==='FILLS_BEFORE_FIRST_SAMPLE_REVIEW_REQUIRED'&&!$all['guard_ready']&&!$all['live'],
    'All 2,051 proof rows verified; peak older than old 2,000-row boundary retained, no bootstrap authorization');
$page=PaperEquityEvidences($db,$owner,'INR',0,100);$page2=PaperEquityEvidences($db,$owner,'INR',(int)$page[99]['bucket_ms'],100);
history_expect(count($page)===100&&count($page2)===100&&(int)$page2[0]['bucket_ms']===(int)$page[99]['bucket_ms']+60000,'Indexed keyset pages have no gap or overlap');
try {
    mysqli_execute_query($db,'UPDATE app_candle_history SET close_price=49999,low_price=49999 WHERE user=0 AND pair=? AND candle_interval=\'1m\' AND open_time_ms=?',[$pair,$peakTime-60000]);
    history_expect($report()['state']==='HISTORICAL_EVIDENCE_REVIEW_REQUIRED','Changed earliest historical mark cannot be skipped by pagination');
} finally {
    mysqli_execute_query($db,'UPDATE app_candle_history SET close_price=50000,low_price=50000 WHERE user=0 AND pair=? AND candle_interval=\'1m\' AND open_time_ms=?',[$pair,$peakTime-60000]);
}
$boundary=$peakTime+100*60000;
$prior=PaperEquityEvidence($db,$owner,'INR',$boundary);
try {
    mysqli_execute_query($db,'UPDATE app_paper_equity_evidence SET evidence_sha256=? WHERE user=? AND quote=\'INR\' AND bucket_ms=?',[str_repeat('0',64),$owner,$boundary]);
    $bad=$report();
    history_expect($bad['state']==='HISTORICAL_EVIDENCE_REVIEW_REQUIRED'&&$bad['verified_samples']===100&&$bad['adjusted_sampled_peak_minor']===null,
        'Evidence corruption at page boundary prevents partial peak');
} finally {
    mysqli_execute_query($db,'UPDATE app_paper_equity_evidence SET evidence_sha256=? WHERE user=? AND quote=\'INR\' AND bucket_ms=?',[$prior['evidence_sha256'],$owner,$boundary]);
}
history_expect($report()===$all,'Restored history gives same full peak');
mysqli_close($db);
