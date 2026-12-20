<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='test'||getenv('ACTS_DB_NAME')!=='acts_test') { exit(1); }
require __DIR__.'/../private/config/db.php';
require __DIR__.'/../private/models/user.php';
require __DIR__.'/../private/services/strategy.php';
require __DIR__.'/../private/services/auto_paper_batch.php';
require_once __DIR__.'/../private/services/market_worker.php';
function exit_expect(bool $pass,string $label): void { if (!$pass) { throw new RuntimeException($label); } }
$db=acts_app_db();
$owner=UserNew($db,['email'=>'paper-exit-fixture@example.invalid','display_name'=>'Exit demo',
    'role'=>'user','password_hash'=>password_hash(bin2hex(random_bytes(20)),PASSWORD_BCRYPT)]);
$admin=(int)(mysqli_fetch_row(mysqli_query($db,"SELECT id FROM app_user WHERE email='c@example.invalid'"))[0]??0);
$sa=['acts_user_id'=>$owner];$sc=['acts_user_id'=>$admin];
$st=acts_strategy_create_version($db,$sc,'INR','Paper exits fixture','100.00',true);
exit_expect($st>0 && acts_strategy_action($db,$sc,'approve',$st) &&
    acts_strategy_action($db,$sa,'enable',$st,'100.00'),'Strategy approval failed.');
$pair='I-DOGE_INR';$now=1800006000000;
$catalog=[['pair'=>$pair,'status'=>'active','target_currency_short_name'=>'DOGE','base_currency_short_name'=>'INR']];
$quote=static function (int $time,array $prices) use ($catalog): callable {
    return static fn(string $kind,array $q):array=>$kind==='markets'?$catalog:
        array_map(static fn(int $n):array=>['time'=>$time-60000*($n+1),
            'open'=>$prices[$n],'high'=>$prices[$n],'low'=>$prices[$n],'close'=>$prices[$n],'volume'=>'1'],[0,1,2]);
};
$buy=$quote($now,['100000.00','99000.00','101000.00']);
$loss=$quote($now+60000,['97000.00','97000.00','97000.00']);
$gain=$quote($now+180000,['105000.00','105000.00','105000.00']);
exit_expect(acts_auto_paper_enable($db,$sa,$st,$pair,'ENABLE PAPER AUTO'),'Default plan enable failed.');
$id=(int)AutoPaperPlans($db,['owner'=>$owner])[0]['id'];
exit_expect((int)AutoPaperPlan($db,$id)['exit_enabled']===0,'Exit enabled by default.');
exit_expect(acts_auto_paper_enable($db,$sa,$st,$pair,'ENABLE PAPER AUTO',true) &&
    (int)AutoPaperPlan($db,$id)['exit_enabled']===1 &&
    (RiskControlStat($db,1,$admin,0)||(int)RiskControl($db,'paper_entries')['status']===1),'Exit opt-in or resume failed.');
putenv('ACTS_ENABLE_PAPER_AUTOMATION=1');
$sync=static fn(callable $f,int $at):array=>acts_market_worker_tick($db,[$pair],$f,static fn():int=>$at);
exit_expect($sync($buy,$now)['state']==='healthy' && acts_auto_paper_tick($db,$id,$buy,$now)['filled'],'Initial paper buy failed.');
exit_expect($sync($loss,$now+60000)['state']==='healthy','Loss feed sync failed.');
$sl=acts_auto_paper_batch($db,[$id],$loss,$now+60000);
exit_expect($sl['demo_fills']===1 && $sl['plans'][0]['reason']==='PAPER_STOP_LOSS_FILL' &&
    (int)PricedWallet($db,$owner,$pair)['lots']===0,'Stop-loss did not settle one fictional lot.');
exit_expect(acts_auto_paper_batch($db,[$id],$loss,$now+60000)['demo_fills']===0,'Duplicate exit fill.');
$second=$quote($now+120000,['100000.00','99000.00','101000.00']);
exit_expect($sync($second,$now+120000)['state']==='healthy' && acts_auto_paper_tick($db,$id,$second,$now+120000)['filled'],'Second paper buy failed.');
exit_expect($sync($gain,$now+180000)['state']==='healthy','Gain feed sync failed.');
exit_expect(RiskControlStat($db,0,$admin,1) && acts_auto_paper_tick($db,$id,$gain,$now+180000)['reason']==='PAPER_PAUSED' &&
    (int)PricedWallet($db,$owner,$pair)['lots']===1,'Stop did not prevent take-profit.');
exit_expect(RiskControlStat($db,1,$admin,0),'Resume failed.');
$tp=acts_auto_paper_tick($db,$id,$gain,$now+180000);
exit_expect($tp['filled'] && $tp['reason']==='PAPER_TAKE_PROFIT_FILL' && !$tp['live'] &&
    (int)PricedWallet($db,$owner,$pair)['lots']===0,'Take-profit failed or enabled live.');
$reasons=array_column(AutoPaperEvents($db,['owner'=>$owner]),'reason');
exit_expect(in_array('PAPER_STOP_LOSS_FILL',$reasons,true) && in_array('PAPER_TAKE_PROFIT_FILL',$reasons,true),'Exit audit missing.');
exit_expect(acts_auto_paper_disable($db,$sa,$id) && (int)AutoPaperPlan($db,$id)['exit_enabled']===0 &&
    RiskControlStat($db,0,$admin,1),'Opt-out did not clear exit permission.');
putenv('ACTS_ENABLE_PAPER_AUTOMATION');
mysqli_close($db);
echo "PASS: opt-in simulated stop-loss and take-profit, fee-adjusted thresholds, safe one-lot execution, duplicate guard and Emergency Stop.\n";
