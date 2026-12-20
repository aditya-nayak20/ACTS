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
$inr=acts_paper_risk_alerts(['exposure'=>600000,'exposure_cap'=>750000,'daily_loss'=>15000,'daily_cap'=>15000]);
$usdt=acts_paper_risk_alerts(['exposure'=>0,'exposure_cap'=>75000,'daily_loss'=>0,'daily_cap'=>3000]);
verify_alerts($inr['exposure']['state']==='near' && $inr['daily']['state']==='limit' &&
    $usdt['exposure']['state']==='normal' && $usdt['daily']['state']==='normal',
    'Metric or currency states were combined.');
verify_alerts(acts_paper_risk_alerts(null)===null && acts_paper_risk_alerts(['daily_loss'=>0])===null &&
    acts_paper_risk_indicator(-1,100)===null && acts_paper_risk_indicator(0,0)===null &&
    acts_paper_risk_indicator(0,PHP_INT_MAX)===null,'Unverified risk state generated reassuring usage.');
echo "PASS: dashboard risk warnings at 80%, cap boundary, per-currency metrics and unavailable state.\n";
