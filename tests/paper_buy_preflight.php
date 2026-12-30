<?php
declare(strict_types=1);
require __DIR__.'/../private/services/paper_buy_preflight.php';
function preflight_expect(bool $ok,string $reason): void { if (!$ok) { throw new RuntimeException($reason); } echo "PASS: $reason\n"; }
$p=acts_paper_buy_projection(40000000000,1,0,0,0,0,50000,1);
preflight_expect($p!==null&&$p['notional_minor']===400&&$p['fee_minor']===1&&$p['mark_loss_minor']===1&&
    $p['projected_equity_minor']===49999&&$p['projected_drawdown_bps']===1&&$p['drawdown_reason']==='DRAW_DOWN_LIMIT_AT_PREVIEW',
    'Exact prospective capital, fee and inclusive cap boundary');
$p=acts_paper_buy_projection(150000000,1,1,1,50000,50100,0,100);
preflight_expect($p!==null&&$p['notional_minor']===2&&$p['fee_minor']===1&&$p['mark_loss_minor']===1&&
    $p['pair_exposure_before_minor']===3&&$p['pair_exposure_after_minor']===5,'Lot rounding and pending commitment projection');
$p=acts_paper_buy_projection(40000000000,1,0,0,49999,50099,65000,100);
preflight_expect($p!==null&&$p['adjusted_peak_minor']===115099&&$p['projected_equity_minor']===114998&&
    $p['projected_drawdown_bps']===9,'Prospective funding adjusts but does not reset earlier sampled gain');
preflight_expect(acts_paper_buy_projection(PHP_INT_MAX,1,0,0,1,1,0,1)===null&&
    acts_paper_buy_projection(40000000000,1,10000000,0,1,1,0,1)===null&&
    acts_paper_buy_projection(40000000000,1,0,0,0,0,0,1)===null,'Overflow, quantity and missing baseline boundaries refused');
if (($argv[1]??'')!=='--db') { exit(0); }
if (PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='test'||getenv('ACTS_DB_NAME')!=='acts_test') { exit(1); }
require __DIR__.'/../private/config/db.php';
require_once __DIR__.'/../private/services/strategy.php';
require_once __DIR__.'/../private/services/auto_paper.php';
$db=acts_app_db();
$user=static fn(string $email):int=>UserNew($db,['email'=>$email,'display_name'=>'BUY preflight fixture','role'=>'user','password_hash'=>password_hash(bin2hex(random_bytes(20)),PASSWORD_BCRYPT)]);
$owner=$user('buy-preflight@example.invalid');$stranger=$user('buy-preflight-other@example.invalid');
$admin=(int)mysqli_fetch_row(mysqli_query($db,"SELECT id FROM app_user WHERE email='c@example.invalid'"))[0];
$strategy=acts_strategy_create_version($db,['acts_user_id'=>$admin],'INR','BUY preflight fixture','100.00',true);
$session=['acts_user_id'=>$owner];$other=['acts_user_id'=>$stranger];
$pairs=['I-PREFLIGHTA_INR','I-PREFLIGHTB_INR','I-PREFLIGHTOTHER_INR'];$now=1800000000000;
$pre=static fn(string $pair,int $at,int $lots=1):array=>acts_paper_buy_preflight($db,$session,$strategy,$pair,$lots,$at);
$catalog=[];foreach($pairs as $i=>$pair){$catalog[]=['pair'=>$pair,'status'=>'active','target_currency_short_name'=>substr($pair,2,-4),'base_currency_short_name'=>'INR'];}
$source=static fn(int $time,string $price):callable=>static fn(string $kind,array $q):array=>$kind==='markets'?$catalog:[
    ['time'=>$time-60000,'open'=>$price,'high'=>$price,'low'=>$price,'close'=>$price,'volume'=>'1']];
$bar=static function(string $pair,int $time,string $price) use($db):bool {
    $v=acts_history_bar($pair,'1m',['open_time_ms'=>$time-60000,'open'=>$price,'high'=>$price,'low'=>$price,'close'=>$price,'volume'=>'1'],$time);
    return $v!==null&&CandleHistoryNew($db,$v);
};
preflight_expect($owner>0&&$stranger>0&&$strategy>0&&acts_strategy_action($db,['acts_user_id'=>$admin],'approve',$strategy)&&acts_strategy_action($db,$session,'enable',$strategy,'100.00')&&
    acts_strategy_action($db,$other,'enable',$strategy,'100.00')&&acts_auto_paper_enable($db,$session,$strategy,$pairs[0],'ENABLE PAPER AUTO')&&
    acts_auto_paper_enable($db,$session,$strategy,$pairs[1],'ENABLE PAPER AUTO')&&acts_auto_paper_enable($db,$other,$strategy,$pairs[2],'ENABLE PAPER AUTO'),
    'Owner-specific saved pair plans and approved strategy fixture');
preflight_expect($pre($pairs[2],$now)['reason']==='PAIR_NOT_CONFIGURED_FOR_OWNER'&&
    acts_paper_buy_preflight($db,[],$strategy,$pairs[0],1,$now)['reason']==='INVALID_OR_UNAUTHORIZED'&&
    count(acts_paper_buy_choices($db,$owner))===2,'Other owner pair and unauthenticated access rejected');
preflight_expect($pre($pairs[0],$now)['reason']==='MARKET_DATA_MISSING'&&$bar($pairs[0],$now,'40000.00')&&
    $pre($pairs[0],$now+60000)['reason']==='MARKET_DATA_STALE','Distinct missing and stale exact DB candle states');
