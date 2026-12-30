<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || getenv('ACTS_ENV')!=='test' ||
    !preg_match('/\Aacts_test(?:_[a-z0-9_]+)?\z/',(string)getenv('ACTS_DB_NAME'))) { exit(1); }
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/strategy.php';
require __DIR__ . '/../private/services/priced_paper.php';
require_once __DIR__ . '/../private/services/priced_wallet_funding.php';
function verify_price(bool $ok,string $reason): void
{
    if (!$ok) { fwrite(STDERR,$reason . PHP_EOL); exit(1); }
}
$decoded=acts_coindcx_candle_json('[{"time":1800000000000,"close":40000.000001,"note":"literal 123.45"}]');
verify_price($decoded[0]['close']==='40000.000001' && $decoded[0]['time']==='1800000000000' &&
    $decoded[0]['note']==='literal 123.45','Exact JSON decimal parsing failed.');
verify_price(acts_priced_micros('40000.000001')===40000000001 && acts_priced_micros('1.000000001')===null,'Unsupported precision handling failed.');
$db=acts_app_db();
$ids=array_column(mysqli_fetch_all(mysqli_execute_query($db,"SELECT id,email FROM app_user WHERE email IN
    ('a@example.invalid','b@example.invalid','c@example.invalid')"),MYSQLI_ASSOC),'id','email');
$a=(int)($ids['a@example.invalid']??0); $b=(int)($ids['b@example.invalid']??0); $admin=(int)($ids['c@example.invalid']??0);
$s=(int)(Strategies($db,[])[0]['id']??0);
verify_price(min($a,$b,$admin,$s)>0,'Fixtures missing.');
$pair='I-BTC_INR'; $now=1800000000000;
$markets=[['pair'=>$pair,'status'=>'active','target_currency_short_name'=>'BTC','base_currency_short_name'=>'INR']];
$candle=['time'=>$now-60000,'open'=>'40000.00','high'=>'40000.00','low'=>'40000.00','close'=>'40000.00','volume'=>'1'];
$fresh=static fn(string $kind,array $q):array=>$kind==='markets'?$markets:[$candle];
$stale=static fn(string $kind,array $q):array=>$kind==='markets'?$markets:[array_replace($candle,['time'=>$now-240000])];
$key=str_repeat('a',32); $sa=['acts_user_id'=>$a]; $sb=['acts_user_id'=>$b];
if (($argv[1] ?? '') !== '--legacy') {
    verify_price(acts_priced_paper_buy($db,$sa,$s,$pair,2,$key,$stale,$now)['reason']==='MARKET_UNVERIFIED','Stale price accepted.');
    verify_price(acts_priced_paper_buy($db,$sa,$s,$pair,2,$key,$fresh,$now)['reason']==='STOPPED_OR_UNAUTHORIZED','Paused gate bypassed.');
    verify_price(RiskControlStat($db,1,$admin,0),'Test could not resume paper mode.');
    verify_price(acts_priced_paper_buy($db,$sb,$s,$pair,2,$key,$fresh,$now)['reason']==='STRATEGY_UNAPPROVED_OR_DISABLED','Another user used first user settings.');
    $out=acts_priced_paper_buy($db,$sa,$s,$pair,2,$key,$fresh,$now);
    verify_price($out['filled'] && $out['live']===false,'Priced paper buy did not fill.');
    verify_price(acts_priced_paper_buy($db,$sa,$s,$pair,2,$key,$stale,$now)['reason']==='ALREADY_SIMULATED','Replay was not idempotent.');
} else {
    verify_price(RiskControlStat($db,1,$admin,0),'Could not resume upgraded fixture.');
}
$w=PricedWallet($db,$a,$pair);
$f=PricedFills($db,['owner'=>$a]);
verify_price((int)$w['cash_minor']===999199 && (int)$w['lots']===2 && count($f)===1 &&
    $f[0]['side']==='buy' && (int)$f[0]['released_cost_minor']===0 && (int)$f[0]['notional_minor']===800 && (int)$f[0]['fee_minor']===1 &&
    (int)$f[0]['candle_open_ms']===$now-60000 && PricedWallet($db,$b,$pair)===null,'Cash, lots, provenance or ownership mismatch.');
$sellPrice=static fn(string $kind,array $q):array=>$kind==='markets'?$markets:[array_replace($candle,
    ['open'=>'50000.000001','high'=>'50000.000001','low'=>'50000.000001','close'=>'50000.000001'])];
$sell=static fn(int $n,string $k,?callable $quote=null)=>acts_priced_paper_trade($db,$sa,$s,$pair,$n,$k,'sell',$quote??$sellPrice,$now);
$sellKey=str_repeat('b',32);
verify_price($sell(2,$key)['reason']==='REQUEST_KEY_CONFLICT','Buy key accepted as sell.');
verify_price($sell(3,$sellKey)['reason']==='INSUFFICIENT_PAPER_HOLDINGS','Oversell accepted.');
verify_price($sell(1,$sellKey,$stale)['reason']==='MARKET_UNVERIFIED','Stale sell price accepted.');
mysqli_execute_query($db,'UPDATE app_priced_wallet SET cash_minor=cash_minor+1 WHERE user=? AND pair=?',[$a,$pair]);
verify_price($sell(1,$sellKey)['reason']==='PRICE_BOOK_MISMATCH','Priced sell ignored wallet mismatch.');
mysqli_execute_query($db,'UPDATE app_priced_wallet SET cash_minor=cash_minor-1 WHERE user=? AND pair=?',[$a,$pair]);
verify_price(RiskControlStat($db,0,$admin,1),'Could not stop paper mode.');
verify_price($sell(1,$sellKey)['reason']==='STOPPED_OR_UNAUTHORIZED','Paused gate bypassed by sell.');
verify_price(RiskControlStat($db,1,$admin,0),'Could not restore paper mode.');
$out=$sell(1,$sellKey);
verify_price($out['filled'] && $out['live']===false,'Priced paper sell did not fill.');
verify_price($sell(1,$sellKey,$stale)['reason']==='ALREADY_SIMULATED','Sell replay was not idempotent.');
$w=PricedWallet($db,$a,$pair); $f=PricedFills($db,['owner'=>$a]);
verify_price((int)$w['cash_minor']===999698 && (int)$w['lots']===1 && count($f)===2 &&
    $f[0]['side']==='sell' && (int)$f[0]['notional_minor']===500 && (int)$f[0]['fee_minor']===1 &&
    (int)$f[0]['released_cost_minor']===400 && (int)$f[0]['candle_open_ms']===$now-60000,
    'Sell rounding, weighted basis, proceeds or provenance incorrect.');
verify_price($sell(1,str_repeat('c',32))['filled'],'Final lot could not be sold.');
$w=PricedWallet($db,$a,$pair); $f=PricedFills($db,['owner'=>$a]);
verify_price((int)$w['cash_minor']===1000197 && (int)$w['lots']===0 && count($f)===3 &&
    (int)$f[0]['released_cost_minor']===401,'Full exit did not release remaining cost.');
verify_price(acts_priced_paper_buy($db,$sa,$s,$pair,1,str_repeat('d',32),$fresh,$now)['filled'],
    'Position could not be reopened after reconciliation.');
verify_price(RiskControlStat($db,0,$admin,1),'Could not restore paused test control.');
if (($argv[1]??'')==='--legacy') {
    $funding=acts_priced_funding_report($db,$a);
    verify_price($funding['state']==='REVIEW_REQUIRED'&&count($funding['wallets'])===1&&
        $funding['wallets'][0]['state']==='UNATTESTED_HISTORY_MATCHES_LEGACY_POLICY'&&$funding['wallets'][0]['opening_minor']===null,
        'Migrated wallet was backfilled or classified as an attested opening.');
}
mysqli_close($db);
echo "PASS: exact CoinDCX price parsing, stale/stop denial, INR-priced paper buy, fees, provenance and isolation.\n";
echo "PASS: INR paper sell, no oversell, stale/stop denial, idempotency, reconciliation, fees and weighted cost.\n";
