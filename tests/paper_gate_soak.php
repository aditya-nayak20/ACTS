<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli'||getenv('GITHUB_ACTIONS')!=='true'||getenv('ACTS_ENV')!=='test'||
    getenv('ACTS_DB_HOST')!=='127.0.0.1'||getenv('ACTS_DB_NAME')!=='acts_test_gate_soak'){exit(1);}
require __DIR__.'/../private/config/db.php';
require_once __DIR__.'/../private/services/strategy.php';
require_once __DIR__.'/../private/services/market_worker.php';
require_once __DIR__.'/../private/services/auto_paper.php';
require_once __DIR__.'/../private/services/paper_drawdown_entry_gate.php';

function soak_expect(bool $ok,string $msg): void { if (!$ok) { throw new RuntimeException($msg); } }
const GATE_START=1800100800000;
const GATE_RACE_MINUTE=100;
const GATE_PAIR_INR='I-GATESOAK_INR';
const GATE_PAIR_USDT='B-GATESOAK_USDT';
const GATE_RACE_KEY='1234567890abcdef1234567890abcdef';
function gate_fixture(int $now,array $prices,bool $outage=false): callable
{
    $catalog=[
        ['pair'=>GATE_PAIR_INR,'status'=>'active','target_currency_short_name'=>'GATESOAK','base_currency_short_name'=>'INR'],
        ['pair'=>GATE_PAIR_USDT,'status'=>'active','target_currency_short_name'=>'GATESOAK','base_currency_short_name'=>'USDT'],
    ];
    return static function(string $kind,array $q) use($now,$prices,$outage,$catalog):array {
        if ($outage) { throw new RuntimeException('Synthetic feed outage.'); }
        if ($kind==='markets') { return $catalog; }
        return array_map(static fn(int $i):array=>['time'=>$now-60000*($i+1),'open'=>$prices[$i],
            'high'=>$prices[$i],'low'=>$prices[$i],'close'=>$prices[$i],'volume'=>'1'],array_keys($prices));
    };
}
function gate_id($db,string $email): int
{
    return (int)(mysqli_fetch_row(mysqli_execute_query($db,'SELECT id FROM app_user WHERE email=?',[$email]))[0]??0);
}
$db=acts_app_db();
if (($argv[1]??'')==='race-worker') {
    // Both subprocesses run the actual entry point with the same request.
    // A restrictive DB/environment guard above prevents any real account use.
    $owner=gate_id($db,'gate-soak-owner@example.invalid');
    $strategy=(int)(mysqli_fetch_row(mysqli_query($db,"SELECT id FROM app_strategy WHERE title='Gate soak INR' AND user=0"))[0]??0);
    soak_expect($owner>0&&$strategy>0&&acts_drawdown_entry_gate_state($db)===1,'Race fixture unavailable');
    mysqli_query($db,'SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
    $now=GATE_START+GATE_RACE_MINUTE*60000;
    $r=acts_priced_paper_buy($db,['acts_user_id'=>$owner],$strategy,GATE_PAIR_INR,1,GATE_RACE_KEY,gate_fixture($now,['40800.00']),$now);
    echo json_encode($r,JSON_THROW_ON_ERROR).PHP_EOL;mysqli_close($db);exit(0);
}
soak_expect(($argv[1]??'')==='run','Invalid fixture mode');
$started=microtime(true);
$user=static fn(string $email,string $role):int=>UserNew($db,['email'=>$email,'display_name'=>'Gate soak fixture','role'=>$role,
    'password_hash'=>password_hash(bin2hex(random_bytes(20)),PASSWORD_BCRYPT)]);
$owner=$user('gate-soak-owner@example.invalid','user');$stranger=$user('gate-soak-stranger@example.invalid','user');
$admin=$user('gate-soak-admin@example.invalid','admin');$sa=['acts_user_id'=>$admin];$s=['acts_user_id'=>$owner];$other=['acts_user_id'=>$stranger];
$quotes=['INR'=>GATE_PAIR_INR,'USDT'=>GATE_PAIR_USDT];$strategies=[];$plans=[];$principals=['INR'=>50000,'USDT'=>60000];
soak_expect(min($owner,$stranger,$admin)>0&&acts_drawdown_entry_gate_state($db)===0,'Fresh disposable gate default OFF');
foreach($quotes as $quote=>$pair) {
    $v=acts_strategy_create_version($db,$sa,$quote,'Gate soak '.$quote,'100.00',true,'momentum','0.50');
    soak_expect($v>0&&acts_strategy_action($db,$sa,'approve',$v)&&acts_strategy_action($db,$s,'enable',$v,'100.00')&&
        acts_auto_paper_enable($db,$s,$v,$pair,'ENABLE PAPER AUTO',true)&&acts_priced_funding_save($db,$s,$quote,$principals[$quote])&&
        acts_drawdown_bootstrap_authorize($db,$s,$quote,true)['state']==='PRISTINE_BOOTSTRAP_AUTHORIZED'&&
        acts_drawdown_pristine_optin_authorize($db,$s,$quote,true)['state']==='PRISTINE_OPTIN_EMPTY_MONITOR_ONLY','Dynamic authorized quote '.$quote);
    $strategies[$quote]=$v;
    foreach(AutoPaperPlans($db,['owner'=>$owner]) as $row){if($row['pair']===$pair){$plans[$quote]=(int)$row['id'];}}
    soak_expect(($plans[$quote]??0)>0&&acts_strategy_action($db,$other,'enable',$v,'100.00')&&
        acts_auto_paper_enable($db,$other,$v,$pair,'ENABLE PAPER AUTO'),'Owner isolation fixture');
    foreach([1=>'39000.00',2=>'38000.00'] as $distance=>$price) {
        $at=GATE_START-$distance*60000;
        $bar=acts_history_bar($pair,'1m',['open_time_ms'=>$at-60000,'open'=>$price,'high'=>$price,'low'=>$price,'close'=>$price,'volume'=>'1'],$at);
        soak_expect($bar!==null&&CandleHistoryNew($db,$bar),'Verified auto lookback fixture');
    }
}
soak_expect(acts_drawdown_entry_gate_enable($db,$sa,'ENABLE PAPER DRAWDOWN GATE')&&RiskControlStat($db,1,$admin,0),'Synthetic gate ON; explicitly resume test paper only');
putenv('ACTS_ENABLE_PAPER_AUTOMATION=1');
$priceAt=static fn(int $i):string=>match(true){$i===-2=>'38000.00',$i===-1=>'39000.00',$i===0=>'40000.00',$i===1=>'40400.00',$i>=175=>'45000.00',default=>'40800.00'};
$counts=['buys'=>['INR'=>0,'USDT'=>0],'exits'=>['INR'=>0,'USDT'=>0],'captures'=>['INR'=>0,'USDT'=>0]];
$marketTicks=0;$noTrade=0;
$wallet=static fn(string $quote):?array=>PricedWallet($db,$owner,$quotes[$quote]);
for($minute=0;$minute<180;$minute++) {
    $now=GATE_START+$minute*60000;$prices=[$priceAt($minute),$priceAt($minute-1),$priceAt($minute-2)];
    $outage=$minute===45;
    $fixture=gate_fixture($now,$prices,$outage);
    $sync=acts_market_worker_tick($db,array_values($quotes),$fixture,static fn():int=>$now);
    soak_expect($sync['state']===($outage?'failed':'healthy'),'Market minute '.$minute);
    $marketTicks++;
    if ($outage) {
        foreach($quotes as $quote=>$pair) {
            $before=$wallet($quote);
            $r=acts_priced_paper_buy($db,$s,$strategies[$quote],$pair,1,bin2hex(random_bytes(16)),$fixture,$now);
            soak_expect(!$r['filled']&&$r['reason']==='MARKET_UNAVAILABLE'&&$wallet($quote)===$before,'Outage leaves quote unchanged '.$quote);
            soak_expect(acts_paper_capture_equity($db,$s,$quote,$now)['state']==='REVIEW_REQUIRED','Outage cannot fabricate sample '.$quote);
        }
        echo "PASS: virtual minute 45 outage blocks both quote BUYs and equity capture.\n";
        continue;
    }
    // First three successive signals rely on actual automatic pre-BUY
    // capture: no manual sample is created between these ticks.
    foreach($quotes as $quote=>$pair) {
        if ($minute>=3) {
            $capture=acts_paper_capture_equity($db,$s,$quote,$now);
            soak_expect($capture['state']==='CAPTURED','Capture '.$quote.' minute '.$minute.': '.$capture['state']);
            $counts['captures'][$quote]++;
        }
        if ($minute===0) {
            $bad=acts_priced_paper_trade($db,$s,$strategies[$quote],$pair,1,str_repeat('a',32),'buy',$fixture,$now,
                auto:['id'=>$plans[$quote],'candle'=>$now-60000,'close'=>40000000000,'exit'=>null,'rule'=>['signal_rule'=>'momentum','signal_min_move_bps'=>50]]);
            soak_expect($bad['reason']==='DRAWDOWN_AUTO_REQUEST_KEY_MISMATCH'&&$wallet($quote)===null,'Wrong automatic key rejected '.$quote);
        }
        $r=acts_auto_paper_tick($db,$plans[$quote],$fixture,$now);
        if ($minute<3) {
            soak_expect($r['filled']&&$r['reason']==='PRICED_PAPER_FILL'&&(int)$wallet($quote)['lots']===$minute+1,
                'Successive actual automatic BUY '.$quote.' minute '.$minute.': '.$r['reason']);
            $counts['buys'][$quote]++;
            if ($minute>0) {
                $sample=PaperEquitySnapshot($db,$owner,$quote,$now);
                soak_expect($sample!==null,'Automatic current-minute sample absent '.$quote);
                $counts['captures'][$quote]++;
            }
        } elseif ($minute>=175&&$r['filled']) {
            soak_expect($r['reason']==='PAPER_TAKE_PROFIT_FILL','Expected independent protective exit '.$quote);
            $counts['exits'][$quote]++;
        } else {
            soak_expect(!$r['filled'],'Unexpected signal fill '.$quote.' minute '.$minute.': '.$r['reason']);
            $noTrade++;
        }
    }
    if ($minute===2) {
        echo "PASS: three consecutive automatic BUYs in each quote, with two current-minute samples generated automatically per quote.\n";
        foreach($quotes as $quote=>$pair) {
            $r=acts_priced_paper_buy($db,$other,$strategies[$quote],$pair,1,bin2hex(random_bytes(16)),$fixture,$now);
            soak_expect($r['reason']==='DRAWDOWN_OPTIN_NOT_RECORDED'&&PricedWallet($db,$stranger,$pair)===null,'Other owner cannot reuse readiness '.$quote);
        }
        echo "PASS: second owner on same pairs cannot borrow either consent.\n";
    }
    if ($minute===GATE_RACE_MINUTE) {
        $before=(int)$wallet('INR')['lots'];$children=[];
        // Two independent processes invoke the same real settlement key.
        // Start both before reading either output; locked idempotency admits
        // exactly one fill irrespective of which process wins.
        foreach([1,2] as $_) {
            $pipes=[];$p=proc_open([PHP_BINARY,__FILE__,'race-worker'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
            soak_expect(is_resource($p),'Concurrent child start');fclose($pipes[0]);$children[]=[$p,$pipes];
        }
        $reasons=[];
        foreach($children as [$p,$pipes]) {
            $out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
            soak_expect(proc_close($p)===0,'Race worker failed: '.$err);
            $r=json_decode($out,true,512,JSON_THROW_ON_ERROR);
            soak_expect($r['filled']&&!$r['live'],'Race result invalid');$reasons[]=$r['reason'];
        }
        sort($reasons);
        soak_expect($reasons===['ALREADY_SIMULATED','PRICED_PAPER_FILL']&&(int)$wallet('INR')['lots']===$before+1&&
            (int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT COUNT(*) FROM app_priced_fill WHERE user=? AND request_key=?',[$owner,GATE_RACE_KEY]))[0]===1,'Concurrent key admitted multiple fills');
        $counts['buys']['INR']++;
        echo "PASS: concurrent independent transactions with one key produce one actual fill and one idempotent replay.\n";
    }
    if ($minute===120) {
        // Old source data in only INR. USDT retains its independent proof.
        mysqli_execute_query($db,"UPDATE app_candle_history SET close_price=40399,low_price=40399 WHERE pair=? AND candle_interval='1m' AND open_time_ms=?",
            [GATE_PAIR_INR,GATE_START]);
        try {
            $before=$wallet('INR');
            $r=acts_priced_paper_buy($db,$s,$strategies['INR'],GATE_PAIR_INR,1,bin2hex(random_bytes(16)),$fixture,$now);
            soak_expect($r['reason']==='DRAWDOWN_PRISTINE_OPTIN_REVIEW_REQUIRED'&&$wallet('INR')===$before,'Old source tamper accepted');
            $r=acts_priced_paper_buy($db,$s,$strategies['USDT'],GATE_PAIR_USDT,1,bin2hex(random_bytes(16)),$fixture,$now);
            soak_expect($r['filled'],'Independent USDT quote unexpectedly blocked: '.$r['reason']);$counts['buys']['USDT']++;
        } finally {
            mysqli_execute_query($db,"UPDATE app_candle_history SET close_price=40400,low_price=40400 WHERE pair=? AND candle_interval='1m' AND open_time_ms=?",
                [GATE_PAIR_INR,GATE_START]);
        }
        echo "PASS: tampering old INR candle blocks its BUY, but independently verified USDT still settles.\n";
    }
}
soak_expect(RiskControlStat($db,0,$admin,1),'Restore separate paper pause after synthetic run');
foreach($quotes as $quote=>$pair) {
    soak_expect($counts['buys'][$quote]===4&&$counts['exits'][$quote]===4&&$counts['captures'][$quote]===178&&
        (int)$wallet($quote)['lots']===0&&acts_account_paper_risk($db,$owner,$quote)['exposure']===0&&
        PricedWallet($db,$stranger,$pair)===null,'Final wallet/exposure/count mismatch '.$quote.': '.json_encode($counts));
    $r=acts_drawdown_checkpoint_refresh($db,$s,$quote);
    soak_expect($r['state']==='CHECKPOINT_RECORDED'&&$r['checkpoint']['verified_samples']===178,'Durable full replay '.$quote);
}
mysqli_close($db);
// Fresh connection, not a new or reconstructed database. Verify durable
// controls, receipts, exact restored scope and both complete proof horizons.
$db=acts_app_db();
foreach($quotes as $quote=>$pair) {
    mysqli_begin_transaction($db,MYSQLI_TRANS_START_READ_ONLY|MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
    $r=acts_funded_equity_report($db,$owner,$quote);
    soak_expect($r['state']==='RECORDED_SAMPLES_VERIFIED'&&$r['verified_samples']===178&&$r['checkpoint_verified_samples']===178&&
        $r['current_principal_minor']===$principals[$quote]&&$r['adjusted_sampled_peak_minor']>=$principals[$quote],
        'Persisted evidence mismatch '.$quote);
    mysqli_commit($db);
}
soak_expect(acts_drawdown_entry_gate_state($db)===1&&(int)RiskControl($db,'paper_entries')['status']===0&&$marketTicks===180,'Persisted gate and independent pause expected');
mysqli_close($db);
echo "PASS: 180 accelerated gate-ON market minutes, 356 verified samples, 8 BUYs, 8 TP SELLs, zero open exposure; both checkpoints persist after reconnect. No real trades. Elapsed isolated CI seconds: ".round(microtime(true)-$started,2)."; no-signal checks: ".$noTrade."\n";
