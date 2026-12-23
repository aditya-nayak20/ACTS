<?php
declare(strict_types=1);
require __DIR__ . '/../private/services/paper_dashboard.php';

function verify_alerts(bool $ok,string $message): void
{
    if (!$ok) { fwrite(STDERR,$message.PHP_EOL); exit(1); }
}

foreach ([[0,'normal','0%',100],[79,'normal','79%',21],[80,'near','80%',20],
          [99,'near','99%',1],[100,'limit','100%',0],[121,'limit','100%+',0]]
    as [$used,$state,$percent,$available]) {
    $r=acts_paper_risk_indicator($used,100);
    verify_alerts($r['state']===$state && $r['percent']===$percent && $r['available']===$available &&
        $r['warning_at']===80,'Incorrect warning boundary or available amount.');
}
verify_alerts(acts_paper_risk_indicator(5,7)['state']==='normal' && acts_paper_risk_indicator(6,7)['state']==='near',
    'Rounding marked a value below 80 percent.');
$inr=acts_paper_risk_alerts(['exposure'=>600000,'exposure_cap'=>750000,'daily_loss'=>15000,'daily_cap'=>15000,'weekly_loss'=>45000,'weekly_cap'=>45000,'monthly_loss'=>45000,'monthly_cap'=>120000]);
$usdt=acts_paper_risk_alerts(['exposure'=>0,'exposure_cap'=>75000,'daily_loss'=>0,'daily_cap'=>3000,'weekly_loss'=>0,'weekly_cap'=>9000,'monthly_loss'=>0,'monthly_cap'=>24000]);
verify_alerts($inr['exposure']['state']==='near' && $inr['daily']['state']==='limit' &&
    $usdt['exposure']['state']==='normal' && $usdt['daily']['state']==='normal' && $inr['weekly']['state']==='limit' && $inr['monthly']['state']==='normal',
    'Metric or currency states were combined.');
verify_alerts(acts_paper_risk_alerts(null)===null && acts_paper_risk_alerts(['daily_loss'=>0])===null &&
    acts_paper_risk_indicator(-1,100)===null && acts_paper_risk_indicator(0,0)===null &&
    acts_paper_risk_indicator(0,PHP_INT_MAX)===null,'Unverified risk state generated reassuring usage.');
verify_alerts(acts_paper_period_bounds('2026-01-01')===['day'=>'2026-01-01','week'=>'2025-12-29','month'=>'2026-01-01','end'=>'2026-01-02'] &&
    acts_paper_period_bounds('2026-01-05')['week']==='2026-01-05' &&
    acts_paper_period_bounds('2026-01-31')['end']==='2026-02-01','UTC week/month boundary incorrect.');
$state=['exposure'=>100,'daily_loss'=>9,'weekly_loss'=>99,'monthly_loss'=>99,'exposure_cap'=>1000,
    'daily_cap'=>10,'weekly_cap'=>100,'monthly_cap'=>200];
verify_alerts(acts_paper_period_gate($state,0,1,true)==='ACCOUNT_DAILY_LOSS_LIMIT','Daily still enforced.');
$state['daily_loss']=0;
verify_alerts(acts_paper_period_gate($state,-10,1,true)==='ACCOUNT_WEEKLY_LOSS_LIMIT' &&
    acts_paper_period_gate($state,1,0,true)===null &&
    acts_paper_period_gate($state,-10,1,false)===null,'Weekly boundary or reserved buy/exit side wrong.');
$state['monthly_loss']=199;$state['weekly_loss']=10;
verify_alerts(acts_paper_period_gate($state,0,1,true)==='ACCOUNT_MONTHLY_LOSS_LIMIT' &&
    acts_paper_period_gate($state,0,0,true)===null &&
    acts_paper_period_gate($state,-10,1,false)===null,'Monthly guard boundary or sell behavior wrong.');
unset($state['weekly_cap']);
verify_alerts(acts_paper_period_gate($state,0,0,true)==='ACCOUNT_RISK_UNVERIFIED','Missing period settings passed.');
echo "PASS: dashboard risk warnings at 80%, cap boundary, per-currency metrics and unavailable state.\n";
