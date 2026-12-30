<?php
declare(strict_types=1);
require __DIR__.'/../private/services/paper_drawdown_entry_gate.php';
function entry_expect(bool $ok,string $label): void { if (!$ok) { throw new RuntimeException($label); } echo "PASS: $label\n"; }
entry_expect(acts_drawdown_entry_clock_matches(1800000000000,1800000059999)&&
    !acts_drawdown_entry_clock_matches(1800000000000,1800000060000)&&!acts_drawdown_entry_clock_matches(1800000000000,1799999999999),
    'Guard never authorizes a candidate after its verified minute window');
if (($argv[1]??'')!=='--db') { exit(0); }
if (PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='test'||getenv('ACTS_DB_NAME')!=='acts_test') { exit(1); }
require __DIR__.'/../private/config/db.php';
require_once __DIR__.'/../private/services/strategy.php';
require_once __DIR__.'/../private/services/auto_paper.php';
require_once __DIR__.'/../private/services/market_worker.php';
$db=acts_app_db();
$admin=(int)mysqli_fetch_row(mysqli_query($db,"SELECT id FROM app_user WHERE email='c@example.invalid'"))[0];$sa=['acts_user_id'=>$admin];
$version=acts_strategy_create_version($db,$sa,'INR','Transactional drawdown guard fixture','100.00',true,'momentum','0.50');
entry_expect($version>0&&acts_strategy_action($db,$sa,'approve',$version)&&acts_drawdown_entry_gate_state($db)===0,'Migration default OFF and approved strategy');
$names=['manual','auto','stop','legacy','cap','sampled'];$u=[];$s=[];$pairs=[];
foreach($names as $name) {
    $u[$name]=UserNew($db,['email'=>'entry-gate-'.$name.'@example.invalid','display_name'=>'Entry gate fixture','role'=>'user','password_hash'=>password_hash(bin2hex(random_bytes(20)),PASSWORD_BCRYPT)]);
    $s[$name]=['acts_user_id'=>$u[$name]];$pairs[$name]='I-GATE'.strtoupper($name).'_INR';
    entry_expect($u[$name]>0&&acts_strategy_action($db,$s[$name],'enable',$version,'100.00')&&
        acts_auto_paper_enable($db,$s[$name],$version,$pairs[$name],'ENABLE PAPER AUTO',true)&&acts_priced_funding_save($db,$s[$name],'INR',50000),"Dynamic owner and pair: $name");
    if ($name==='cap') {
        $rule=acts_paper_rule_current($db,$u[$name],'INR');$rule['max_drawdown_bps']=1;$form=[];
        foreach($rule as $k=>$v){$form[$k]=acts_demo_amount($v);}
        entry_expect(acts_paper_rule_save($db,$s[$name],'INR',$form),'Exact inclusive dynamic cap');
    }
    if ($name!=='legacy') {
        entry_expect(acts_drawdown_bootstrap_authorize($db,$s[$name],'INR',true)['state']==='PRISTINE_BOOTSTRAP_AUTHORIZED',"Explicit bootstrap: $name");
        if($name!=='sampled') { entry_expect(acts_drawdown_pristine_optin_authorize($db,$s[$name],'INR',true)['state']==='PRISTINE_OPTIN_EMPTY_MONITOR_ONLY',"Explicit pristine consent: $name"); }
    }
}
$now=1800043200000;
$source=static fn(string $pair,int $time,array $prices):callable=>static fn(string $kind,array $q):array=>$kind==='markets'?
    [['pair'=>$pair,'status'=>'active','target_currency_short_name'=>substr($pair,2,-4),'base_currency_short_name'=>'INR']]:
    array_map(static fn(int $i):array=>['time'=>$time-60000*($i+1),'open'=>$prices[$i],'high'=>$prices[$i],'low'=>$prices[$i],'close'=>$prices[$i],'volume'=>'1'],array_keys($prices));
