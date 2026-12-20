<?php
declare(strict_types=1);
require_once __DIR__.'/rbac.php';
require_once __DIR__.'/../models/risk_control.php';
require_once __DIR__.'/../models/system_audit.php';

/* Both permission and conditional transition are checked by the existing model.
 * Never reopen paper entries without a durable transition record.
 * Emergency Stop must remain possible if only audit storage is broken. */
function acts_audited_risk_change($db,array $session,int $to): array
{
    $no=['changed'=>false,'audited'=>false];
    if (!in_array($to,[0,1],true)||!acts_can($db,$session,'risk.control')) { return $no; }
    $actor=$session['acts_user_id'];
    mysqli_begin_transaction($db);
    try {
        if (!RiskControlStat($db,$to,$actor,1-$to)) {
            mysqli_rollback($db); return $no;
        }
        if (!SystemAuditNew($db,['actor'=>$actor,'to'=>$to])) { throw new RuntimeException('Audit append failed.'); }
        mysqli_commit($db);
        return ['changed'=>true,'audited'=>true];
    } catch (Throwable $e) {
        mysqli_rollback($db);
        if ($to===0 && RiskControlStat($db,0,$actor,1)) {
            return ['changed'=>true,'audited'=>false];
        }
        return $no;
    }
}

function acts_system_audit_history($db,array $session): ?array
{
    mysqli_begin_transaction($db,MYSQLI_TRANS_START_READ_ONLY|MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
    try {
        if (!acts_can($db,$session,'risk.control') ||
            mysqli_fetch_row(mysqli_execute_query($db,"SELECT id FROM app_user WHERE id=? AND user=id AND role='admin' AND status=1",
                [$session['acts_user_id']]))===null) { mysqli_rollback($db); return null; }
        $rows=SystemAudits($db,[]);
        mysqli_commit($db);
        return $rows;
    } catch (Throwable $e) { mysqli_rollback($db); throw $e; }
}
