<?php
declare(strict_types=1);
require __DIR__.'/../private/services/paper_position_plan.php';
function plan_expect(bool $ok,string $label): void { if (!$ok) { throw new RuntimeException($label); } }
$rules=['pair_exposure_minor'=>500000,'pair_daily_loss_minor'=>10000,'account_exposure_minor'=>750000,
    'account_daily_loss_minor'=>15000,'stop_loss_bps'=>200,'take_profit_bps'=>400,
    'account_weekly_loss_minor'=>45000,'account_monthly_loss_minor'=>120000,
    'trade_risk_budget_minor'=>220,'min_reward_risk_hundredths'=>150,'max_drawdown_bps'=>1000];
$scope=['exposure'=>0,'exposure_cap'=>750000,'daily_loss'=>0,'daily_cap'=>15000,
    'weekly_loss'=>0,'weekly_cap'=>45000,'monthly_loss'=>0,'monthly_cap'=>120000];
$entry=10000000000;
$terms=acts_paper_plan_terms($entry,9800000000,10400000000,100);
plan_expect($terms!==null&&$terms['notional_minor']===10000&&$terms['cash_minor']===10010&&
    $terms['loss_minor']===220&&$terms['reward_minor']===379,'Exact fees, loss or reward wrong.');
$r=acts_paper_position_plan('INR',$rules,$scope,$entry,10010);$plan=$r['plan'];
plan_expect($r['state']==='PLAN_PREVIEW'&&$plan['lots']===100&&$plan['ratio_hundredths']===172&&
    $r['execution_allowed']===false&&$r['live']===false,'Max lots, ratio or safety wrong.');
$r=acts_paper_position_plan('INR',array_replace($rules,['min_reward_risk_hundredths'=>200]),$scope,$entry,10010);
plan_expect($r['state']==='NO_PLAN'&&$r['plan']===null,'Below-required ratio accepted.');
$r=acts_paper_position_plan('INR',array_replace($rules,['trade_risk_budget_minor'=>219]),$scope,$entry,10010);
plan_expect($r['plan']!==null&&$r['plan']['lots']<100&&$r['plan']['loss_minor']<=219,'Risk budget did not reduce size.');
$r=acts_paper_position_plan('INR',$rules,array_replace($scope,['daily_loss'=>14999,'weekly_loss'=>14999,'monthly_loss'=>14999]),$entry,10010);
plan_expect($r['state']==='NO_PLAN'&&$r['reason']==='NO_REMAINING_RISK_OR_CAPITAL','Daily boundary not respected.');
$r=acts_paper_position_plan('INR',$rules,array_replace($scope,['weekly_loss'=>44999]),$entry,10010);
plan_expect($r['reason']==='NO_REMAINING_RISK_OR_CAPITAL','Weekly boundary not respected.');
$r=acts_paper_position_plan('INR',$rules,array_replace($scope,['monthly_loss'=>119999]),$entry,10010);
plan_expect($r['reason']==='NO_REMAINING_RISK_OR_CAPITAL','Monthly boundary not respected.');
$r=acts_paper_position_plan('INR',$rules,array_replace($scope,['exposure'=>750000]),$entry,10010);
plan_expect($r['reason']==='NO_REMAINING_RISK_OR_CAPITAL','Exposure limit not respected.');
plan_expect(acts_paper_position_plan('USDT',$rules,$scope,$entry,10010)['state']==='NO_PLAN'&&
    acts_paper_position_plan('INR',$rules,null,$entry,10010)['state']==='NO_PLAN'&&
    acts_paper_position_plan('INR',$rules,$scope,1,10010)['state']==='NO_PLAN'&&
    acts_paper_position_plan('INR',$rules,$scope,PHP_INT_MAX,10010)['state']==='NO_PLAN',
    'Mismatched quote, invalid price or unverified account passed.');
$usdt=['pair_exposure_minor'=>50000,'pair_daily_loss_minor'=>2000,'account_exposure_minor'=>75000,
    'account_daily_loss_minor'=>3000,'stop_loss_bps'=>200,'take_profit_bps'=>400,'account_weekly_loss_minor'=>9000,
    'account_monthly_loss_minor'=>24000,'trade_risk_budget_minor'=>220,'min_reward_risk_hundredths'=>150,'max_drawdown_bps'=>1000];
$usdScope=array_replace($scope,['exposure_cap'=>75000,'daily_cap'=>3000,'weekly_cap'=>9000,'monthly_cap'=>24000]);
plan_expect(acts_paper_position_plan('USDT',$usdt,$usdScope,$entry,10010)['plan']['lots']===100,'Independent USDT plan failed.');
echo "PASS: integer hypothetical position sizing, rounded fees, ratio and loss headroom, independent INR/USDT, execution always OFF.\n";