$bar=static function(string $name,int $at,string $price) use($db,$pairs):bool {
    $v=acts_history_bar($pairs[$name],'1m',['open_time_ms'=>$at-60000,'open'=>$price,'high'=>$price,'low'=>$price,'close'=>$price,'volume'=>'1'],$at);
    return $v!==null&&CandleHistoryNew($db,$v);
};
$buy=static fn(string $name,int $at,string $price='40000.00',int $lots=1,?string $key=null):array=>acts_priced_paper_buy($db,$s[$name],$version,$pairs[$name],$lots,$key??bin2hex(random_bytes(16)),$source($pairs[$name],$at,[$price]),$at);
$capture=static fn(string $name,int $at):string=>acts_paper_capture_equity($db,$s[$name],'INR',$at)['state'];
$wallet=static fn(string $name):?array=>PricedWallet($db,$u[$name],$pairs[$name]);
$plan=static fn(string $name):int=>(int)AutoPaperPlans($db,['owner'=>$u[$name]])[0]['id'];
$auto=static function(string $name,int $at,array $p) use($db,$pairs,$source,$plan):array {
    $fixture=$source($pairs[$name],$at,$p);
    entry_expect(acts_market_worker_tick($db,[$pairs[$name]],$fixture,static fn():int=>$at)['state']==='healthy',"Healthy public fixture feed: $name");
    return acts_auto_paper_tick($db,$plan($name),$fixture,$at);
};
try {
    entry_expect(RiskControlStat($db,1,$admin,0)&&$buy('legacy',$now)['filled']&&!acts_drawdown_entry_gate_enable($db,$sa,'ENABLE PAPER DRAWDOWN GATE'),
        'Gate OFF preserves existing legacy paper fill; cannot activate while entries open');
    entry_expect($bar('sampled',$now,'40000.00')&&$buy('sampled',$now)['filled']&&$capture('sampled',$now)==='CAPTURED'&&
        RiskControlStat($db,0,$admin,1)&&acts_drawdown_checkpoint_refresh($db,$s['sampled'],'INR')['state']==='CHECKPOINT_RECORDED'&&
        acts_drawdown_optin_authorize($db,$s['sampled'],'INR',true)['state']==='OPTIN_RECORDED_MONITOR_ONLY','Existing verified history can explicitly opt in while paused');
    entry_expect(!acts_drawdown_entry_gate_enable($db,$s['manual'],'ENABLE PAPER DRAWDOWN GATE')&&
        !acts_drawdown_entry_gate_enable($db,$sa,'WRONG')&&acts_drawdown_entry_gate_enable($db,$sa,'ENABLE PAPER DRAWDOWN GATE')&&
        acts_drawdown_entry_gate_state($db)===1&&(int)RiskControl($db,'paper_entries')['status']===0&&
        !acts_drawdown_entry_gate_enable($db,$sa,'ENABLE PAPER DRAWDOWN GATE')&&RiskControlStat($db,1,$admin,0),
        'Explicit admin paused enable, unauthorized/wrong/repeat rejected; no automatic resume');
    $before=$wallet('legacy');
    entry_expect($buy('legacy',$now)['reason']==='DRAWDOWN_OPTIN_NOT_RECORDED'&&$wallet('legacy')===$before,
        'Legacy scope cannot bypass ON gate; no cash/fill mutation');
    entry_expect($buy('manual',$now)['reason']==='DRAWDOWN_MARKET_DATA_MISSING'&&$wallet('manual')===null&&
        $bar('manual',$now,'40000.00')&&$buy('manual',$now,'40001.00')['reason']==='DRAWDOWN_SETTLEMENT_PRICE_MISMATCH'&&$wallet('manual')===null,
        'Missing and mismatched database price fail before wallet creation');
    entry_expect($bar('cap',$now,'40000.00')&&$buy('cap',$now)['reason']==='DRAWDOWN_LIMIT_REACHED'&&$wallet('cap')===null&&
        PricedWalletFundings($db,['owner'=>$u['cap']])===[],'Inclusive dynamic cap rejects first BUY without funding or fill');
    $key=bin2hex(random_bytes(16));
    $firstManual=$buy('manual',$now,'40000.00',1,$key);
    entry_expect($firstManual['filled'],'Pristine first actual manual BUY: '.$firstManual['reason']);
    $repeat=$buy('manual',$now,'40000.00',1,$key);
    entry_expect($repeat['reason']==='ALREADY_SIMULATED'&&(int)$wallet('manual')['lots']===1,'Idempotent actual BUY replay: '.$repeat['reason']);
    $nextManual=$buy('manual',$now);
    entry_expect($nextManual['reason']==='DRAWDOWN_PRISTINE_OPTIN_AWAITING_VERIFIED_SAMPLE','Next BUY waits for first sample: '.$nextManual['reason']);
    $captureState=$capture('manual',$now);
    entry_expect($captureState==='CAPTURED','Actual first equity sample: '.$captureState);
    entry_expect($buy('sampled',$now)['filled']&&(int)$wallet('sampled')['lots']===2,'Existing verified sampled consent also admits actual BUY');
    $res=acts_priced_paper_trade($db,$s['manual'],$version,$pairs['manual'],2,bin2hex(random_bytes(16)),'buy',$source($pairs['manual'],$now,['40000.00']),$now,reserve:true);
    $id=(int)($res['id']??0);$order=PricedOrder($db,$u['manual'],$id);
    entry_expect(($res['accepted']??false)&&(int)$order['hold_per_lot']===401&&acts_account_paper_risk($db,$u['manual'],'INR')['exposure']===1203&&
        (int)$wallet('manual')['lots']===1,'Actual reserve BUY gate preserves cash and charges no fill fee; hold counted once');
    $one=$now+60000;entry_expect($bar('manual',$one,'39000.00'),'Fresh next-minute DB price');
    $fill=static fn(int $at,string $price='39000.00'):array=>acts_priced_order_fill($db,$s['manual'],$id,1,bin2hex(random_bytes(16)),$source($pairs['manual'],$at,[$price]),$at);
    entry_expect($fill($one)['reason']==='DRAWDOWN_HISTORICAL_SAMPLE_STALE_OR_UNVERIFIED'&&PricedOrder($db,$u['manual'],$id)===$order&&
        $capture('manual',$one)==='CAPTURED','Previous-minute sample blocks partial fill until current equity is saved');
    entry_expect($fill($one)['filled']&&acts_account_paper_risk($db,$u['manual'],'INR')['exposure']===1193&&
        (int)PricedOrder($db,$u['manual'],$id)['remaining_lots']===1&&(int)$wallet('manual')['lots']===2,
        'Actual reserved partial fill releases exactly its one hold slice, net exposure not double counted');
    $before=$wallet('manual');
    mysqli_execute_query($db,"UPDATE app_candle_history SET close_price=39999,low_price=39999 WHERE pair=? AND candle_interval='1m' AND open_time_ms=?",[$pairs['manual'],$now-60000]);
    try {
        entry_expect($fill($one)['reason']==='DRAWDOWN_PRISTINE_OPTIN_REVIEW_REQUIRED'&&$wallet('manual')===$before&&
            (int)PricedOrder($db,$u['manual'],$id)['remaining_lots']===1,'Historical candle tamper fails closed and reservation/fill unaffected');
        entry_expect(acts_priced_order_cancel($db,$s['manual'],$id)&&acts_priced_paper_trade($db,$s['manual'],$version,$pairs['manual'],1,bin2hex(random_bytes(16)),'sell',$source($pairs['manual'],$one,['39000.00']),$one)['filled'],
            'Cancel and SELL remain available despite drawdown-history failure');
    } finally { mysqli_execute_query($db,"UPDATE app_candle_history SET close_price=40000,low_price=40000 WHERE pair=? AND candle_interval='1m' AND open_time_ms=?",[$pairs['manual'],$now-60000]); }
    putenv('ACTS_ENABLE_PAPER_AUTOMATION=1');
    foreach(['auto','stop'] as $name) {
        entry_expect($bar($name,$now-60000,'39000.00')&&$bar($name,$now-120000,'38000.00'),'Contiguous historic automatic DB candles');
        $first=$auto($name,$now,['40000.00','39000.00','38000.00']);
        entry_expect($first['filled']&&(int)$wallet($name)['lots']===1&&$capture($name,$now)==='CAPTURED','Actual auto BUY through enabled gate with verified rule and feed');
        // Deliberately invalidate readiness, then ensure protective SELL
        // still goes through the original path. Restore test-only tamper.
        mysqli_execute_query($db,"UPDATE app_paper_drawdown_pristine_optin SET cap_bps=cap_bps-1 WHERE user=? AND quote='INR'",[$u[$name]]);
        try {
            $price=$name==='auto'?'50000.00':'35000.00';
            $out=$auto($name,$one,[$price,'40000.00','39000.00']);
            entry_expect($out['filled']&&$out['reason']===($name==='auto'?'PAPER_TAKE_PROFIT_FILL':'PAPER_STOP_LOSS_FILL')&&
                (int)$wallet($name)['lots']===0,'Protective exit independent of invalid readiness: '.$name);
        } finally { mysqli_execute_query($db,"UPDATE app_paper_drawdown_pristine_optin SET cap_bps=cap_bps+1 WHERE user=? AND quote='INR'",[$u[$name]]); }
    }
    entry_expect(RiskControlStat($db,0,$admin,1),'Paper entries separately paused after actual synthetic checks');
} finally {
    putenv('ACTS_ENABLE_PAPER_AUTOMATION');
    // Isolated test DB only: restore seeded OFF switch for later regression
    // suites. No production disable path exists.
    mysqli_execute_query($db,"UPDATE app_risk_control SET status=0,`by`=0,modified=created,modified_at=created_at WHERE user=0 AND control_key='paper_drawdown_buy_gate'");
    mysqli_close($db);
}
