<?php
declare(strict_types=1);
require __DIR__.'/../private/services/paper_buy_preflight.php';
function reserved_expect(bool $ok,string $label): void { if (!$ok) { throw new RuntimeException($label); } echo "PASS: $label\n"; }
$p=acts_paper_buy_projection(40000000000,1,1,3,49999,50000,0,100,1,501);
reserved_expect($p!==null&&$p['released_reserved_cash_minor']===501&&$p['released_reserved_lots']===1&&
    $p['account_exposure_delta_minor']===-100&&$p['pair_exposure_before_minor']===1600&&
    $p['pair_exposure_risk_base_minor']===1200&&$p['pair_exposure_after_minor']===1600,
    'Partial reservation consumes only selected hold without double-counting pair or account exposure');
reserved_expect(acts_paper_buy_projection(40000000000,1,1,3,49999,50000,0,100,1,400)===null&&
    acts_paper_buy_projection(40000000000,2,1,3,49999,50000,0,100,1,501)===null&&
    acts_paper_buy_projection(40000000000,1,1,0,49999,50000,0,100,1,501)===null,
    'Insufficient hold, arbitrary slice and absent committed lots rejected');
if (($argv[1]??'')!=='--db') { exit(0); }
if (PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='test'||getenv('ACTS_DB_NAME')!=='acts_test') { exit(1); }
require __DIR__.'/../private/config/db.php';
require_once __DIR__.'/../private/services/strategy.php';
require_once __DIR__.'/../private/services/auto_paper.php';
$db=acts_app_db();
$user=static fn(string $email):int=>UserNew($db,['email'=>$email,'display_name'=>'Reserved BUY fixture','role'=>'user','password_hash'=>password_hash(bin2hex(random_bytes(20)),PASSWORD_BCRYPT)]);
$owner=$user('reserved-preflight@example.invalid');$stranger=$user('reserved-other@example.invalid');
$admin=(int)mysqli_fetch_row(mysqli_query($db,"SELECT id FROM app_user WHERE email='c@example.invalid'"))[0];
$strategy=acts_strategy_create_version($db,['acts_user_id'=>$admin],'INR','Reserved BUY preflight fixture','100.00',true);
$session=['acts_user_id'=>$owner];$other=['acts_user_id'=>$stranger];$pair='I-RESERVEDPREFLIGHT_INR';$otherPair='I-RESERVEDOTHER_INR';$now=1800000000000;
$catalog=[['pair'=>$pair,'status'=>'active','target_currency_short_name'=>'RESERVEDPREFLIGHT','base_currency_short_name'=>'INR']];
$source=static fn(int $time,string $price):callable=>static fn(string $kind,array $q):array=>$kind==='markets'?$catalog:[
    ['time'=>$time-60000,'open'=>$price,'high'=>$price,'low'=>$price,'close'=>$price,'volume'=>'1']];
