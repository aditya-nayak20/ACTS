<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='test'||getenv('ACTS_DB_NAME')!=='acts_test') { exit(1); }
require __DIR__.'/../private/config/db.php';
require __DIR__.'/../private/models/user.php';
require __DIR__.'/../private/services/strategy.php';
require __DIR__.'/../private/services/paper_wallet.php';
function rules_expect(bool $pass,string $label): void { if (!$pass) { throw new RuntimeException($label); } }
$db=acts_app_db();
$owner=UserNew($db,['email'=>'dynamic-risk-fixture@example.invalid','display_name'=>'Risk settings fixture',
    'role'=>'user','password_hash'=>password_hash(bin2hex(random_bytes(20)),PASSWORD_BCRYPT)]);
$admin=(int)(mysqli_fetch_row(mysqli_query($db,"SELECT id FROM app_user WHERE email='c@example.invalid'"))[0]??0);
$session=['acts_user_id'=>$owner];
$initial=acts_paper_rule_current($db,$owner,'INR');
rules_expect($initial!==null && $initial['pair_exposure_minor']===500000 && $initial['account_daily_loss_minor']===15000,'Defaults missing.');
$form=['pair_exposure_minor'=>'5.00','pair_daily_loss_minor'=>'3.00','account_exposure_minor'=>'10.00',
 'account_daily_loss_minor'=>'4.00','account_weekly_loss_minor'=>'12.00','account_monthly_loss_minor'=>'32.00','trade_risk_budget_minor'=>'2.00','min_reward_risk_hundredths'=>'1.50','max_drawdown_bps'=>'5.00','stop_loss_bps'=>'2.00','take_profit_bps'=>'4.00'];
rules_expect(RiskControlStat($db,0,$admin,1) || (int)RiskControl($db,'paper_entries')['status']===0,'Failed to pause.');
rules_expect(acts_paper_rule_save($db,$session,'INR',$form),'Saving owner settings failed.');
$row=acts_paper_rule_current($db,$owner,'INR');
rules_expect($row['pair_exposure_minor']===500 && $row['account_exposure_minor']===1000 &&
 $row['stop_loss_bps']===200 && $row['take_profit_bps']===400 && $row['trade_risk_budget_minor']===200 && $row['min_reward_risk_hundredths']===150,'Saved settings mismatch.');
rules_expect(acts_paper_rule_current($db,$owner,'USDT')['account_exposure_minor']===75000 &&
 acts_paper_rule_current($db,$admin,'INR')['account_exposure_minor']===750000,'Settings leaked across accounts or currencies.');
rules_expect(!acts_paper_rule_save($db,$session,'INR',array_replace($form,['account_exposure_minor'=>'999999.00'])),'Ceiling breached.');
rules_expect(!acts_paper_rule_save($db,$session,'INR',array_replace($form,['trade_risk_budget_minor'=>'3.01'])) &&
    !acts_paper_rule_save($db,$session,'INR',array_replace($form,['min_reward_risk_hundredths'=>'0.99'])),'Unsafe planning settings accepted.');
rules_expect(acts_paper_exit_preview($row,1000,980)==='STOP_LOSS_THRESHOLD' &&
 acts_paper_exit_preview($row,1000,1040)==='TAKE_PROFIT_THRESHOLD' &&
 acts_paper_exit_preview($row,1000,1000)==='HOLD_THRESHOLD_NOT_REACHED','Exit threshold preview incorrect.');
$inr=0;
foreach (Strategies($db,[]) as $s) { if ($s['strategy_key']==='DEMO_PAPER'&&(int)$s['version']===1) { $inr=(int)$s['id']; } }
rules_expect($inr>0 && acts_strategy_action($db,$session,'enable',$inr,'100.00') &&
 acts_paper_open_wallet($db,$session) && RiskControlStat($db,1,$admin,0),'Fixtures not ready.');
rules_expect(!acts_paper_rule_save($db,$session,'INR',$form),'Rules edited while entries open.');
$fill=acts_paper_simulate($db,$session,$inr,'buy',1,bin2hex(random_bytes(16)));
rules_expect(!$fill['filled'] && $fill['reason']==='EXPOSURE_LIMIT','Saved cap not enforced by simulated fill.');
$state=acts_account_paper_risk($db,$owner,'INR');
rules_expect($state['exposure_cap']===1000 && $state['daily_cap']===400,'Account limits not read from DB.');
rules_expect(RiskControlStat($db,0,$admin,1),'Pause failed.');
mysqli_close($db);
echo "PASS: persisted dynamic limits, quote and owner isolation, bounded settings, exact threshold preview and runtime enforcement.\n";
