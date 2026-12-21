<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='test'||getenv('ACTS_DB_NAME')!=='acts_test') { exit(1); }
require __DIR__.'/../private/config/db.php';
require __DIR__.'/../private/models/user.php';
require __DIR__.'/../private/services/strategy.php';
require __DIR__.'/../private/services/auto_paper.php';
require_once __DIR__.'/../private/services/market_worker.php';
function dynamic_expect(bool $pass,string $label): void { if (!$pass) { throw new RuntimeException($label); } }
$db=acts_app_db();
$owner=UserNew($db,['email'=>'dynamic-signal-fixture@example.invalid','display_name'=>'Dynamic signal fixture',
    'role'=>'user','password_hash'=>password_hash(bin2hex(random_bytes(20)),PASSWORD_BCRYPT)]);
$admin=(int)(mysqli_fetch_row(mysqli_query($db,"SELECT id FROM app_user WHERE email='c@example.invalid'"))[0]??0);
$sa=['acts_user_id'=>$owner];$sc=['acts_user_id'=>$admin];
dynamic_expect(acts_strategy_create_version($db,$sc,'INR','Invalid','100.00',true,'eval','0.00')===0 &&
    acts_strategy_create_version($db,$sc,'INR','Invalid threshold','100.00',true,'momentum','100.01')===0 &&
    acts_strategy_create_version($db,$sa,'INR','Wrong role','100.00',true,'momentum','0.50')===0,'Invalid strategy accepted.');
$hi=acts_strategy_create_version($db,$sc,'INR','Momentum high','100.00',true,'momentum','2.00');
$lo=acts_strategy_create_version($db,$sc,'INR','Momentum low','100.00',true,'momentum','0.50');
$row=Strategy($db,$lo);
dynamic_expect($lo>0 && $hi>0 && $row['signal_rule']==='momentum' && (int)$row['signal_min_move_bps']===50 &&
    !StrategyUpdate($db,['id'=>$lo,'signal_min_move_bps'=>0]),'Stored version not immutable.');
$pair='I-XRP_INR';$now=1800012000000;
$catalog=[['pair'=>$pair,'status'=>'active','target_currency_short_name'=>'XRP','base_currency_short_name'=>'INR']];
$quote=static function (int $at) use ($catalog):callable {
    $prices=['103000.00','102000.00','101000.00'];
    return static fn(string $kind,array $q):array=>$kind==='markets'?$catalog:
        array_map(static fn(int $n):array=>['time'=>$at-60000*($n+1),
            'open'=>$prices[$n],'high'=>$prices[$n],'low'=>$prices[$n],'close'=>$prices[$n],'volume'=>'1'],[0,1,2]);
};
dynamic_expect(!acts_auto_paper_enable($db,$sa,$lo,$pair,'ENABLE PAPER AUTO'),'Pending version opted in.');
dynamic_expect(acts_strategy_action($db,$sc,'approve',$hi) && acts_strategy_action($db,$sc,'approve',$lo) &&
    acts_strategy_action($db,$sa,'enable',$hi,'100.00') && acts_strategy_action($db,$sa,'enable',$lo,'100.00') &&
    acts_auto_paper_enable($db,$sa,$hi,$pair,'ENABLE PAPER AUTO') &&
    (RiskControlStat($db,1,$admin,0)||(int)RiskControl($db,'paper_entries')['status']===1),'Approved strategy setup failed.');
$plan=(int)AutoPaperPlans($db,['owner'=>$owner])[0]['id'];
putenv('ACTS_ENABLE_PAPER_AUTOMATION=1');
$first=$quote($now);
dynamic_expect(acts_market_worker_tick($db,[$pair],$first,static fn():int=>$now)['state']==='healthy' &&
    acts_auto_paper_tick($db,$plan,$first,$now)['reason']==='NO_DEMO_SIGNAL' &&
    PricedWallet($db,$owner,$pair)===null,'High threshold ignored.');
dynamic_expect(acts_auto_paper_enable($db,$sa,$lo,$pair,'ENABLE PAPER AUTO'),'Could not select lower threshold version.');
$next=$now+60000;$second=$quote($next);
dynamic_expect(acts_market_worker_tick($db,[$pair],$second,static fn():int=>$next)['state']==='healthy','Second feed sync failed.');
$out=acts_auto_paper_tick($db,$plan,$second,$next);
dynamic_expect($out['filled'] && !$out['live'] && (int)PricedWallet($db,$owner,$pair)['lots']===1 &&
    acts_auto_paper_tick($db,$plan,$second,$next)['reason']==='ALREADY_SIMULATED','Dynamic momentum did not settle once.');
dynamic_expect(acts_strategy_signal_side(['signal_rule'=>'reversal','signal_min_move_bps'=>0],100,101,102)===null &&
    acts_strategy_signal_side(['signal_rule'=>'momentum','signal_min_move_bps'=>50],100,101,102)==='buy' &&
    acts_strategy_signal_side(['signal_rule'=>'momentum','signal_min_move_bps'=>50],102,101,100)==='sell',
    'Allowlisted signal variants wrong.');
dynamic_expect(acts_auto_paper_disable($db,$sa,$plan) && RiskControlStat($db,0,$admin,1),'Pause failed.');
putenv('ACTS_ENABLE_PAPER_AUTOMATION');
mysqli_close($db);
echo "PASS: immutable database signal rules, movement threshold, approval, paper execution and duplicate prevention.\n";
