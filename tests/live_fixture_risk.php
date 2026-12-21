<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='test'||getenv('ACTS_DB_NAME')!=='acts_test') { exit(1); }
require __DIR__.'/../private/config/db.php';
require __DIR__.'/../private/models/user.php';
require __DIR__.'/../private/services/live_fixture_reconcile.php';
function risk_fixture_expect(bool $ok,string $label): void { if (!$ok) { throw new RuntimeException($label); } }
$db=acts_app_db();
$owner=UserNew($db,['email'=>'live-risk-fixture@example.invalid','display_name'=>'Offline risk fixture','role'=>'user',
    'password_hash'=>password_hash(bin2hex(random_bytes(20)),PASSWORD_BCRYPT)]);
$now=1800000000000;
$intent=['client_order_id'=>'acts-'.str_repeat('b',32),'market'=>'BTCUSDT','side'=>'buy','total_quantity'=>'1.25','price_per_unit'=>'100.00'];
$rules=['approved'=>true,'emergency_stop'=>false,'quote'=>'USDT','max_order_quote'=>'130','max_exposure_quote'=>'200','max_daily_loss'=>'15','max_fee_quote'=>'1'];
$snap=['verified'=>true,'owner'=>$owner,'market'=>'BTCUSDT','as_of_ms'=>$now,'available_base'=>'2','available_quote'=>'150',
    'exposure_quote'=>'30','daily_loss_quote'=>'1'];
$r=acts_live_fixture_risk($db,$owner,$intent,$rules,$snap,$now);
risk_fixture_expect($r['matched']&&!$r['execution_allowed']&&!$r['retry_allowed'],'Valid fixture failed or authorized execution.');
foreach ([
    [array_replace($rules,['emergency_stop'=>true]),$snap,'RULES_BLOCKED'],
    [array_replace($rules,['max_order_quote'=>'125']),$snap,'ORDER_LIMIT'],
    [array_replace($rules,['max_exposure_quote'=>'155']),$snap,'EXPOSURE_LIMIT'],
    [$rules,array_replace($snap,['available_quote'=>'125']),'INSUFFICIENT_QUOTE'],
    [$rules,array_replace($snap,['daily_loss_quote'=>'15']),'DAILY_LOSS_LIMIT'],
    [$rules,array_replace($snap,['as_of_ms'=>$now-31000]),'STALE_OR_UNVERIFIED_ACCOUNT'],
    [$rules,array_replace($snap,['owner'=>$owner+1]),'STALE_OR_UNVERIFIED_ACCOUNT']
] as [$policy,$balance,$why]) {
    $r=acts_live_fixture_risk($db,$owner,$intent,$policy,$balance,$now);
    risk_fixture_expect($r['reason']===$why&&!$r['matched']&&!$r['execution_allowed'],'Unexpected risk decision '.$why);
}
$sell=array_replace($intent,['side'=>'sell']);
risk_fixture_expect(acts_live_fixture_risk($db,$owner,$sell,$rules,array_replace($snap,['available_base'=>'1']),$now)['reason']==='INSUFFICIENT_BASE_OR_FEE',
    'Insufficient sell quantity accepted.');
risk_fixture_expect(acts_live_add('999999999999999999999999','1')==='1000000000000000000000000'&&
    acts_live_mul('999999999999999999','999999999999999999')==='999999999999999998000000000000000001'&&
    acts_live_sub('1000000000000000000000000','1')==='999999999999999999999999','Exact arithmetic regression.');
