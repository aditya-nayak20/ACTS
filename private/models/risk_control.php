<?php
declare(strict_types=1);

function RiskControl($db, string $key): ?array
{
    $stmt = mysqli_prepare($db, 'SELECT id,status,modified,`by` FROM app_risk_control WHERE user=0 AND control_key=? LIMIT 1');
    mysqli_stmt_bind_param($stmt,'s',$key);
    mysqli_stmt_execute($stmt);
    $r = mysqli_stmt_get_result($stmt);
    $row = mysqli_fetch_assoc($r);
    mysqli_free_result($r);
    mysqli_stmt_close($stmt);
    return $row ?: null;
}
function RiskControls($db, array $filter): array
{
    $row = ($filter['key'] ?? null) === 'paper_entries' ? RiskControl($db,'paper_entries') : null;
    return $row === null ? [] : [$row];
}
function RiskControlNew($db, array $fields): bool { return false; }
function RiskControlUpdate($db, array $fields): bool { return false; }

function RiskControlStat($db, int $status, int $actor, int $expected): bool
{
    if ($actor < 1 || !in_array($status,[0,1],true) || $expected !== 1-$status) { return false; }
    $stmt = mysqli_prepare($db, "UPDATE app_risk_control rc
        JOIN app_user u ON u.id=? AND u.user=u.id AND u.status=1 AND u.role='admin'
        JOIN app_role_permission rp ON rp.role=u.role AND rp.user=0 AND rp.status=1 AND rp.permission_key='risk.control'
        SET rc.status=?,rc.`by`=u.id,rc.modified=UTC_TIMESTAMP(),rc.modified_at=UNIX_TIMESTAMP()
        WHERE rc.user=0 AND rc.control_key='paper_entries' AND rc.status=?");
    mysqli_stmt_bind_param($stmt,'iii',$actor,$status,$expected);
    mysqli_stmt_execute($stmt);
    $ok = mysqli_stmt_affected_rows($stmt) === 1;
    mysqli_stmt_close($stmt);
    return $ok;
}
