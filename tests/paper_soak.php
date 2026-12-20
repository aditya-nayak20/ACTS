<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || getenv('GITHUB_ACTIONS')!=='true' || getenv('ACTS_ENV')!=='test' ||
    getenv('ACTS_DB_HOST')!=='127.0.0.1' ||
    !in_array(getenv('ACTS_DB_NAME'),['acts_test_soak','acts_test_soak_restore'],true)) { exit(1); }
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/strategy.php';
require __DIR__ . '/../private/services/paper_dashboard.php';
require __DIR__ . '/../private/services/market_worker.php';

function verify_soak(bool $ok,string $message): void
{
    if (!$ok) { fwrite(STDERR,$message.PHP_EOL); exit(1); }
}

$db=acts_app_db();
$mode=$argv[1]??'';
if ($mode==='fingerprint') {
    // Only fixture business state: MySQL wall-clock metadata is deliberately excluded.
    $queries=[
        "SELECT id,user,status,role,email FROM app_user ORDER BY id",
        "SELECT id,status,strategy_key,version,quote_currency FROM app_strategy ORDER BY id",
        "SELECT user,status,strategy_id,paper_max_notional FROM app_user_strategy ORDER BY user,strategy_id",
        "SELECT status,`by`,control_key FROM app_risk_control ORDER BY id",
        "SELECT user,status,pair,cash_minor,lots FROM app_priced_wallet ORDER BY user,pair",
        "SELECT id,user,status,pair,request_key,strategy_id,side,lots,remaining_lots,limit_micros,hold_per_lot
         FROM app_priced_order ORDER BY id",
        "SELECT user,status,pair,request_key,side,priced_order_id,strategy_id,lots,notional_minor,fee_minor,
         released_cost_minor,close_micros,candle_open_ms,observed_ms FROM app_priced_fill ORDER BY user,request_key",
        "SELECT user,status,worker_key,phase,started_ms,heartbeat_ms,finished_ms,recovery_count,last_recovery_ms,failed_count
         FROM app_worker_status ORDER BY id",
        "SELECT user,status,pair,checked_ms,success_ms,candle_open_ms,last_close,error_code,failure_streak,warning_since_ms
         FROM app_market_snapshot ORDER BY pair",
        "SELECT user,status,pair,paused_ms,resumed_ms,`by` FROM app_auto_feed_gate ORDER BY pair",
        "SELECT migration_key,checksum,status FROM app_migration ORDER BY id",
        "SELECT id FROM app_paper_order ORDER BY id",
    ];
    $rows=[];
    foreach ($queries as $q) { $rows[]=mysqli_fetch_all(mysqli_query($db,$q),MYSQLI_ASSOC); }
    echo hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR)).PHP_EOL;
    mysqli_close($db);
    exit(0);
}
verify_soak(in_array($mode,['first','second'],true),'Unknown soak phase.');
$ids=array_column(mysqli_fetch_all(mysqli_query($db,"SELECT id,email FROM app_user WHERE email IN
    ('soak-a@example.invalid','soak-b@example.invalid','soak-admin@example.invalid')"),MYSQLI_ASSOC),'id','email');
$a=(int)($ids['soak-a@example.invalid']??0); $b=(int)($ids['soak-b@example.invalid']??0);
$admin=(int)($ids['soak-admin@example.invalid']??0);
$sa=['acts_user_id'=>$a]; $sb=['acts_user_id'=>$b]; $sc=['acts_user_id'=>$admin];
$strategies=array_column(Strategies($db,['reviewer'=>true]),null,'strategy_key');
$inr=(int)($strategies['DEMO_PAPER']['id']??0); $usdt=(int)($strategies['DEMO_PRICED_USDT']['id']??0);
verify_soak(min($a,$b,$admin,$inr,$usdt)>0,'Missing disposable demo identities.');
if ($mode==='first') {
    verify_soak(acts_strategy_action($db,$sc,'approve',$inr) &&
        acts_strategy_action($db,$sc,'approve',$usdt) &&
        acts_strategy_action($db,$sa,'enable',$inr,'50.00') &&
        acts_strategy_action($db,$sa,'enable',$usdt,'50.00') &&
        RiskControlStat($db,1,$admin,0),'Could not enable isolated paper strategy fixtures.');
}
$start=1800000000000;
$pair='I-BTC_INR'; $other='B-BTC_USDT'; $pairs=[$pair,$other];
$catalog=[
    ['pair'=>$pair,'status'=>'active','target_currency_short_name'=>'BTC','base_currency_short_name'=>'INR'],
    ['pair'=>$other,'status'=>'active','target_currency_short_name'=>'BTC','base_currency_short_name'=>'USDT'],
];
$key=static fn(int $v):string=>str_pad(dechex($v),32,'0',STR_PAD_LEFT);
$from=$mode==='first' ? 0 : 720; $to=$mode==='first' ? 720 : 1440;
$id=$mode==='first' ? 0 : (int)(PricedOrder($db,$a,$key(1))['id']??0);
if ($mode==='second') {
    verify_soak($id>0 && (int)PricedOrder($db,$a,$id)['remaining_lots']===3 &&
        WorkerStatus($db,'market_sync')['phase']==='running','Backup did not preserve the unfinished order and interrupted worker.');
}
for ($minute=$from;$minute<$to;$minute++) {
    $now=$start+$minute*60000;
    $outage=($minute>=310 && $minute<=319)||($minute>=950 && $minute<=956);
    $price=in_array($minute,[1000,1010],true) ? '50000.00' : '40000.00';
    $bar=['time'=>$now-60000,'open'=>$price,'high'=>$price,'low'=>$price,'close'=>$price,'volume'=>'1'];
    $fetch=static function (string $kind,array $args) use ($outage,$catalog,$bar): array {
        if ($outage) { throw new RuntimeException('Synthetic market outage.'); }
        return $kind==='markets' ? $catalog : [$bar];
    };
    $sync=acts_market_worker_tick($db,$pairs,$fetch,static fn():int=>$now);
    verify_soak($sync['state']===($outage ? 'failed' : 'healthy') && $sync['synced']===($outage ? 0 : 2),
        'Unexpected market sync at virtual minute '.$minute);
    if (in_array($minute,[310,950],true)) {
        $cash=PricedWallet($db,$a,$pair);
        $fill=acts_priced_paper_buy($db,$sa,$inr,$pair,1,$key(100+$minute),$fetch,$now);
        verify_soak(!$fill['filled'] && $fill['reason']==='MARKET_UNAVAILABLE' && PricedWallet($db,$a,$pair)===$cash,
            'Outage allowed a new simulated settlement.');
    }
    if (in_array($minute,[312,952],true)) {
        verify_soak((int)MarketSnapshot($db,$pair)['failure_streak']===3 &&
            (int)MarketSnapshot($db,$pair)['warning_since_ms']===$now,'Repeated outage had no warning.');
    }
    if (in_array($minute,[320,957],true)) {
        verify_soak(MarketSnapshot($db,$pair)['warning_since_ms']===null &&
            acts_market_worker_health($db,$now)['state']==='healthy','Market recovery left a stale warning.');
    }
    switch ($minute) {
        case 10:
            $out=acts_priced_paper_trade($db,$sa,$inr,$pair,5,$key(1),'buy',$fetch,$now,reserve:true);
            $id=(int)($out['id']??0);
            verify_soak($id>0 && ($out['accepted']??false) && !$out['live'],'Failed to reserve fictional INR order.');
            break;
        case 11:
            verify_soak(acts_priced_order_fill($db,$sa,$id,2,$key(2),$fetch,$now)['filled'],'First partial fill failed.');
            break;
        case 20:
            verify_soak(acts_priced_paper_buy($db,$sa,$usdt,$other,2,$key(3),$fetch,$now)['filled'],'USDT demo buy failed.');
            break;
        case 720:
            verify_soak((int)WorkerStatus($db,'market_sync')['recovery_count']===1 &&
                (int)WorkerStatus($db,'market_sync')['last_recovery_ms']===$now &&
                acts_priced_order_fill($db,$sa,$id,1,$key(4),$fetch,$now)['filled'] &&
                acts_priced_order_fill($db,$sa,$id,1,$key(4),$fetch,$now)['reason']==='ALREADY_SIMULATED',
                'Resume or request-key replay failed after the checkpoint.');
            break;
        case 721:
            verify_soak(acts_priced_order_cancel($db,$sa,$id) &&
                (int)acts_priced_order_holds($db,$a,$pair)['cash_held']===0,'Outstanding INR hold was not released.');
            break;
        case 1000:
            verify_soak(acts_priced_paper_trade($db,$sa,$inr,$pair,1,$key(5),'sell',$fetch,$now)['filled'],
                'INR paper sell failed.');
            break;
        case 1010:
            verify_soak(acts_priced_paper_trade($db,$sa,$usdt,$other,1,$key(6),'sell',$fetch,$now)['filled'],
                'USDT paper sell failed.');
            break;
    }
}
if ($mode==='first') {
    $lock=acts_market_worker_lock($db);
    $held=mysqli_fetch_row(mysqli_execute_query($db,'SELECT GET_LOCK(?,0)',[$lock]))[0];
    verify_soak((int)$held===1,'Unable to start interrupted worker fixture.');
    WorkerStatusNew($db,['key'=>'market_sync','now'=>$start+719*60000+500,'pairs'=>$pairs]);
    mysqli_close($db); // Preserve the in-progress marker, lose its lock, then restart via a new process.
    echo "PASS: first 720 virtual minutes, outage warning, and a recoverable checkpoint with an open order.\n";
    exit(0);
}
verify_soak(RiskControlStat($db,0,$admin,1),'Could not restore paper stop.');
$dash=acts_paper_dashboard($db,$sa); $noOther=acts_paper_dashboard($db,$sb);
$w=$dash['groups']['INR'][0]; $u=$dash['groups']['USDT'][0];
verify_soak(!$dash['review'] && !$dash['paper_open'] && !$dash['live'] && $dash['orders']===[] &&
    count($dash['fills'])===5 && $w['available_cash']===999297 && $w['available_lots']===2 &&
    $w['pnl']===99 && $w['fees']===3 && $u['available_cash']===99698 && $u['available_lots']===1 &&
    $u['pnl']===99 && $u['fees']===2 && $noOther['groups']===['INR'=>[],'USDT'=>[]] &&
    count(MarketSnapshots($db,[]))===2 && (int)WorkerStatus($db,'market_sync')['recovery_count']===1,
    'Final wallet, fees, settled fills, monitoring or user isolation failed verification.');
mysqli_close($db);
echo "PASS: 1,440 virtual market minutes; final INR and USDT wallets, orders, fees, and realized P&L match.\n";
