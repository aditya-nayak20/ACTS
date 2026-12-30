<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli'||getenv('GITHUB_ACTIONS')!=='true'||getenv('ACTS_ENV')!=='test'||
    getenv('ACTS_DB_HOST')!=='127.0.0.1'||
    !in_array(getenv('ACTS_DB_NAME'),['acts_test_gate_soak','acts_test_gate_soak_restore'],true)){exit(1);}
require __DIR__.'/../private/config/db.php';
require_once __DIR__.'/../private/services/strategy.php';
require_once __DIR__.'/../private/services/market_worker.php';
require_once __DIR__.'/../private/services/paper_drawdown_entry_gate.php';

function restore_expect(bool $ok,string $msg): void { if (!$ok) { throw new RuntimeException($msg); } }
const RESTORE_START=1800100800000;const RESTORE_KEY='fedcba0987654321fedcba0987654321';
function restore_price(int $minute): string { return $minute>=710?'50000.00':'45000.00'; }
function restore_fetch(int $minute): callable
{
    $now=RESTORE_START+$minute*60000;$p=restore_price($minute);
    $bar=['time'=>$now-60000,'open'=>$p,'high'=>$p,'low'=>$p,'close'=>$p,'volume'=>'1'];
    $catalog=[['pair'=>'I-GATESOAK_INR','status'=>'active','target_currency_short_name'=>'GATESOAK','base_currency_short_name'=>'INR'],
        ['pair'=>'B-GATESOAK_USDT','status'=>'active','target_currency_short_name'=>'GATESOAK','base_currency_short_name'=>'USDT']];
    return static fn(string $kind,array $q):array=>$kind==='markets'?$catalog:[$bar];
}
$db=acts_app_db();$mode=$argv[1]??'';
$owner=(int)mysqli_fetch_row(mysqli_query($db,"SELECT id FROM app_user WHERE email='gate-soak-owner@example.invalid'"))[0];
$stranger=(int)mysqli_fetch_row(mysqli_query($db,"SELECT id FROM app_user WHERE email='gate-soak-stranger@example.invalid'"))[0];
$admin=(int)mysqli_fetch_row(mysqli_query($db,"SELECT id FROM app_user WHERE email='gate-soak-admin@example.invalid'"))[0];
$s=['acts_user_id'=>$owner];$other=['acts_user_id'=>$stranger];
$pairs=['INR'=>'I-GATESOAK_INR','USDT'=>'B-GATESOAK_USDT'];$strategies=[];
foreach ($pairs as $quote=>$pair) {
    $strategies[$quote]=(int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT id FROM app_strategy WHERE title=?',['Gate soak '.$quote]))[0];
}
restore_expect(min($owner,$stranger,$admin,...array_values($strategies))>0&&acts_drawdown_entry_gate_state($db)===1,'Enabled fixture identities');
$sync=static function(int $m) use($db,$pairs):void {
    $now=RESTORE_START+$m*60000;
    $r=acts_market_worker_tick($db,array_values($pairs),restore_fetch($m),static fn():int=>$now);
    restore_expect($r['state']==='healthy'&&$r['synced']===2,'Sync minute '.$m);
};
$capture=static function(int $m) use($db,$s,$pairs):void {
    foreach ($pairs as $quote=>$pair) {
        $r=acts_paper_capture_equity($db,$s,$quote,RESTORE_START+$m*60000);
        restore_expect($r['state']==='CAPTURED','Capture '.$quote.' minute '.$m.': '.$r['state']);
    }
};
$record=static function(int $n) use($db,$s,$pairs):void {
    foreach($pairs as $quote=>$pair) {
        $r=acts_drawdown_checkpoint_refresh($db,$s,$quote);
        restore_expect($r['state']==='CHECKPOINT_RECORDED'&&$r['checkpoint']['verified_samples']===$n,'Checkpoint '.$quote);
    }
};
$wallet=static fn(string $quote):?array=>PricedWallet($db,$owner,$pairs[$quote]);
$buy=static fn(string $quote,int $m,int $lots,string $key):array=>acts_priced_paper_buy($db,$s,$strategies[$quote],$pairs[$quote],
    $lots,$key,restore_fetch($m),RESTORE_START+$m*60000);
$key=static fn(string $label):string=>substr(hash('sha256','restore-fixture-'.$label),0,32);
$report=static function(string $quote) use($db,$owner):array {
    mysqli_query($db,'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    mysqli_begin_transaction($db,MYSQLI_TRANS_START_READ_ONLY|MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
    try {$r=acts_funded_equity_report($db,$owner,$quote);mysqli_commit($db);return $r;}
    catch(Throwable $e){mysqli_rollback($db);throw $e;}
};
if ($mode==='exact-fingerprint') {
    // Actual dump/restore must preserve every saved row, including approval,
    // principal, sample/proof digests and the gate actor/timestamps. Hash only.
    $data=[];
    $tables=mysqli_fetch_all(mysqli_query($db,"SELECT TABLE_NAME FROM information_schema.TABLES
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME"),MYSQLI_ASSOC);
    foreach($tables as $table) {
        $name=$table['TABLE_NAME'];
        restore_expect(preg_match('/\Aapp_[a-z0-9_]+\z/',$name)===1,'Unexpected table');
        $data[$name]=mysqli_fetch_all(mysqli_query($db,"SELECT * FROM `$name` ORDER BY id"),MYSQLI_ASSOC);
    }
    echo hash('sha256',json_encode($data,JSON_THROW_ON_ERROR)).PHP_EOL;
    mysqli_close($db);exit(0);
}
if ($mode==='business-fingerprint') {
    // After independent forward execution, actual wall-clock/audit digests
    // of new fills can differ. Compare economic state and proof horizons,
    // and separately prove each branch's entire source history independently.
    $queries=[
        'SELECT user,pair,cash_minor,lots,status FROM app_priced_wallet ORDER BY user,pair',
        'SELECT user,quote,pair,opening_minor,receipt_sha256 FROM app_priced_wallet_funding ORDER BY user,pair',
        'SELECT user,pair,request_key,side,lots,remaining_lots,status,limit_micros,hold_per_lot FROM app_priced_order ORDER BY id',
        'SELECT user,pair,request_key,side,lots,notional_minor,fee_minor,released_cost_minor,close_micros,candle_open_ms,observed_ms,priced_order_id,status FROM app_priced_fill ORDER BY id',
        'SELECT user,quote,bucket_ms,wallet_set,wallet_count,equity_minor FROM app_paper_equity_snapshot ORDER BY user,quote,bucket_ms',
        'SELECT user,quote,bucket_ms,principal_minor FROM app_paper_equity_evidence ORDER BY user,quote,bucket_ms',
        'SELECT user,quote,verified_samples,last_bucket_ms,peak_gain_minor,bootstrap_sha256 FROM app_paper_drawdown_checkpoint ORDER BY user,quote,verified_samples',
        'SELECT user,quote,optin_sha256 FROM app_paper_drawdown_pristine_optin ORDER BY user,quote',
        'SELECT user,status,`by`,control_key FROM app_risk_control ORDER BY id',
    ];$rows=[];
    foreach($queries as $q){$rows[]=mysqli_fetch_all(mysqli_query($db,$q),MYSQLI_ASSOC);}
    foreach(array_keys($pairs) as $quote) {$r=$report($quote);restore_expect($r['state']==='RECORDED_SAMPLES_VERIFIED'&&$r['verified_samples']===718&&$r['checkpoint_verified_samples']===718,'Final proof not verified');$rows[]=$r;}
    echo hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR)).PHP_EOL;mysqli_close($db);exit(0);
}
if ($mode==='prepare') {
    restore_expect(getenv('ACTS_DB_NAME')==='acts_test_gate_soak'&&(int)RiskControl($db,'paper_entries')['status']===0&&RiskControlStat($db,1,$admin,0),'Prepare paused fixture');
    $sync(180);$capture(180);
    $r=acts_priced_paper_trade($db,$s,$strategies['INR'],$pairs['INR'],3,RESTORE_KEY,'buy',restore_fetch(180),RESTORE_START+180*60000,reserve:true,ttl:240);
    $id=(int)($r['id']??0);
    restore_expect(($r['accepted']??false)&&$id>0,'Prepare verified reservation: '.($r['reason']??'none'));
    $fill=acts_priced_order_fill($db,$s,$id,1,$key('initial-partial'),restore_fetch(180),RESTORE_START+180*60000);
    restore_expect($fill['filled'],'Prepare partial fill: '.$fill['reason']);
    $b=$buy('USDT',180,2,$key('initial-usdt'));
    restore_expect($b['filled'],'Prepare USDT position: '.$b['reason']);
    restore_expect(RiskControlStat($db,0,$admin,1),'Pause before backup');
    $sync(181);$capture(181);$record(180);
    restore_expect((int)PricedOrder($db,$owner,$id)['remaining_lots']===2&&(int)$wallet('INR')['lots']===1&&
        (int)$wallet('USDT')['lots']===2&&acts_drawdown_entry_gate_state($db)===1,'Open holds at gate-ON checkpoint');
    echo "PASS: gate-ON/entries-paused backup checkpoint contains verified 180 samples per quote, open INR reservation and both positions.\n";
    mysqli_close($db);exit(0);
}
restore_expect($mode==='resume','Invalid mode');
$started=microtime(true);
$id=(int)(PricedOrder($db,$owner,RESTORE_KEY)['id']??0);
restore_expect($id>0&&(int)PricedOrder($db,$owner,$id)['remaining_lots']===2&&
    (int)$wallet('INR')['lots']===1&&(int)$wallet('USDT')['lots']===2&&
    (int)RiskControl($db,'paper_entries')['status']===0,'Preserved open reservation and paused controls');
foreach($pairs as $quote=>$pair) {
    $r=$report($quote);restore_expect($r['state']==='RECORDED_SAMPLES_VERIFIED'&&$r['verified_samples']===180&&$r['checkpoint_verified_samples']===180,'Backup proof '.$quote);
}
restore_expect(RiskControlStat($db,1,$admin,0),'Explicit simulated resume');
for($m=182;$m<720;$m++) {
    $sync($m);$capture($m);
    $now=RESTORE_START+$m*60000;
    if ($m===182) {
        $fill=acts_priced_order_fill($db,$s,$id,1,$key('restored-partial'),restore_fetch($m),$now);
        restore_expect($fill['filled']&&(int)PricedOrder($db,$owner,$id)['remaining_lots']===1&&
            acts_priced_order_fill($db,$other,$id,1,$key('wrong-owner'),restore_fetch($m),$now)['reason']==='ORDER_UNAVAILABLE'&&
            acts_priced_order_fill($db,$s,$id,1,$key('restored-partial'),restore_fetch($m),$now)['reason']==='ALREADY_SIMULATED','Guarded partial fill/idempotency after restore: '.$fill['reason']);
        restore_expect(acts_priced_order_cancel($db,$s,$id)&&(int)acts_priced_order_holds($db,$owner,$pairs['INR'])['cash_held']===0,
            'Existing cancellation releases hold');
        echo "PASS: post-checkpoint guarded partial fill, replay, other-owner denial and cancel.\n";
    }
    if ($m===700) {
        // After 700 virtual minutes, replay the COMPLETE source history.
        // An old raw candle anchored before the dump still cannot change.
        mysqli_execute_query($db,"UPDATE app_candle_history SET close_price=40399,low_price=40399 WHERE pair=? AND candle_interval='1m' AND open_time_ms=?",
            [$pairs['INR'],RESTORE_START]);
        try {
            $before=$wallet('INR');$b=$buy('INR',$m,1,$key('tamper-denial'));
            restore_expect($b['reason']==='DRAWDOWN_PRISTINE_OPTIN_REVIEW_REQUIRED'&&$wallet('INR')===$before,'Restored historical tamper accepted');
        } finally {
            mysqli_execute_query($db,"UPDATE app_candle_history SET close_price=40400,low_price=40400 WHERE pair=? AND candle_interval='1m' AND open_time_ms=?",
                [$pairs['INR'],RESTORE_START]);
        }
        foreach($pairs as $quote=>$pair) {
            $begin=microtime(true);
            $b=$buy($quote,$m,1,$key('long-buy-'.$quote));
            restore_expect($b['filled']&&(int)$wallet($quote)['lots']===3,'Long-history guard '.$quote.': '.$b['reason']);
            echo "PASS: ".$quote." actual guarded BUY after 699+ sample prefix; isolated seconds ".round(microtime(true)-$begin,3).".\n";
        }
        echo "PASS: raw candle from before backup still fails closed after complete-history replay.\n";
    }
    if($m===710) {
        foreach($pairs as $quote=>$pair) {
            $r=acts_priced_paper_trade($db,$s,$strategies[$quote],$pair,3,$key('final-sell-'.$quote),'sell',restore_fetch($m),$now);
            restore_expect($r['filled']&&(int)$wallet($quote)['lots']===0,'Final SELL '.$quote.': '.$r['reason']);
        }
    }
}
restore_expect(RiskControlStat($db,0,$admin,1),'Pause independently after continuation');$record(718);
foreach($pairs as $quote=>$pair) {
    $r=$report($quote);
    restore_expect($r['state']==='RECORDED_SAMPLES_VERIFIED'&&$r['verified_samples']===718&&$r['checkpoint_verified_samples']===718&&
        (int)$wallet($quote)['lots']===0&&acts_account_paper_risk($db,$owner,$quote)['exposure']===0,'Final reconciled complete proof '.$quote);
}
mysqli_close($db);
echo "PASS: 720 virtual minutes from gate-ON start, 1436 verified quote samples, preserved anchored peak, zero exposure. Continuation isolated seconds ".round(microtime(true)-$started,2).".\n";