$staged=acts_live_journal_stage($db,$owner,$intent);
risk_fixture_expect(acts_live_fixture_risk($db,$owner,$intent,$rules,$snap,$now)['reason']==='UNRESOLVED_JOURNAL','Duplicate/unresolved intent not blocked.');
$client=$intent['client_order_id'];
$filled=$intent+['id'=>'987654','order_type'=>'limit_order','status'=>'filled','remaining_quantity'=>'0','updated_at'=>$now+10];
$state=acts_live_journal_observe($db,$owner,$client,$filled);
risk_fixture_expect($state['state']==='TERMINAL_NEEDS_LEDGER_REVIEW','Synthetic terminal fixture failed.');
$trade=['order_id'=>'987654','market'=>'BTCUSDT','side'=>'buy','fee_currency'=>'USDT','price'=>'100','fee'=>'0.1'];
$trades=[$trade+['trade_id'=>'101','quantity'=>'0.75'],$trade+['trade_id'=>'102','quantity'=>'0.50']];
$before=['verified'=>true,'isolated'=>true,'owner'=>$owner,'base_currency'=>'BTC','quote_currency'=>'USDT','as_of_ms'=>$now,'base_total'=>'2','quote_total'=>'200'];
$after=array_replace($before,['as_of_ms'=>$now+20,'base_total'=>'3.25','quote_total'=>'74.8']);
$r=acts_live_fixture_reconcile($db,$owner,$client,$trades,$before,$after);
risk_fixture_expect($r['matched']&&!$r['live']&&!$r['retry_allowed']&&!$r['execution_allowed'],'Matched fills not verified or allowed execution.');
foreach ([
    [[$trades[0],$trades[0]],$before,$after,'TRADE_IDENTITY_OR_FEE_CURRENCY'],
    [[$trades[0]],$before,$after,'FILL_OR_FEE_MISMATCH'],
    [[array_replace($trades[0],['price'=>'101']),$trades[1]],$before,$after,'TRADE_AMOUNT_OR_LIMIT'],
    [[array_replace($trades[0],['fee_currency'=>'BTC']),$trades[1]],$before,$after,'TRADE_IDENTITY_OR_FEE_CURRENCY'],
    [$trades,$before,array_replace($after,['quote_total'=>'74.9']),'BALANCE_DELTA_MISMATCH'],
    [$trades,$before,array_replace($after,['isolated'=>false]),'BALANCE_WINDOW_UNVERIFIED']
] as [$t,$b,$a,$reason]) {
    $r=acts_live_fixture_reconcile($db,$owner,$client,$t,$b,$a);
    risk_fixture_expect(!$r['matched']&&$r['reason']===$reason,'Incorrect reconciliation rejection '.$reason);
}
risk_fixture_expect(LiveOrderIntent($db,$owner,$client)['recovery_state']==='TERMINAL_NEEDS_LEDGER_REVIEW'&&
    acts_live_fixture_risk($db,$owner,$intent,$rules,$snap,$now)['reason']==='UNRESOLVED_JOURNAL','Reconciliation unlocked journal.');
// Check sell balance movement and partial cancellation separately.
$sellIntent=array_replace($intent,['client_order_id'=>'acts-'.str_repeat('c',32),'side'=>'sell']);
acts_live_journal_stage($db,$owner,$sellIntent);
$sellObservation=$sellIntent+['id'=>'987655','order_type'=>'limit_order','status'=>'partially_cancelled','remaining_quantity'=>'0.25','updated_at'=>$now+10];
acts_live_journal_observe($db,$owner,$sellIntent['client_order_id'],$sellObservation);
$sellTrades=[array_replace($trades[0],['trade_id'=>'103','order_id'=>'987655','side'=>'sell','quantity'=>'1','price'=>'101','fee'=>'0.10'])];
$sellAfter=array_replace($before,['as_of_ms'=>$now+20,'base_total'=>'1','quote_total'=>'300.9']);
risk_fixture_expect(acts_live_fixture_reconcile($db,$owner,$sellIntent['client_order_id'],$sellTrades,$before,$sellAfter)['matched'],'Partial cancelled sell balance failed.');
putenv('ACTS_ENV=local');
risk_fixture_expect(acts_live_fixture_risk($db,$owner,$intent,$rules,$snap,$now)['reason']==='FIXTURE_ONLY'&&
    acts_live_fixture_reconcile($db,$owner,$client,$trades,$before,$after)['reason']==='FIXTURE_ONLY','Local mode permitted fixture.');
putenv('ACTS_ENV=test');
mysqli_close($db);
echo "PASS: exact fixture risk checks, duplicate journal block, trade/fee/balance matching for buy and sell, no execution.\n";
