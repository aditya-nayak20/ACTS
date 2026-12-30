<?php
declare(strict_types=1);
require __DIR__.'/../private/services/paper_buy_preflight.php';
function candidate_expect(bool $ok,string $label): void { if (!$ok) { throw new RuntimeException($label); } echo "PASS: $label\n"; }
$p=acts_paper_buy_projection(150000000,2,0,0,0,0,50000,1,0,0,true);
candidate_expect($p!==null&&$p['new_reservation_hold_minor']===6&&$p['notional_minor']===3&&$p['fee_minor']===1&&
    $p['reserved_worst_case_fee_minor']===2&&$p['account_fee_charged_at_creation_minor']===0&&$p['reservation_equity_after_minor']===50000&&
    $p['mark_loss_minor']===3&&$p['projected_equity_minor']===49997&&$p['account_exposure_delta_minor']===6,
    'Reservation holds maximum per-lot rounded cash, eventual fill projection conservative, no immediate fee');
candidate_expect(acts_paper_buy_projection(150000000,2,1,3,49999,50000,0,1,2,6,true)===null,'Reservation creation cannot release another existing slice');
if (($argv[1]??'')!=='--db') { exit(0); }
if (PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='test'||getenv('ACTS_DB_NAME')!=='acts_test') { exit(1); }
require __DIR__.'/../private/config/db.php';
require_once __DIR__.'/../private/services/strategy.php';
require_once __DIR__.'/../private/services/auto_paper.php';
require_once __DIR__.'/../private/services/market_worker.php';
$db=acts_app_db();
$user=static fn(string $email):int=>UserNew($db,['email'=>$email,'display_name'=>'Candidate preflight fixture','role'=>'user','password_hash'=>password_hash(bin2hex(random_bytes(20)),PASSWORD_BCRYPT)]);
$owner=$user('reserve-creation-preview@example.invalid');$autoOwner=$user('automatic-buy-preview@example.invalid');
$admin=(int)mysqli_fetch_row(mysqli_query($db,"SELECT id FROM app_user WHERE email='c@example.invalid'"))[0];
$sa=['acts_user_id'=>$admin];$s=['acts_user_id'=>$owner];$as=['acts_user_id'=>$autoOwner];
$version=acts_strategy_create_version($db,$sa,'INR','Candidate preflight fixture','100.00',true,'momentum','0.50');
$pair='I-PRENEWRESERVE_INR';$autoPair='I-PREAUTO_INR';$now=1800024000000;
$market=static fn(string $p):array=>[['pair'=>$p,'status'=>'active','target_currency_short_name'=>substr($p,2,-4),'base_currency_short_name'=>'INR']];
$source=static fn(string $p,int $at,array $prices):callable=>static fn(string $kind,array $q):array=>$kind==='markets'?$market($p):
    array_map(static fn(int $i):array=>['time'=>$at-60000*($i+1),'open'=>$prices[$i],'high'=>$prices[$i],'low'=>$prices[$i],'close'=>$prices[$i],'volume'=>'1'],array_keys($prices));
$bar=static function(string $p,int $at,string $price) use($db):bool {
    $v=acts_history_bar($p,'1m',['open_time_ms'=>$at-60000,'open'=>$price,'high'=>$price,'low'=>$price,'close'=>$price,'volume'=>'1'],$at);
    return $v!==null&&CandleHistoryNew($db,$v);
};
$locked=static function(array $session,callable $fn) use($db):array {
    mysqli_query($db,'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');mysqli_begin_transaction($db);
    try {
        mysqli_fetch_assoc(mysqli_query($db,"SELECT status FROM app_risk_control WHERE user=0 AND control_key='paper_entries' FOR UPDATE"));
        if (!acts_paper_lock_identity($db,$session['acts_user_id'])) { throw new RuntimeException('Fixture owner lock unavailable'); }
        return $fn();
    } finally { mysqli_rollback($db); }
};
$reserve=static fn(int $ttl=60,int $price=150000000):array=>$locked($s,static fn():array=>
    acts_paper_buy_reservation_preflight_locked($db,$s,$version,$pair,2,$now,$now-60000,$price,$ttl));
