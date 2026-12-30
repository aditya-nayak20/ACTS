<?php
declare(strict_types=1);
require __DIR__.'/../private/services/paper_drawdown.php';
require_once __DIR__.'/../private/services/paper_drawdown_optin.php';
function checkpoint_expect(bool $ok,string $label): void { if (!$ok) { throw new RuntimeException($label); } echo "PASS: $label\n"; }
$boot=str_repeat('a',64);$proof=str_repeat('b',64);$zero=str_repeat('0',64);$bucket=1800000000000;$epoch=1799000000;
$sha=acts_drawdown_checkpoint_digest(7,'INR',$epoch,2,$bucket,99,$boot,$proof,$zero);
$r=['user'=>7,'status'=>1,'created_at'=>$epoch,'modified_at'=>$epoch,'by'=>7,'quote'=>'INR','verified_samples'=>2,'last_bucket_ms'=>$bucket,
    'peak_gain_minor'=>99,'bootstrap_sha256'=>$boot,'proof_chain_sha256'=>$proof,'previous_checkpoint_sha256'=>$zero,'checkpoint_sha256'=>$sha];
checkpoint_expect($sha!==null&&acts_drawdown_checkpoint_record($r,7,'INR',$boot,$epoch)!==null,'Canonical checkpoint binds owner, pristine approval, count, bucket, gain and previous proof');
checkpoint_expect(acts_drawdown_checkpoint_record(array_replace($r,['peak_gain_minor'=>98]),7,'INR',$boot,$epoch)===null&&
    acts_drawdown_checkpoint_record($r,8,'INR',$boot,$epoch)===null&&acts_drawdown_checkpoint_record($r,7,'USDT',$boot,$epoch)===null&&
    acts_drawdown_checkpoint_record($r,7,'INR',str_repeat('c',64),$epoch)===null,'Changed gain, owner, quote or bootstrap cannot claim checkpoint');
checkpoint_expect(!PaperDrawdownCheckpointUpdate(null,[])&&!PaperDrawdownCheckpointStat(null,1,0)&&
    acts_drawdown_checkpoint_digest(7,'INR',$epoch,2,$bucket+1,99,$boot,$proof,$zero)===null,'Immutable model and exact minute boundary');
$optSha=acts_drawdown_optin_digest(7,'INR',$epoch,$boot,$sha,2,500);
$opt=['user'=>7,'status'=>1,'created_at'=>$epoch,'modified_at'=>$epoch,'by'=>7,'quote'=>'INR','bootstrap_sha256'=>$boot,
    'checkpoint_sha256'=>$sha,'verified_samples'=>2,'cap_bps'=>500,'optin_sha256'=>$optSha];
checkpoint_expect($optSha!==null&&acts_drawdown_optin_record($opt,7,'INR',$epoch)!==null&&
    acts_drawdown_optin_record($opt,8,'INR',$epoch)===null&&acts_drawdown_optin_record($opt,7,'USDT',$epoch)===null&&
    acts_drawdown_optin_record(array_replace($opt,['cap_bps'=>501]),7,'INR',$epoch)===null&&
    !PaperDrawdownOptinUpdate(null,[])&&!PaperDrawdownOptinStat(null,1,0),'Readiness opt-in immutable, owner/quote and checkpoint bound');
