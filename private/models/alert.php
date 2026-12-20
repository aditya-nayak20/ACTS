<?php
declare(strict_types=1);

function Alert($db, int $id, int $owner): ?array
{
    if ($id < 1 || $owner < 1) { return null; }
    $r=mysqli_execute_query($db,'SELECT id,event_type,reference_id,status,created
        FROM app_alert WHERE id=? AND user=? AND status IN (2,4)',[$id,$owner]);
    return mysqli_fetch_assoc($r) ?: null;
}

function Alerts($db, array $filters): array
{
    $owner=$filters['owner'] ?? 0;
    if (!is_int($owner) || $owner<1) { return []; }
    $r=mysqli_execute_query($db,'SELECT id,event_type,reference_id,status,created
        FROM app_alert WHERE user=? AND status IN (2,4)
        ORDER BY (status=2) DESC,id DESC LIMIT 11',[$owner]);
    return mysqli_fetch_all($r,MYSQLI_ASSOC);
}

/* Insert only for a completed paper order owned by the recipient. */
function AlertNew($db, array $fields): bool
{
    $owner=$fields['owner'] ?? 0;
    $order=$fields['order'] ?? 0;
    if (!is_int($owner) || !is_int($order) || $owner<1 || $order<1) { return false; }
    mysqli_execute_query($db,"INSERT INTO app_alert
        (user,status,created,created_at,modified,modified_at,`by`,event_type,reference_id)
        SELECT o.user,2,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),0,'paper_fill',o.id
        FROM app_paper_order o WHERE o.user=? AND o.id=? AND o.status=4",[$owner,$order]);
    return mysqli_affected_rows($db)===1;
}

function AlertUpdate($db, array $fields): bool { return false; }

function AlertStat($db, int $id, int $status, int $owner): bool
{
    if ($id<1 || $owner<1 || $status!==4) { return false; }
    mysqli_execute_query($db,"UPDATE app_alert a JOIN app_user u ON u.id=a.user AND u.user=u.id AND u.status=1
        JOIN app_role_permission rp ON rp.role=u.role AND rp.user=0 AND rp.status=1 AND rp.permission_key='alert.inbox'
        SET a.status=4,a.modified=UTC_TIMESTAMP(),a.modified_at=UNIX_TIMESTAMP(),a.`by`=u.id
        WHERE a.id=? AND a.user=? AND a.status=2",[$id,$owner]);
    return mysqli_affected_rows($db)===1;
}