candidate_expect($owner>0&&$autoOwner>0&&$version>0&&acts_strategy_action($db,$sa,'approve',$version)&&
    acts_strategy_action($db,$s,'enable',$version,'100.00')&&acts_strategy_action($db,$as,'enable',$version,'100.00')&&
    acts_auto_paper_enable($db,$s,$version,$pair,'ENABLE PAPER AUTO')&&acts_auto_paper_enable($db,$as,$version,$autoPair,'ENABLE PAPER AUTO',true)&&
    acts_priced_funding_save($db,$s,'INR',4)&&acts_priced_funding_save($db,$as,'INR',50000)&&
    acts_drawdown_bootstrap_authorize($db,$s,'INR',true)['state']==='PRISTINE_BOOTSTRAP_AUTHORIZED'&&
    acts_drawdown_bootstrap_authorize($db,$as,'INR',true)['state']==='PRISTINE_BOOTSTRAP_AUTHORIZED'&&$bar($pair,$now,'150.00'),
    'Two independent authorized pristine owner and approved saved-pair fixtures');
candidate_expect($reserve(17)['reason']==='INVALID_OR_UNAUTHORIZED'&&$reserve(60,150000001)['reason']==='SETTLEMENT_PRICE_MISMATCH','Unsupported TTL and mismatched exact candidate refused');
$p=$reserve()['projection'];
candidate_expect($p['new_reservation_hold_minor']===6&&$p['ordinary_risk_reason']==='INSUFFICIENT_UNRESERVED_PAPER_FUNDS'&&
    $p['reservation_equity_after_minor']===4&&PricedWallet($db,$owner,$pair)===null,'Aggregate fill fits but per-lot reservation hold does not; no wallet created');
candidate_expect(acts_priced_funding_save($db,$s,'INR',50000)&&RiskControlStat($db,1,$admin,0),'Dynamic future opening and independent paper control');
$r=$reserve();$p=$r['projection'];
candidate_expect($r['state']==='BUY_PREFLIGHT_MONITOR_ONLY'&&$p['preview_kind']==='NEW_BUY_RESERVATION'&&$p['settlement_price_matched']&&
    $p['reservation_ttl_minutes']===60&&$p['new_reservation_hold_minor']===6&&$p['projected_equity_minor']===49997&&
    $p['ordinary_risk_reason']==='PAPER_CHECKS_PASSED'&&!$r['execution_allowed'],'Locked new reservation candidate projects exact hold and future losses only');
$q=acts_paper_buy_preflight($db,$s,$version,$pair,2,$now,null,60);
candidate_expect($q['projection']['new_reservation_hold_minor']===$p['new_reservation_hold_minor']&&!$q['projection']['settlement_price_matched']&&
    PricedWallet($db,$owner,$pair)===null&&PricedOrders($db,['owner'=>$owner])===[],'Independent reservation preview reuses arithmetic but writes nothing');
$actual=acts_priced_paper_trade($db,$s,$version,$pair,2,bin2hex(random_bytes(16)),'buy',$source($pair,$now,['150.00']),$now,reserve:true);
$id=(int)($actual['id']??0);$order=PricedOrder($db,$owner,$id);$account=acts_account_paper_risk($db,$owner,'INR');
candidate_expect(($actual['accepted']??false)&&(int)$order['hold_per_lot']===3&&$account['exposure']===$p['account_exposure_after_minor']&&
    $account['daily_loss']===0&&(int)PricedWallet($db,$owner,$pair)['cash_minor']===$p['reservation_equity_after_minor']&&
    PricedFills($db,['owner'=>$owner])===[],'Real isolated reservation matches projected hold, cash unchanged, no fee charged or fill');
candidate_expect(acts_priced_order_cancel($db,$s,$id),'Existing cancellation unchanged');
$plan=(int)AutoPaperPlans($db,['owner'=>$autoOwner])[0]['id'];$rule=['signal_rule'=>'momentum','signal_min_move_bps'=>50];
$auto=static fn(int $at,int $close,int $id,array $r):array=>$locked($as,static fn():array=>
    acts_paper_buy_auto_preflight_locked($db,$as,$version,$autoPair,$at,$at-60000,$close,$id,$r));