preflight_expect($pre($pairs[0],$now)['reason']==='BASELINE_OR_HISTORY_REVIEW_REQUIRED','Fresh price alone cannot authorize missing bootstrap');
$rule=acts_paper_rule_current($db,$owner,'INR');$rule['max_drawdown_bps']=1;
$form=[];foreach ($rule as $key=>$value) { $form[$key]=acts_demo_amount($value); }
preflight_expect(acts_paper_rule_save($db,$session,'INR',$form)&&acts_priced_funding_save($db,$session,'INR',50000)&&
    acts_drawdown_bootstrap_authorize($db,$session,'INR',true)['state']==='PRISTINE_BOOTSTRAP_AUTHORIZED','Dynamic DB cap and explicitly authorized pristine scope');
$r=$pre($pairs[0],$now);$p=$r['projection'];
preflight_expect($r['state']==='BUY_PREFLIGHT_MONITOR_ONLY'&&$p['prospective_principal_minor']===50000&&
    $p['current_equity_minor']===0&&$p['fee_minor']===1&&$p['projected_equity_minor']===49999&&
    $p['drawdown_reason']==='DRAW_DOWN_LIMIT_AT_PREVIEW'&&$p['ordinary_risk_reason']==='STOPPED_OR_UNVERIFIED'&&
    !$r['execution_allowed']&&!$r['guard_ready']&&!$r['live'],'Paused preview uses dynamic opening and cap but authorizes no order');
preflight_expect(PricedWalletFundings($db,['owner'=>$owner])===[]&&PaperEquitySnapshots($db,$owner,'INR')===[]&&
    acts_account_paper_risk($db,$owner,'INR')['exposure']===0,'Pristine preview creates no wallet, receipt, equity sample or exposure');
preflight_expect(RiskControlStat($db,1,$admin,0)&&($r=$pre($pairs[0],$now))['projection']['ordinary_risk_reason']==='PAPER_CHECKS_PASSED'&&
    $r['projection']['account_exposure_after_minor']===401&&!$r['execution_allowed'],'Open paper controls still only advisory, projected exposure includes fee');
$buy=acts_priced_paper_buy($db,$session,$strategy,$pairs[0],1,bin2hex(random_bytes(16)),$source($now,'40000.00'),$now);
preflight_expect($buy['filled']&&$pre($pairs[0],$now)['reason']==='BASELINE_OR_HISTORY_REVIEW_REQUIRED'&&
    acts_paper_capture_equity($db,$session,'INR',$now)['state']==='CAPTURED','Actual test paper wallet requires first verified sample and existing settlement unchanged');
$one=$now+60000;
preflight_expect($bar($pairs[0],$one,'50000.00')&&($r=$pre($pairs[0],$one))['projection']['current_equity_minor']===50099&&
    $r['projection']['adjusted_peak_minor']===50099&&acts_paper_capture_equity($db,$session,'INR',$one)['state']==='CAPTURED',
    'Fresh held wallet mark raises preview peak without writing it');
preflight_expect(RiskControlStat($db,0,$admin,1)&&acts_priced_funding_save($db,$session,'INR',65000)&&
    RiskControlStat($db,1,$admin,0),'Future opening policy updated without historical refund');
$two=$now+120000;
preflight_expect($bar($pairs[1],$two,'40000.00')&&$pre($pairs[1],$two)['reason']==='ACCOUNT_EQUITY_MARKET_DATA_STALE','Target freshness does not mask stale other held wallet');
preflight_expect($bar($pairs[0],$two,'40000.00')&&($r=$pre($pairs[1],$two))['projection']['prospective_principal_minor']===65000&&
    $r['projection']['adjusted_peak_minor']===115099&&$r['projection']['projected_equity_minor']===114998&&
    $r['projection']['projected_drawdown_bps']===9&&$r['projection']['drawdown_reason']==='DRAW_DOWN_LIMIT_AT_PREVIEW'&&
    PricedWallet($db,$owner,$pairs[1])===null,'New pair preflight preserves historical gain and does not open wallet');
$before=PricedWallet($db,$owner,$pairs[0]);$origCount=count(PaperEquitySnapshots($db,$owner,'INR'));
$order=acts_priced_paper_trade($db,$session,$strategy,$pairs[0],1,bin2hex(random_bytes(16)),'buy',$source($two,'40000.00'),$two,reserve:true);
$id=(int)($order['id']??0);
preflight_expect(($order['accepted']??false)&&($r=$pre($pairs[0],$two))['projection']['reserved_cash_minor']===401&&
    $r['projection']['pair_exposure_before_minor']===800&&$r['projection']['pair_exposure_after_minor']===1200&&
    $r['projection']['account_exposure_after_minor']===1203&&PricedWallet($db,$owner,$pairs[0])===$before&&
    count(PaperEquitySnapshots($db,$owner,'INR'))===$origCount,'Open reservation and held position counted without mutating them');
preflight_expect(acts_priced_order_cancel($db,$session,$id),'Existing cancel remains unaffected');
$four=$now+240000;
preflight_expect($bar($pairs[0],$four,'40000.00')&&$bar($pairs[1],$four,'40000.00')&&
    $pre($pairs[1],$four)['reason']==='HISTORICAL_SAMPLE_STALE_OR_UNVERIFIED','Fresh prices cannot replace stale historical evidence');
preflight_expect(acts_priced_paper_trade($db,$session,$strategy,$pairs[0],1,bin2hex(random_bytes(16)),'sell',$source($four,'40000.00'),$four)['filled']&&
    RiskControlStat($db,0,$admin,1),'New advisory drawdown breach/staleness cannot block existing sell');
mysqli_close($db);
