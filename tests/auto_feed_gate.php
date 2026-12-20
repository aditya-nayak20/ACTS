<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || getenv('ACTS_ENV')!=='test' || getenv('ACTS_DB_NAME')!=='acts_test') { exit(1); }
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/strategy.php';
require __DIR__ . '/../private/services/auto_paper.php';
require __DIR__ . '/../private/services/market_worker.php';

function verify_feed_gate(bool $ok,string $message): void
{
    if (!$ok) { fwrite(STDERR,$message.PHP_EOL); exit(1); }
}

$db=acts_app_db();
$ids=array_column(mysqli_fetch_all(mysqli_query($db,"SELECT id,email FROM app_user
    WHERE email IN ('a@example.invalid','c@example.invalid')"),MYSQLI_ASSOC),'id','email');
$a=(int)($ids['a@example.invalid']??0); $admin=(int)($ids['c@example.invalid']??0);
$sa=['acts_user_id'=>$a]; $sc=['acts_user_id'=>$admin];
$id=acts_strategy_create_version($db,$sc,'INR','Feed guard fixture','12.00',true);
$pair='I-DOT_INR'; $other='B-DOT_USDT'; $now=1800000000000;
$catalog=[
    ['pair'=>$pair,'status'=>'active','target_currency_short_name'=>'DOT','base_currency_short_name'=>'INR'],
    ['pair'=>$other,'status'=>'active','target_currency_short_name'=>'DOT','base_currency_short_name'=>'USDT'],
];
$fetch=static fn(int $time,bool $outage=false):callable=>static function(string $kind,array $q) use ($catalog,$time,$outage,$pair):array {
    if ($kind==='markets') { return $catalog; }
    if ($outage && $q['pair']===$pair) { throw new RuntimeException('Simulated pair outage.'); }
    $result=[];
    foreach (['41000.00','39000.00','40000.00'] as $i=>$price) {
        $result[]=['time'=>$time-60000*($i+1),'open'=>$price,'high'=>$price,'low'=>$price,'close'=>$price,'volume'=>'1'];
    }
    return $result;
};
verify_feed_gate(min($a,$admin,$id)>0 && acts_strategy_action($db,$sc,'approve',$id) &&
    acts_strategy_action($db,$sa,'enable',$id,'12.00') && acts_auto_paper_enable($db,$sa,$id,$pair,'ENABLE PAPER AUTO') &&
    RiskControlStat($db,1,$admin,0),'Missing feed guard fixtures.');
$plan=(int)(array_column(AutoPaperPlans($db,['owner'=>$a]),'id','pair')[$pair]??0);
verify_feed_gate($plan>0,'Automatic plan not found.');
putenv('ACTS_ENABLE_PAPER_AUTOMATION=1');
$healthy=$fetch($now);
verify_feed_gate(acts_auto_paper_tick($db,$plan,$healthy,$now)['reason']==='AUTO_FEED_UNVERIFIED' &&
    acts_market_worker_tick($db,[$pair,$other],$healthy,static fn():int=>$now)['state']==='healthy',
    'Unmonitored pair not blocked or fixture could not sync.');
for ($i=1;$i<=3;$i++) {
    $now+=60000; $fault=$fetch($now,true);
    verify_feed_gate(acts_market_worker_tick($db,[$pair,$other],$fault,static fn():int=>$now)['state']==='degraded',
        'Pair outage did not degrade worker.');
    $out=acts_auto_paper_tick($db,$plan,$fetch($now),$now);
    verify_feed_gate(!$out['filled'] && $out['reason']===($i<3 ? 'AUTO_FEED_UNVERIFIED' : 'AUTO_FEED_PAUSED') &&
        acts_auto_feed_reason($db,$other,$now)===null,'Pause threshold, feed blocking or pair isolation failed.');
    if ($i<3) { verify_feed_gate(AutoFeedGate($db,$pair)===null,'Pause created too early.'); }
}
verify_feed_gate((int)AutoFeedGate($db,$pair)['status']===0 &&
    !acts_auto_feed_resume($db,$sc,$pair,'RESUME AUTO PAPER',$now),'Admin could clear a broken feed.');
// A healthy independent manual price can still power a manual paper fill.
$manual=acts_priced_paper_buy($db,$sa,$id,$pair,1,str_repeat('8',32),$fetch($now),$now);
verify_feed_gate($manual['filled'] && $manual['live']===false,'Feed gate changed independent manual paper.');
$now+=60000; $healthy=$fetch($now);
verify_feed_gate(acts_market_worker_tick($db,[$pair,$other],$healthy,static fn():int=>$now)['state']==='healthy' &&
    acts_auto_paper_tick($db,$plan,$healthy,$now)['reason']==='AUTO_FEED_PAUSED' &&
    !acts_auto_feed_resume($db,$sa,$pair,'RESUME AUTO PAPER',$now) &&
    !acts_auto_feed_resume($db,$sc,$pair,'yes',$now),'Feed recovered without admin approval or ordinary user resumed.');
verify_feed_gate(RiskControlStat($db,0,$admin,1) && acts_auto_feed_resume($db,$sc,$pair,'RESUME AUTO PAPER',$now) &&
    acts_auto_paper_tick($db,$plan,$healthy,$now)['reason']==='PAPER_PAUSED',
    'Feed resume bypassed the separate global Emergency Stop.');
$gate=AutoFeedGate($db,$pair);
verify_feed_gate((int)$gate['status']===1 && (int)$gate['by']===$admin && (int)$gate['resumed_ms']===$now &&
    RiskControlStat($db,1,$admin,0) && acts_auto_paper_tick($db,$plan,$healthy,$now)['filled'],
    'Admin resume actor not saved or fresh automatic paper fill not allowed.');
verify_feed_gate(acts_auto_paper_tick($db,$plan,$fetch($now+240000),$now+240000)['reason']==='AUTO_FEED_UNVERIFIED' &&
    RiskControlStat($db,0,$admin,1),'A missed worker heartbeat did not fail closed.');
putenv('ACTS_ENABLE_PAPER_AUTOMATION');
mysqli_close($db);
echo "PASS: three feed failures latch one pair, stale data blocks auto, and only admin review resumes without bypassing stop.\n";