putenv('ACTS_ENABLE_PAPER_AUTOMATION=0');
candidate_expect($auto($now,40000000000,$plan,$rule)['reason']==='AUTO_DISABLED_OR_INVALID','Disabled automatic runtime cannot produce verified candidate preview');
putenv('ACTS_ENABLE_PAPER_AUTOMATION=1');
$prices=['40000.00','39000.00','38000.00'];$m=$source($autoPair,$now,$prices);
candidate_expect(acts_market_worker_tick($db,[$autoPair],$m,static fn():int=>$now)['state']==='healthy'&&$bar($autoPair,$now-60000,'39000.00')&&
    $auto($now,40000000000,$plan,$rule)['reason']==='AUTO_SIGNAL_HISTORY_UNVERIFIED','Fresh feed alone insufficient: missing older exact DB candle fails');
candidate_expect($bar($autoPair,$now-120000,'38000.00')&&
    $auto($now,40000000001,$plan,$rule)['reason']==='SETTLEMENT_PRICE_MISMATCH'&&
    $auto($now,40000000000,$plan,['signal_rule'=>'reversal','signal_min_move_bps'=>50])['reason']==='AUTO_RULE_CHANGED'&&
    $auto($now,40000000000,(int)AutoPaperPlans($db,['owner'=>$owner])[0]['id'],$rule)['reason']==='AUTO_NOT_APPROVED_OR_OPTED_IN',
    'Exact BUY candidate independently verifies observed price, dynamic rule and plan ownership');
AutoFeedGateNew($db,['pair'=>$autoPair,'now'=>$now]);
candidate_expect($auto($now,40000000000,$plan,$rule)['reason']==='AUTO_FEED_PAUSED'&&
    acts_auto_feed_resume($db,$sa,$autoPair,'RESUME AUTO PAPER',$now),'Paused feed latch respected and only explicit test admin resume');
$p=$auto($now,40000000000,$plan,$rule);
candidate_expect($p['state']==='BUY_PREFLIGHT_MONITOR_ONLY'&&$p['projection']['preview_kind']==='AUTOMATIC_BUY'&&
    $p['projection']['auto_plan_id']===$plan&&$p['projection']['settlement_price_matched']&&!$p['execution_allowed']&&
    PricedWallet($db,$autoOwner,$autoPair)===null&&AutoPaperEvents($db,['owner'=>$autoOwner])===[],
    'Verified three-candle BUY signal produces nonexecuting candidate only; no automatic journal or wallet writes');
$fill=acts_auto_paper_tick($db,$plan,$m,$now);
candidate_expect($fill['filled']&&$auto($now,40000000000,$plan,$rule)['reason']==='AUTO_CANDIDATE_ALREADY_RECORDED'&&
    acts_paper_capture_equity($db,$as,'INR',$now)['state']==='CAPTURED','Actual isolated auto settlement remains separate; duplicate candidate recognized');
$next=$now+60000;$nextPrices=['50000.00','40000.00','39000.00'];$n=$source($autoPair,$next,$nextPrices);
candidate_expect(acts_market_worker_tick($db,[$autoPair],$n,static fn():int=>$next)['state']==='healthy'&&
    $auto($next,50000000000,$plan,$rule)['reason']==='AUTO_PROTECTIVE_EXIT_PRIORITY','Verified upward BUY signal never overrides existing take-profit protection');
$sell=acts_auto_paper_tick($db,$plan,$n,$next);
candidate_expect($sell['filled']&&(int)PricedWallet($db,$autoOwner,$autoPair)['lots']===0,'Existing automatic protective sell executes normally in isolated test');
$third=$now+120000;$thirdPrices=['49000.00','50000.00','40000.00'];$t=$source($autoPair,$third,$thirdPrices);
candidate_expect(acts_market_worker_tick($db,[$autoPair],$t,static fn():int=>$third)['state']==='healthy'&&
    $auto($third,49000000000,$plan,$rule)['reason']==='AUTO_DB_SIGNAL_NOT_BUY'&&
    RiskControlStat($db,0,$admin,1),'Fresh candles without a BUY rule signal correctly reviewed; pause restored');
putenv('ACTS_ENABLE_PAPER_AUTOMATION');mysqli_close($db);