if (($argv[1]??'')!=='--db') { exit(0); }
if (PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='test'||getenv('ACTS_DB_NAME')!=='acts_test') { exit(1); }
require __DIR__.'/../private/config/db.php';
require_once __DIR__.'/../private/services/strategy.php';
$db=acts_app_db();
$owner=UserNew($db,['email'=>'drawdown-checkpoint@example.invalid','display_name'=>'Checkpoint fixture','role'=>'user','password_hash'=>password_hash(bin2hex(random_bytes(20)),PASSWORD_BCRYPT)]);
$admin=(int)mysqli_fetch_row(mysqli_query($db,"SELECT id FROM app_user WHERE email='c@example.invalid'"))[0];
$strategy=(int)mysqli_fetch_row(mysqli_query($db,"SELECT id FROM app_strategy WHERE strategy_key='DEMO_PAPER' AND version=1"))[0];
$s=['acts_user_id'=>$owner];$pairs=['I-CPAAA_INR','I-CPBBB_INR'];$now=1800036000000;
$report=static function() use($db,$owner):array {
    mysqli_query($db,'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    mysqli_begin_transaction($db,MYSQLI_TRANS_START_READ_ONLY|MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
    try { $r=acts_funded_equity_report($db,$owner,'INR');mysqli_commit($db);return $r; } catch(Throwable $e){mysqli_rollback($db);throw $e;}
};
$save=static fn():array=>acts_drawdown_checkpoint_refresh($db,$s,'INR');
$optin=static fn(bool $yes=true):array=>acts_drawdown_optin_authorize($db,$s,'INR',$yes);
checkpoint_expect($optin(false)['state']==='DENIED'&&$optin()['state']==='OPTIN_EVIDENCE_REVIEW_REQUIRED'&&
    PaperDrawdownOptin($db,$owner,'INR')===null,'No opt-in before verified history or without confirmation');
$catalog=[];foreach($pairs as $p){$catalog[]=['pair'=>$p,'status'=>'active','target_currency_short_name'=>substr($p,2,-4),'base_currency_short_name'=>'INR'];}
$source=static fn(int $time,string $price):callable=>static fn(string $kind,array $q):array=>$kind==='markets'?$catalog:[
    ['time'=>$time-60000,'open'=>$price,'high'=>$price,'low'=>$price,'close'=>$price,'volume'=>'1']];
$bar=static function(string $pair,int $t,string $price) use($db):bool {
    $v=acts_history_bar($pair,'1m',['open_time_ms'=>$t-60000,'open'=>$price,'high'=>$price,'low'=>$price,'close'=>$price,'volume'=>'1'],$t);
    return $v!==null&&CandleHistoryNew($db,$v);
};
checkpoint_expect($owner>0&&$save()['state']==='CHECKPOINT_EVIDENCE_REVIEW_REQUIRED'&&PaperDrawdownCheckpoint($db,$owner,'INR')===null&&
    acts_drawdown_checkpoint_refresh($db,[],'INR')['state']==='DENIED','No fabricated checkpoint for empty or unauthorized scope');
checkpoint_expect(acts_priced_funding_save($db,$s,'INR',50000)&&acts_drawdown_bootstrap_authorize($db,$s,'INR',true)['state']==='PRISTINE_BOOTSTRAP_AUTHORIZED'&&
    acts_strategy_action($db,$s,'enable',$strategy,'100.00')&&$save()['state']==='CHECKPOINT_EVIDENCE_REVIEW_REQUIRED'&&RiskControlStat($db,1,$admin,0),
    'Authorized empty baseline still has no sampled high-water checkpoint');
checkpoint_expect(acts_priced_paper_buy($db,$s,$strategy,$pairs[0],1,bin2hex(random_bytes(16)),$source($now,'40000.00'),$now)['filled']&&
    $bar($pairs[0],$now,'40000.00')&&acts_paper_capture_equity($db,$s,'INR',$now)['state']==='CAPTURED','First actual isolated priced sample');
$one=$now+60000;
checkpoint_expect($bar($pairs[0],$one,'50000.00')&&acts_paper_capture_equity($db,$s,'INR',$one)['state']==='CAPTURED'&&
    $save()['state']==='PAPER_PAUSE_REQUIRED_OR_DENIED'&&RiskControlStat($db,0,$admin,1),'Full replay checkpoint only while paper entries paused');
checkpoint_expect($optin()['state']==='OPTIN_EVIDENCE_REVIEW_REQUIRED','No opt-in on uncheckpointed samples');
$a=$save();$first=$a['checkpoint'];
$approved=$optin();
checkpoint_expect(acts_drawdown_pristine_optin_authorize($db,$s,'INR',true)['state']==='PRISTINE_OPTIN_EVIDENCE_REVIEW_REQUIRED'&&PaperDrawdownPristineOptin($db,$owner,'INR')===null,'Sampled opt-in cannot be retrospectively classified pristine');
checkpoint_expect($approved['state']==='OPTIN_RECORDED_MONITOR_ONLY'&&$approved['record']['checkpoint_sha256']===$first['checkpoint_sha256']&&
    !$approved['guard_ready']&&!$approved['execution_allowed']&&!$approved['live']&&$optin()===$approved&&
    PaperDrawdownOptin($db,$owner,'USDT')===null&&PaperDrawdownOptin($db,$admin,'INR')===null,
    'Owner explicitly authorizes exact verified checkpoint, idempotent and isolated; gate OFF');
checkpoint_expect($a['state']==='CHECKPOINT_RECORDED'&&$first['verified_samples']===2&&$first['peak_gain_minor']===99&&
    $first['last_bucket_ms']===$one&&$first['previous_checkpoint_sha256']===$zero&&!$a['guard_ready']&&!$a['live']&&
    $report()['adjusted_sampled_peak_minor']===50099&&$report()['checkpoint_verified_samples']===2,'First immutable checkpoint anchors all verified source samples and sampled gain only');
checkpoint_expect($save()['state']==='ALREADY_CHECKPOINTED'&&count(PaperDrawdownCheckpoints($db,$owner,'INR'))===1&&
    PaperDrawdownCheckpoint($db,$admin,'INR')===null&&PaperDrawdownCheckpoint($db,$owner,'USDT')===null,
    'Same horizon idempotent and owner/quote isolated');
checkpoint_expect(acts_priced_funding_save($db,$s,'INR',65000)&&RiskControlStat($db,1,$admin,0),'New prospective capital changed independently');
$two=$now+120000;
checkpoint_expect(acts_priced_paper_buy($db,$s,$strategy,$pairs[1],1,bin2hex(random_bytes(16)),$source($two,'40000.00'),$two)['filled']&&
    $bar($pairs[0],$two,'40000.00')&&$bar($pairs[1],$two,'40000.00')&&acts_paper_capture_equity($db,$s,'INR',$two)['state']==='CAPTURED'&&
    RiskControlStat($db,0,$admin,1),'Second differently funded wallet captured with actual receipts');
$b=$save();$second=$b['checkpoint'];$out=$report();
checkpoint_expect(acts_drawdown_optin_current($db,$owner,'INR')===$approved,'New funded wallet and new checkpoint preserve original readiness history');
checkpoint_expect($b['state']==='CHECKPOINT_RECORDED'&&$second['verified_samples']===3&&$second['peak_gain_minor']===99&&
    $second['previous_checkpoint_sha256']===$first['checkpoint_sha256']&&$out['adjusted_sampled_peak_minor']===115099&&
    $out['checkpoint_verified_samples']===3&&!$out['execution_allowed'],'Checkpoint progression preserves historic gain after new funding');
try {
    mysqli_execute_query($db,'UPDATE app_candle_history SET close_price=49999,low_price=49999 WHERE user=0 AND pair=? AND candle_interval=\'1m\' AND open_time_ms=?',[$pairs[0],$one-60000]);
    checkpoint_expect($report()['state']==='HISTORICAL_EVIDENCE_REVIEW_REQUIRED'&&$save()['state']==='CHECKPOINT_EVIDENCE_REVIEW_REQUIRED'&&acts_drawdown_optin_current($db,$owner,'INR')['state']==='OPTIN_REVIEW_REQUIRED',
        'Older raw candle tamper still detected even after checkpoint; cannot advance from metadata alone');
} finally { mysqli_execute_query($db,'UPDATE app_candle_history SET close_price=50000,low_price=50000 WHERE user=0 AND pair=? AND candle_interval=\'1m\' AND open_time_ms=?',[$pairs[0],$one-60000]); }
try {
    mysqli_execute_query($db,'UPDATE app_paper_drawdown_checkpoint SET peak_gain_minor=98 WHERE user=? AND quote=\'INR\' AND verified_samples=2',[$owner]);
    checkpoint_expect($report()['state']==='CHECKPOINT_HISTORY_REVIEW_REQUIRED'&&$save()['state']==='CHECKPOINT_EVIDENCE_REVIEW_REQUIRED',
        'Earlier checkpoint tamper cannot reset anchored high-water gain');
} finally { mysqli_execute_query($db,'UPDATE app_paper_drawdown_checkpoint SET peak_gain_minor=99 WHERE user=? AND quote=\'INR\' AND verified_samples=2',[$owner]); }
checkpoint_expect($report()===$out&&count(PaperDrawdownCheckpoints($db,$owner,'INR'))===2,'Restored evidence and checkpoint chain stable; no failed-refresh append');
$three=$now+180000;
checkpoint_expect($bar($pairs[0],$three,'40000.00')&&$bar($pairs[1],$three,'40000.00')&&
    acts_paper_capture_equity($db,$s,'INR',$three)['state']==='CAPTURED','A later legitimate sample available');
mysqli_begin_transaction($db);
try {
    // Disposable test-only paired deletion, rolled back. Counts still match,
    // and total still equals anchored horizon, so count-only checks would miss it.
    mysqli_execute_query($db,'DELETE FROM app_paper_equity_evidence WHERE user=? AND quote=\'INR\' AND bucket_ms=?',[$owner,$one]);
    mysqli_execute_query($db,'DELETE FROM app_paper_equity_snapshot WHERE user=? AND quote=\'INR\' AND bucket_ms=?',[$owner,$one]);
    $bad=acts_funded_equity_report($db,$owner,'INR');
    checkpoint_expect($bad['state']==='CHECKPOINT_HISTORY_REVIEW_REQUIRED'&&$bad['adjusted_sampled_peak_minor']===null,
        'Deleting an anchored peak proof and paired snapshot cannot hide lost history behind newer samples');
} finally { mysqli_rollback($db); }
$c=$save();
checkpoint_expect($c['state']==='CHECKPOINT_RECORDED'&&$c['checkpoint']['verified_samples']===4&&
    $c['checkpoint']['peak_gain_minor']===99&&$c['checkpoint']['previous_checkpoint_sha256']===$second['checkpoint_sha256']&&
    $report()['adjusted_sampled_peak_minor']===115099,'Next valid checkpoint grows monotonically after full replay');
$legacy=(int)mysqli_fetch_row(mysqli_query($db,"SELECT id FROM app_user WHERE email='all-equity-history@example.invalid'"))[0];
checkpoint_expect($legacy>0&&acts_drawdown_checkpoint_refresh($db,['acts_user_id'=>$legacy],'INR')['state']==='CHECKPOINT_EVIDENCE_REVIEW_REQUIRED'&&
    PaperDrawdownCheckpoint($db,$legacy,'INR')===null&&acts_drawdown_optin_authorize($db,['acts_user_id'=>$legacy],'INR',true)['state']==='OPTIN_EVIDENCE_REVIEW_REQUIRED'&&PaperDrawdownOptin($db,$legacy,'INR')===null,'Unapproved prior-history scope cannot fabricate checkpoint');
try {
    mysqli_execute_query($db,"UPDATE app_paper_drawdown_optin SET cap_bps=cap_bps-1 WHERE user=? AND quote='INR'",[$owner]);
    checkpoint_expect(acts_drawdown_optin_current($db,$owner,'INR')['state']==='OPTIN_REVIEW_REQUIRED'&&$optin()['state']==='OPTIN_REVIEW_REQUIRED',
        'Tampered opt-in cannot silently reauthorize');
} finally { mysqli_execute_query($db,"UPDATE app_paper_drawdown_optin SET cap_bps=cap_bps+1 WHERE user=? AND quote='INR'",[$owner]); }
checkpoint_expect(RiskControlStat($db,1,$admin,0)&&$optin()['state']==='PAPER_PAUSE_REQUIRED_OR_DENIED'&&acts_priced_paper_trade($db,$s,$strategy,$pairs[0],1,bin2hex(random_bytes(16)),'sell',$source($three,'40000.00'),$three)['filled']&&
    RiskControlStat($db,0,$admin,1),'Checkpoint audit changes no existing sell, pause, or Live control');
mysqli_close($db);
