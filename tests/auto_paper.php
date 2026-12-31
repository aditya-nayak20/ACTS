<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || getenv('ACTS_ENV')!=='test' || getenv('ACTS_DB_NAME')!=='acts_test') { exit(1); }
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/strategy.php';
require __DIR__ . '/../private/services/auto_paper.php';
require __DIR__ . '/../private/services/auto_paper_dry_run.php';
require __DIR__ . '/../private/services/auto_paper_batch.php';
require __DIR__ . '/../private/services/paper_cycle.php';
require_once __DIR__ . '/../private/services/market_worker.php';
require_once __DIR__ . '/../private/services/paper_decision_report.php';

function verify_auto(bool $ok,string $message): void
{
    if (!$ok) { fwrite(STDERR,$message.PHP_EOL); exit(1); }
}

$db=acts_app_db();
$ids=array_column(mysqli_fetch_all(mysqli_query($db,"SELECT id,email FROM app_user
    WHERE email IN ('a@example.invalid','b@example.invalid','c@example.invalid')"),MYSQLI_ASSOC),'id','email');
$a=(int)($ids['a@example.invalid']??0); $b=(int)($ids['b@example.invalid']??0); $admin=(int)($ids['c@example.invalid']??0);
$sa=['acts_user_id'=>$a]; $sb=['acts_user_id'=>$b]; $sc=['acts_user_id'=>$admin];
verify_auto(min($a,$b,$admin)>0,'Fixture users missing.');
$inr=acts_strategy_create_version($db,$sc,'INR','Auto INR fixture','12.00',true);
$usdt=acts_strategy_create_version($db,$sc,'USDT','Auto USDT fixture','12.00',true);
$manual=(int)(Strategies($db,[])[0]['id']??0);
$pair='I-SOL_INR'; $pair2='B-SOL_USDT'; $now=1800000000000;
$catalog=[
    ['pair'=>$pair,'status'=>'active','target_currency_short_name'=>'SOL','base_currency_short_name'=>'INR'],
    ['pair'=>$pair2,'status'=>'active','target_currency_short_name'=>'SOL','base_currency_short_name'=>'USDT'],
];
$quote=static function (int $time,array $prices,int $gap=0) use ($catalog): callable {
    return static fn(string $kind,array $query):array=>$kind==='markets'?$catalog:
        array_map(static fn(int $n):array=>['time'=>$time-60000*($n+1)-($n===2 ? $gap : 0),
            'open'=>$prices[$n],'high'=>$prices[$n],'low'=>$prices[$n],'close'=>$prices[$n],'volume'=>'1'],[0,1,2]);
};
$buy=$quote($now,['41000.00','39000.00','40000.00']);
$stale=$quote($now-240000,['41000.00','39000.00','40000.00']);
$gap=$quote($now,['41000.00','39000.00','40000.00'],60000);
verify_auto(min($inr,$usdt,$manual)>0 && !acts_auto_paper_enable($db,$sa,$inr,$pair,'ENABLE PAPER AUTO'),
    'Pending strategy auto opt-in accepted.');
verify_auto(acts_strategy_action($db,$sc,'approve',$inr) && acts_strategy_action($db,$sc,'approve',$usdt) &&
    !acts_auto_paper_enable($db,$sa,$inr,$pair,'ENABLE PAPER AUTO') &&
    acts_strategy_action($db,$sa,'enable',$inr,'12.00') && acts_strategy_action($db,$sa,'enable',$usdt,'12.00') &&
    !acts_auto_paper_enable($db,$sa,$inr,$pair,'yes') &&
    !acts_auto_paper_enable($db,$sa,$manual,$pair,'ENABLE PAPER AUTO') &&
    !acts_auto_paper_enable($db,$sa,$inr,$pair2,'ENABLE PAPER AUTO'),
    'Separate approval, user enabled strategy, quote or confirmation is missing.');
verify_auto(acts_auto_paper_enable($db,$sa,$inr,$pair,'ENABLE PAPER AUTO') &&
    acts_auto_paper_enable($db,$sa,$usdt,$pair2,'ENABLE PAPER AUTO'),'Explicit opt-in failed.');
$plans=array_column(AutoPaperPlans($db,['owner'=>$a]),null,'pair');
$id=(int)$plans[$pair]['id']; $id2=(int)$plans[$pair2]['id'];
verify_auto(AutoPaperPlans($db,['owner'=>$b])===[] && !acts_auto_paper_disable($db,$sb,$id),'A user accessed another plan.');
putenv('ACTS_ENABLE_PAPER_AUTOMATION');
$off=acts_auto_paper_dry_run($db,$now);
verify_auto($off['state']==='REVIEW_REQUIRED' && $off['plans_checked']===2 &&
    $off['global_blockers']===['AUTO_DISABLED','PAPER_PAUSED'] && $off['execution_allowed']===false,
    'Dry run missed the disabled automation or emergency stop.');
verify_auto(acts_auto_paper_tick($db,$id,$buy,$now)['reason']==='AUTO_DISABLED','Automation not off by default.');
$batchOff=acts_auto_paper_batch($db,[$id,$id2],$buy,$now);
verify_auto($batchOff['state']==='AUTO_DISABLED' && $batchOff['checked']===0 &&
    !acts_auto_paper_batch_ids([$id,$id]) && !acts_auto_paper_batch_ids([0]),
    'Batch ran without the enable flag or accepted invalid IDs.');

putenv('ACTS_ENABLE_PAPER_AUTOMATION=1');
$batchStop=acts_auto_paper_batch($db,[$id,$id2],$buy,$now);
verify_auto($batchStop['state']==='PAPER_PAUSED' && $batchStop['checked']===0 &&
    AutoPaperEvents($db,['owner'=>$a])===[],'Paused batch wrote a demo order or journal event.');

verify_auto(acts_auto_paper_tick($db,$id,$buy,$now)['reason']==='PAPER_PAUSED' &&
    RiskControlStat($db,1,$admin,0),'Emergency Stop did not block the automatic check.');
verify_auto(acts_auto_paper_tick($db,$id,$buy,$now)['reason']==='AUTO_FEED_UNVERIFIED' &&
    acts_market_worker_tick($db,[$pair,$pair2],$buy,static fn():int=>$now)['state']==='healthy',
    'Automatic paper allowed an unmonitored pair or test feed setup failed.');
verify_auto(acts_auto_paper_tick($db,$id,$stale,$now)['reason']==='MARKET_UNVERIFIED' &&
    acts_auto_paper_tick($db,$id,$gap,$now)['reason']==='MARKET_UNVERIFIED' &&
    PricedWallet($db,$a,$pair)===null,'Stale or gapped data created a fill.');
// Distinct later check bucket preserves the gap evidence; the same-bucket
// stale+gap replay intentionally retains the first reason record.
$gapNext=$quote($now+60000,['41000.00','39000.00','40000.00'],60000);
verify_auto(acts_auto_paper_tick($db,$id,$gapNext,$now+60000)['reason']==='MARKET_UNVERIFIED','Gap-specific later decision missing.');

$beforeDry=[AutoPaperPlans($db,['owner'=>$a]),AutoPaperEvents($db,['owner'=>$a]),PricedFills($db,['owner'=>$a])];
$ready=acts_auto_paper_dry_run($db,$now);
$staleDry=acts_auto_paper_dry_run($db,$now+181000);
verify_auto($ready['state']==='ELIGIBLE_FOR_EVALUATION' && $ready['eligible_for_evaluation']===2 &&
    in_array('AUTO_FEED_UNVERIFIED',$staleDry['plans'][0]['blockers'],true) &&
    $beforeDry===[AutoPaperPlans($db,['owner'=>$a]),AutoPaperEvents($db,['owner'=>$a]),PricedFills($db,['owner'=>$a])],
    'Dry run ignored stale feed or changed a plan, order or journal.');
$changed=$quote($now,['42000.00','39000.00','40000.00']);
$shift=static fn(string $kind,array $query):array=>$kind==='candles' && ($query['limit']??0)===2
    ? $changed($kind,$query) : $buy($kind,$query);
verify_auto(acts_auto_paper_tick($db,$id,$shift,$now)['reason']==='AUTO_SIGNAL_PRICE_CHANGED',
    'Changed candle at settlement was accepted.');
$first=acts_auto_paper_tick($db,$id,$buy,$now);
$wallet=PricedWallet($db,$a,$pair);
verify_auto($first['filled'] && !$first['live'] && (int)$wallet['cash_minor']===999589 && (int)$wallet['lots']===1 &&
    acts_auto_paper_tick($db,$id,$buy,$now)['reason']==='ALREADY_SIMULATED' &&
    PricedWallet($db,$a,$pair)===$wallet,'First auto buy or restart deduplication failed.');
$otherDb=acts_app_db();
$lockName='acts_auto_batch_'.substr(hash('sha256',(string)getenv('ACTS_DB_NAME')),0,40);
$held=mysqli_fetch_row(mysqli_execute_query($otherDb,'SELECT GET_LOCK(?,0)',[$lockName]));
verify_auto((int)$held[0]===1 && acts_auto_paper_batch($db,[$id,$id2],$buy,$now)['state']==='BATCH_ALREADY_RUNNING',
    'Overlapping batches were not refused.');
mysqli_close($otherDb);
$beforeCycle=[AutoPaperEvents($db,['owner'=>$a]),PricedFills($db,['owner'=>$a])];
$previewCycle=acts_paper_cycle($db,[$pair,$pair2],[],$buy,$now);
$offline=static function(string $kind,array $query):array { throw new RuntimeException('fixture outage'); };
$badCycle=acts_paper_cycle($db,[$pair,$pair2],[$id,$id2],$offline,$now);
verify_auto($previewCycle['state']==='SYNC_ONLY' && $previewCycle['batch']===null &&
    $badCycle['state']==='SYNC_BLOCKED' && $badCycle['batch']===null &&
    $beforeCycle===[AutoPaperEvents($db,['owner'=>$a]),PricedFills($db,['owner'=>$a])],
    'Sync-only or failed market sync changed order history.');
$cycle=acts_paper_cycle($db,[$pair,$pair2],[$id,$id2],$buy,$now);
verify_auto($cycle['state']==='PAPER_CHECK_COMPLETE' && !$cycle['live'],'Fresh paper cycle did not complete.');
$batch=$cycle['batch'];

$repeatBatch=acts_auto_paper_batch($db,[$id,$id2],$buy,$now);
verify_auto($batch['state']==='COMPLETE' && $batch['checked']===2 && $batch['demo_fills']===1 &&
    $batch['plans'][0]['reason']==='ALREADY_SIMULATED' && $batch['plans'][0]['new_fill']===false &&
    $batch['plans'][1]['new_fill']===true &&
    $repeatBatch['demo_fills']===0 && !$batch['live'],'Batch ignored selected plans or duplicated a same-candle fill.');
$next=$now+60000;
$sell=$quote($next,['39000.00','41000.00','40000.00']);
verify_auto(acts_auto_paper_tick($db,$id,$sell,$next)['filled'],'Automatic sell did not settle.');
$rows=PricedFills($db,['owner'=>$a]);
$own=array_values(array_filter($rows,static fn(array $row):bool=>(int)($row['auto_plan_id']??0)===$id));
verify_auto(count($own)===2 && $own[0]['side']==='sell' && (int)PricedWallet($db,$a,$pair)['lots']===0,
    'Automatic trace, idempotency or sales ledger incorrect.');
verify_auto(acts_auto_paper_tick($db,$id2,$buy,$now)['reason']==='ALREADY_SIMULATED' &&
    (int)PricedWallet($db,$a,$pair2)['cash_minor']===99589 &&
    acts_auto_paper_disable($db,$sa,$id2) && acts_auto_paper_tick($db,$id2,$sell,$next)['reason']==='AUTO_NOT_OPTED_IN',
    'USDT demo, separate wallet or user opt-out failed.');
$flat=$quote($next+60000,['41000.00','41000.00','41000.00']);
verify_auto(acts_auto_paper_tick($db,$id,$flat,$next+60000)['reason']==='NO_DEMO_SIGNAL',
    'A flat market was not logged as no signal.');
$again=$quote($next+60000,['41000.00','39000.00','40000.00']);
verify_auto(acts_strategy_action($db,$sc,'retire',$inr) &&
    acts_auto_paper_tick($db,$id,$again,$next+60000)['reason']==='STRATEGY_UNAPPROVED_OR_DISABLED' &&
    RiskControlStat($db,0,$admin,1),'Global disable did not stop automatic orders.');
$finishedDry=acts_auto_paper_dry_run($db,$now);
verify_auto($finishedDry['plans_checked']===1 && $finishedDry['plans'][0]['plan_id']===$id &&
    in_array('STRATEGY_UNAPPROVED_OR_DISABLED',$finishedDry['plans'][0]['blockers'],true),
    'Dry run listed a disabled plan or missed revoked strategy approval.');
$events=AutoPaperEvents($db,['owner'=>$a]);
$fills=array_values(array_filter($events,static fn(array $e):bool=>$e['outcome']==='fill'));
$reasons=array_count_values(array_column($events,'reason'));
verify_auto(count($fills)===3 && count(array_unique(array_column($fills,'fill_id')))===3 &&
    ($reasons['MARKET_UNVERIFIED']??0)===2 && ($reasons['PAPER_PAUSED']??0)===1 &&
    ($reasons['NO_DEMO_SIGNAL']??0)===1 && ($reasons['STRATEGY_UNAPPROVED_OR_DISABLED']??0)===1 &&
    ($reasons['AUTO_SIGNAL_PRICE_CHANGED']??0)===1,'Decision history duplicated, lost an event, or showed the wrong outcome.');
foreach ($fills as $event) {
    $r=mysqli_execute_query($db,"SELECT auto_plan_id,candle_open_ms FROM app_priced_fill WHERE id=? AND user=?",
        [(int)$event['fill_id'],$a]);
    $fill=mysqli_fetch_assoc($r);
    verify_auto($fill!==null && (int)$fill['auto_plan_id']===(int)$event['plan_id'] &&
        (int)$fill['candle_open_ms']===(int)$event['bucket_ms'],'A history event was not linked to its own committed fill.');
}
verify_auto(AutoPaperEvents($db,['owner'=>$b])===[] && AutoPaperEvents($db,['owner'=>$admin])===[] &&
    AutoPaperEvent($db,$b,(int)$fills[0]['id'])===null,'Decision history leaked across accounts.');
$beforeEvidence=[AutoPaperEvents($db,['owner'=>$a]),PricedFills($db,['owner'=>$a]),AutoPaperPlans($db,['owner'=>$a])];
$report=acts_paper_decision_report($db,$sa);
verify_auto($report!==null&&!$report['live']&&!$report['execution_allowed']&&$report['external_requests']===0&&
    $beforeEvidence===[AutoPaperEvents($db,['owner'=>$a]),PricedFills($db,['owner'=>$a]),AutoPaperPlans($db,['owner'=>$a])],
    'Decision report modified simulated orders or plans.');
$summary=$report['summary'];
verify_auto($summary['complete']&&$summary['unique_verified_new_fills']===3&&$summary['unique_current_wallet_matched_fills']===3&&
    $summary['verified_replay_events']===2&&$summary['verified_mode_counts']['TEST_FIXTURE_ONLY']>0&&
    $summary['verified_data_checks']['STALE_CLOSED_CANDLE']===1&&$summary['verified_data_checks']['GAPPED_CLOSED_CANDLES']===1&&
    in_array($pair,$report['choices']['pairs'],true),'Decision summary lost exact fills, data checks or replays: '.json_encode($summary));
$filtered=acts_paper_decision_report($db,$sa,null,['days'=>1,'pair'=>$pair,'strategy'=>$inr]);
verify_auto($filtered['summary']['unique_verified_new_fills']===2&&$filtered['summary']['verified_replay_events']===1&&
    array_unique(array_column($filtered['events'],'pair'))===[$pair]&&count($filtered['summary']['groups'])===1&&
    acts_paper_decision_report($db,$sb,null,['days'=>15,'pair'=>$pair,'strategy'=>$inr])['events']===[],
    'Owner/pair/strategy period filters failed.');
$wallet=PricedWallet($db,$a,$pair);
mysqli_execute_query($db,'UPDATE app_priced_wallet SET cash_minor=cash_minor+1 WHERE id=?',[$wallet['wallet_id']]);
try{
    $mismatch=acts_paper_decision_report($db,$sa,null,['days'=>1,'pair'=>$pair,'strategy'=>$inr])['summary'];
    verify_auto($mismatch['unique_verified_new_fills']===2&&$mismatch['unique_current_wallet_matched_fills']===0,'Cash mismatch falsely counted reconciled fills.');
}finally{mysqli_execute_query($db,'UPDATE app_priced_wallet SET cash_minor=? WHERE id=?',[$wallet['cash_minor'],$wallet['wallet_id']]);}
try{acts_paper_decision_report($db,$sa,null,['days'=>999]);verify_auto(false,'Invalid period accepted.');}
catch(InvalidArgumentException $e){}
$checks=array_column($report['events'],'data_check');$byReason=[];
foreach($report['events'] as $e){$byReason[$e['reason']][]=$e;}
verify_auto(in_array('STALE_CLOSED_CANDLE',$checks,true)&&in_array('GAPPED_CLOSED_CANDLES',$checks,true)&&
    $byReason['NO_DEMO_SIGNAL'][0]['data_check']==='THREE_FRESH_CONTIGUOUS_CLOSES'&&
    $byReason['NO_DEMO_SIGNAL'][0]['decision_context']['signal_evaluated']&&$byReason['NO_DEMO_SIGNAL'][0]['decision_context']['signal_side']===null&&
    $byReason['NO_DEMO_SIGNAL'][0]['verified_simulated_fill']===null&&$byReason['PAPER_PAUSED'][0]['decision_context']['market']===null,
    'Exact data/gap/no-signal/pause facts not displayed.');
foreach($report['events'] as $e){
    if($e['outcome']==='fill'){
        verify_auto($e['evidence_state']==='SAVED_DECISION_EVIDENCE'&&$e['fill_state']==='VERIFIED_SIMULATED_FILL_LINK'&&
            $e['decision_context']['mode']==='TEST_FIXTURE_ONLY'&&$e['decision_context']['settlement']['checks']==='PAPER_CHECKS_PASSED'&&
            $e['verified_simulated_fill']!==null,'Exact committed fill evidence missing: '.json_encode($e));
    }
}
verify_auto(count($byReason['ALREADY_SIMULATED']??[])===2&&
    $byReason['ALREADY_SIMULATED'][0]['fill_state']==='EXISTING_SIMULATED_FILL_NO_NEW_ORDER'&&
    $byReason['ALREADY_SIMULATED'][0]['outcome']==='no_trade'&&
    acts_paper_decision_report($db,$sb,(int)$fills[0]['id'])===null&&acts_paper_decision_report($db,$sc,(int)$fills[0]['id'])===null,
    'Replay evidence was treated as a new fill or leaked to foreign owner.');
$event=(int)$fills[0]['id'];$row=mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT decision_body,fill_id FROM app_auto_paper_event WHERE id=? AND user=?',[$event,$a]));
mysqli_execute_query($db,'UPDATE app_auto_paper_event SET decision_body=? WHERE id=?',['{}',$event]);
try{$bad=acts_paper_decision_report($db,$sa,$event)['events'][0];
    verify_auto($bad['evidence_state']==='DECISION_EVIDENCE_REVIEW_REQUIRED'&&$bad['verified_simulated_fill']===null,'Tampered event displayed a fill.');}
finally{mysqli_execute_query($db,'UPDATE app_auto_paper_event SET decision_body=? WHERE id=?',[$row['decision_body'],$event]);}
verify_auto(AutoPaperEventNew($db,['owner'=>$a,'plan'=>$id,'strategy'=>$inr,'pair'=>$pair,'kind'=>'check','bucket'=>$now+240000,
    'outcome'=>'no_trade','reason'=>'LEGACY_FIXTURE_REVIEW']),'Legacy decision fixture failed.');
$legacy=acts_paper_decision_report($db,$sa)['events'][0];
verify_auto($legacy['evidence_state']==='LEGACY_INPUTS_NOT_RECORDED'&&$legacy['decision_context']===null&&$legacy['verified_simulated_fill']===null,
    'Legacy decision invented current strategy/candle evidence.');
echo "PASS: bounded owner-only decision summary, period/pair/strategy filters, unique new/replay counts, current wallet mismatch excluded, no profit inference.\n";
echo "PASS: owner-only saved trader decision evidence stale/gapped/no-signal/pause, exact simulated fill and replay link, tampered/legacy no invented evidence.\n";
$interrupted=PaperCycleRunNew($db,['mode'=>'paper']);
verify_auto($interrupted>0 && RiskControlStat($db,1,$admin,0),'Recovery fixture failed.');
$history=AutoPaperEvents($db,['owner'=>$a]);
$blocked=acts_paper_cycle($db,[$pair,$pair2],[$id],$buy,$now);
verify_auto($blocked['state']==='RECOVERY_REQUIRED' && $blocked['sync']===null && (int)PaperCycleRun($db,$interrupted)['status']===0 &&
    !acts_paper_cycle_acknowledge($db,$interrupted) && AutoPaperEvents($db,['owner'=>$a])===$history,
    'Unreviewed interrupted cycle was replayed or acknowledged with paper entries open.');
verify_auto(RiskControlStat($db,0,$admin,1) && acts_paper_cycle_acknowledge($db,$interrupted) &&
    (int)RiskControl($db,'paper_entries')['status']===0 && (int)PaperCycleRun($db,$interrupted)['status']===6,
    'Recovery acknowledgement did not preserve the emergency stop.');
putenv('ACTS_ENABLE_PAPER_AUTOMATION');
mysqli_close($db);
echo "PASS: default-off paper automation, approval and opt-in, fresh exact candle, INR/USDT fills, retry and revocation.\n";
echo "PASS: owner-only decision journal ties fills to their candle and deduplicates no-trade checks.\n";
echo "PASS: automation dry run checks opted-in plans, pause, approval and stale feed without orders or journal writes.\n";
echo "PASS: explicit paper batch, default-off, Emergency Stop, concurrent lock and same-candle retry.\n";
echo "PASS: synced paper cycle defaults to no orders, blocks failed sync and uses existing safe batch.\n";
echo "PASS: interrupted paper cycle blocks restart until explicit review with Emergency Stop paused.\n";
