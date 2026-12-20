<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='test'||
    !preg_match('/\Aacts_test(?:_[a-z0-9_]+)?\z/',(string)getenv('ACTS_DB_NAME'))) { exit(1); }
require __DIR__.'/../private/config/db.php';
require __DIR__.'/../private/services/system_audit.php';
function verify_system_audit(bool $ok,string $m): void { if (!$ok) { fwrite(STDERR,$m.PHP_EOL); exit(1); } }
$db=acts_app_db();
$ident=mysqli_fetch_all(mysqli_query($db,"SELECT id,email FROM app_user WHERE email IN ('a@example.invalid','c@example.invalid')"),MYSQLI_ASSOC);
$ids=array_column($ident,'id','email');
$a=['acts_user_id'=>(int)($ids['a@example.invalid']??0)];
$c=['acts_user_id'=>(int)($ids['c@example.invalid']??0)];
verify_system_audit(min($a['acts_user_id'],$c['acts_user_id'])>0,'Missing fixtures.');
verify_system_audit((int)RiskControl($db,'paper_entries')['status']===0,'Expected paused state.');
verify_system_audit(acts_system_audit_history($db,$a)===null &&
    acts_audited_risk_change($db,$a,1)===['changed'=>false,'audited'=>false],'Nonadmin audit access or change accepted.');
$before=acts_system_audit_history($db,$c);
verify_system_audit(is_array($before),'Admin view unavailable.');
verify_system_audit(acts_audited_risk_change($db,$c,1)===['changed'=>true,'audited'=>true] &&
    acts_audited_risk_change($db,$c,1)===['changed'=>false,'audited'=>false] &&
    acts_audited_risk_change($db,$c,0)===['changed'=>true,'audited'=>true],'Transition or replay wrong.');
$rows=acts_system_audit_history($db,$c);
verify_system_audit(count($rows)===count($before)+2 &&
    array_column(array_slice($rows,0,2),'event_type')===['PAPER_PAUSED','PAPER_RESUMED'] &&
    (int)$rows[0]['actor']===$c['acts_user_id'] && (int)$rows[0]['from_status']===1 &&
    (int)$rows[0]['to_status']===0 && (int)$rows[1]['from_status']===0 && (int)$rows[1]['to_status']===1,
    'Wrong audit events or actor.');
$last=(int)$rows[0]['id'];
verify_system_audit(!SystemAuditUpdate($db,['id'=>$last])&&!SystemAuditStat($db,$last,100)&&
    SystemAudit($db,$last)===$rows[0],'Audit event changed.');
// Inject audit-store failure on this disposable connection without damaging the permanent table.
mysqli_query($db,'CREATE TEMPORARY TABLE app_system_audit_event (dummy INT)');
try {
    verify_system_audit(acts_audited_risk_change($db,$c,1)===['changed'=>false,'audited'=>false] &&
        (int)RiskControl($db,'paper_entries')['status']===0,'Audit failure allowed resume.');
    verify_system_audit(RiskControlStat($db,1,$c['acts_user_id'],0),'Could not create emergency-stop test fixture.');
    verify_system_audit(acts_audited_risk_change($db,$c,0)===['changed'=>true,'audited'=>false] &&
        (int)RiskControl($db,'paper_entries')['status']===0,'Audit failure prevented emergency stop.');
} finally { mysqli_query($db,'DROP TEMPORARY TABLE app_system_audit_event'); }
verify_system_audit(acts_system_audit_history($db,$c)===$rows,'Failed audit storage altered history.');
mysqli_close($db);
echo "PASS: paper control audit, unauthorized access, replay, append-only paths, audit-failure resume denial and emergency stop.\n";
