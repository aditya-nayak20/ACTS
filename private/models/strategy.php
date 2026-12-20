<?php
declare(strict_types=1);

function Strategy($db, int $id): ?array
{
    $stmt = mysqli_prepare($db, 'SELECT id,strategy_key,version,title,quote_currency,status FROM app_strategy WHERE id=? AND user=0');
    mysqli_stmt_bind_param($stmt, 'i', $id);
    mysqli_stmt_execute($stmt);
    $r = mysqli_stmt_get_result($stmt);
    $row = mysqli_fetch_assoc($r);
    mysqli_free_result($r);
    mysqli_stmt_close($stmt);
    return $row ?: null;
}

function Strategies($db, array $filters): array
{
    /* The service authorizes the reviewer view before invoking this model. */
    $condition = ($filters['reviewer'] ?? false) === true ? 'status IN (2,6,11)' : 'status=11';
    $r = mysqli_query($db, "SELECT id,strategy_key,version,title,quote_currency,status
        FROM app_strategy WHERE user=0 AND $condition ORDER BY id LIMIT 50");
    $rows = mysqli_fetch_all($r, MYSQLI_ASSOC);
    mysqli_free_result($r);
    return $rows;
}

function StrategyNew($db, array $fields): bool { return false; }
function StrategyUpdate($db, array $fields): bool { return false; }

function StrategyStat($db, int $id, int $status, int $actor): bool
{
    if ($actor < 1 || !in_array($status,[6,11],true)) { return false; }
    $stmt = mysqli_prepare($db, "UPDATE app_strategy s
        JOIN app_user u ON u.id=? AND u.user=u.id AND u.status=1 AND u.role='admin'
        JOIN app_role_permission rp ON rp.role=u.role AND rp.user=0 AND rp.status=1 AND rp.permission_key='strategy.review'
        SET s.status=?,s.`by`=u.id,s.modified=UTC_TIMESTAMP(),s.modified_at=UNIX_TIMESTAMP()
        WHERE s.id=? AND s.user=0 AND s.status=2");
    mysqli_stmt_bind_param($stmt, 'iii', $actor, $status, $id);
    mysqli_stmt_execute($stmt);
    $ok = mysqli_stmt_affected_rows($stmt) === 1;
    mysqli_stmt_close($stmt);
    return $ok;
}