$bar=static function(int $time,string $price) use($db,$pair):bool {
    $v=acts_history_bar($pair,'1m',['open_time_ms'=>$time-60000,'open'=>$price,'high'=>$price,'low'=>$price,'close'=>$price,'volume'=>'1'],$time);
    return $v!==null&&CandleHistoryNew($db,$v);
};
$locked=static function(int $at,int $close,int $candle,int $lots=1,?int $id=null,?array $who=null) use($db,$session,$strategy,$pair):array {
    mysqli_query($db,'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    mysqli_begin_transaction($db);
    try {
        mysqli_fetch_assoc(mysqli_query($db,"SELECT status FROM app_risk_control WHERE user=0 AND control_key='paper_entries' FOR UPDATE"));
        $s=$who??$session;
        if (!acts_paper_lock_identity($db,$s['acts_user_id'])) { throw new RuntimeException('Cannot acquire fixture owner lock.'); }
        return acts_paper_buy_settlement_preflight_locked($db,$s,$strategy,$pair,$lots,$at,$candle,$close,$id);
    } finally { mysqli_rollback($db); }
};
reserved_expect($owner>0&&$stranger>0&&$strategy>0&&acts_strategy_action($db,['acts_user_id'=>$admin],'approve',$strategy)&&
    acts_strategy_action($db,$session,'enable',$strategy,'100.00')&&acts_strategy_action($db,$other,'enable',$strategy,'100.00')&&
    acts_auto_paper_enable($db,$session,$strategy,$pair,'ENABLE PAPER AUTO')&&acts_auto_paper_enable($db,$other,$strategy,$pair,'ENABLE PAPER AUTO')&&
    acts_priced_funding_save($db,$session,'INR',50000)&&acts_drawdown_bootstrap_authorize($db,$session,'INR',true)['state']==='PRISTINE_BOOTSTRAP_AUTHORIZED'&&
    RiskControlStat($db,1,$admin,0)&&$bar($now,'40000.00'),'Separate authorized strategy and pristine owner fixture');
reserved_expect($locked($now,40000000001,$now-60000)['reason']==='SETTLEMENT_PRICE_MISMATCH'&&
    $locked($now,40000000000,$now-120000)['reason']==='SETTLEMENT_CANDLE_MISMATCH'&&
    ($r=$locked($now,40000000000,$now-60000))['projection']['settlement_price_matched']&&!$r['execution_allowed'],
    'Trusted settlement candidate must match exact verified DB candle and integer price');
reserved_expect(!acts_paper_buy_preflight($db,$session,$strategy,$pair,1,$now)['projection']['settlement_price_matched']&&
    PricedWallet($db,$owner,$pair)===null,'Standalone UI preview never claims settlement match or creates wallet');
// Transaction-local caller retains control even on successful preview.
mysqli_query($db,'CREATE TEMPORARY TABLE reserved_preflight_tx_probe (id INT) ENGINE=InnoDB');
mysqli_begin_transaction($db);
try {
    mysqli_fetch_assoc(mysqli_query($db,"SELECT status FROM app_risk_control WHERE user=0 AND control_key='paper_entries' FOR UPDATE"));
    acts_paper_lock_identity($db,$owner);
    mysqli_query($db,'INSERT INTO reserved_preflight_tx_probe VALUES (1)');
    $r=acts_paper_buy_settlement_preflight_locked($db,$session,$strategy,$pair,1,$now,$now-60000,40000000000);
    reserved_expect($r['state']==='BUY_PREFLIGHT_MONITOR_ONLY'&&(int)mysqli_fetch_row(mysqli_query($db,'SELECT COUNT(*) FROM reserved_preflight_tx_probe'))[0]===1,
        'Locked helper does not rollback caller transaction');
} finally { mysqli_rollback($db); }
reserved_expect((int)mysqli_fetch_row(mysqli_query($db,'SELECT COUNT(*) FROM reserved_preflight_tx_probe'))[0]===0,
    'Locked helper does not commit or start nested transaction');
mysqli_query($db,'DROP TEMPORARY TABLE reserved_preflight_tx_probe');
reserved_expect(acts_priced_paper_buy($db,$session,$strategy,$pair,1,bin2hex(random_bytes(16)),$source($now,'40000.00'),$now)['filled']&&
    acts_paper_capture_equity($db,$session,'INR',$now)['state']==='CAPTURED','Real isolated paper settlement and snapshot fixture');
$one=$now+60000;
$o1=acts_priced_paper_trade($db,$session,$strategy,$pair,2,bin2hex(random_bytes(16)),'buy',$source($one,'50000.00'),$one,reserve:true);
$o2=acts_priced_paper_trade($db,$session,$strategy,$pair,1,bin2hex(random_bytes(16)),'buy',$source($one,'50000.00'),$one,reserve:true);
$id1=(int)($o1['id']??0);$id2=(int)($o2['id']??0);
reserved_expect(($o1['accepted']??false)&&($o2['accepted']??false)&&$bar($one,'50000.00')&&
    acts_paper_capture_equity($db,$session,'INR',$one)['state']==='CAPTURED','Two real reserved BUYs at verified limit with captured current sample');
$two=$now+120000;
reserved_expect($bar($two,'40000.00')&&$locked($two,40000000000,$two-60000,3,$id1)['reason']==='ORDER_NOT_OPEN_OR_QUANTITY_EXCEEDED'&&
    $locked($two,40000000000,$two-60000,1,$id1,$other)['reason']==='ORDER_UNAVAILABLE',
    'Oversized slice and another owner order refused');
$before=PricedOrder($db,$owner,$id1);$otherBefore=PricedOrder($db,$owner,$id2);$wallet=PricedWallet($db,$owner,$pair);
// Holds: 2*501 + 1*501 = 1503; position cost 401; partial fill cost
// 401 releases exactly 501, so committed exposure declines by 100.
$r=$locked($two,40000000000,$two-60000,1,$id1);$p=$r['projection'];
reserved_expect($r['state']==='BUY_PREFLIGHT_MONITOR_ONLY'&&$p['preview_kind']==='RESERVED_BUY_FILL'&&$p['settlement_price_matched']&&
    $p['reserved_cash_minor']===1503&&$p['released_reserved_cash_minor']===501&&$p['available_cash_minor']===48597&&
    $p['pair_exposure_before_minor']===1600&&$p['pair_exposure_after_minor']===1600&&$p['account_exposure_before_minor']===1904&&
    $p['account_exposure_after_minor']===1804&&!$r['execution_allowed'],'One reserved slice releases only its own held cash and avoids double-counting');
$q=acts_paper_buy_preflight($db,$session,$strategy,$pair,1,$two,$id1);
reserved_expect($q['projection']['account_exposure_after_minor']===$p['account_exposure_after_minor']&&!$q['projection']['settlement_price_matched']&&
    PricedOrder($db,$owner,$id1)===$before&&PricedOrder($db,$owner,$id2)===$otherBefore&&PricedWallet($db,$owner,$pair)===$wallet,
    'Independent preview uses shared result and changes no wallet or reservation');
try {
    mysqli_execute_query($db,'UPDATE app_priced_order SET hold_per_lot=500 WHERE id=? AND user=?',[$id1,$owner]);
    reserved_expect($locked($two,40000000000,$two-60000,1,$id1)['reason']==='RESERVATION_BOOK_MISMATCH','Altered hold rejected instead of inventing spendable amount');
} finally { mysqli_execute_query($db,'UPDATE app_priced_order SET hold_per_lot=501 WHERE id=? AND user=?',[$id1,$owner]); }
$created=(int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT created_at FROM app_priced_order WHERE id=? AND user=?',[$id1,$owner]))[0];
try {
    mysqli_execute_query($db,'UPDATE app_priced_order SET created_at=UNIX_TIMESTAMP()-100000 WHERE id=? AND user=?',[$id1,$owner]);
    reserved_expect($locked($two,40000000000,$two-60000,1,$id1)['reason']==='ORDER_EXPIRED','Expired reservation denied, never released by the preview');
} finally { mysqli_execute_query($db,'UPDATE app_priced_order SET created_at=? WHERE id=? AND user=?',[$created,$id1,$owner]); }
$fill=acts_priced_order_fill($db,$session,$id1,1,bin2hex(random_bytes(16)),$source($two,'40000.00'),$two);
$actual=acts_account_paper_risk($db,$owner,'INR');
reserved_expect($fill['filled']&&$actual['exposure']===$p['account_exposure_after_minor']&&
    (int)PricedOrder($db,$owner,$id1)['remaining_lots']===1&&PricedOrder($db,$owner,$id2)===$otherBefore,
    'Later real isolated partial settlement matches projection and preserves other hold');
$three=$now+180000;
reserved_expect($bar($three,'60000.00')&&$locked($three,60000000000,$three-60000,1,$id1)['reason']==='OUTSIDE_RESERVED_PRICE',
    'Price above existing reservation limit conservatively rejected');
reserved_expect(acts_priced_order_cancel($db,$session,$id1)&&$locked($three,60000000000,$three-60000,1,$id1)['reason']==='ORDER_NOT_OPEN_OR_QUANTITY_EXCEEDED'&&
    acts_priced_order_cancel($db,$session,$id2),'Canceled reservation cannot be projected; existing cancellation unaffected');
reserved_expect(acts_priced_paper_trade($db,$session,$strategy,$pair,1,bin2hex(random_bytes(16)),'sell',$source($three,'60000.00'),$three)['filled']&&
    RiskControlStat($db,0,$admin,1),'Existing sell and pause unaffected by advisory candidate checks');
mysqli_close($db);
