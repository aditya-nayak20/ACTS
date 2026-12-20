<?php
declare(strict_types=1);

function UserStrategy($db, int $strategyId, int $user): ?array
{
    if ($user < 1) { return null; }
    $stmt = mysqli_prepare($db, 'SELECT strategy_id,paper_max_notional,status FROM app_user_strategy WHERE user=? AND strategy_id=?');
    mysqli_stmt_bind_param($stmt, 'ii', $user, $strategyId);
    mysqli_stmt_execute($stmt);
    $r = mysqli_stmt_get_result($stmt);
    $row = mysqli_fetch_assoc($r);
    mysqli_free_result($r);
    mysqli_stmt_close($stmt);
    return $row ?: null;
}

function UserStrategies($db, array $filter): array
{
    $user = $filter['user'] ?? 0;
    if (!is_int($user) || $user < 1) { return []; }
    $stmt = mysqli_prepare($db, 'SELECT strategy_id,paper_max_notional,status FROM app_user_strategy WHERE user=? ORDER BY strategy_id LIMIT 50');
    mysqli_stmt_bind_param($stmt, 'i', $user);
    mysqli_stmt_execute($stmt);
    $r = mysqli_stmt_get_result($stmt);
    $rows = mysqli_fetch_all($r, MYSQLI_ASSOC);
    mysqli_free_result($r);
    mysqli_stmt_close($stmt);
    return $rows;
}

function UserStrategyNew($db, array $fields): bool
{
    $id = $fields['strategy_id'];
    $user = $fields['user'];
    $amount = $fields['amount'];
    if ($user < 1) { return false; }
    $stmt = mysqli_prepare($db, "INSERT INTO app_user_strategy
        (user,status,created,created_at,modified,modified_at,`by`,strategy_id,paper_max_notional)
        SELECT u.id,1,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),u.id,s.id,?
        FROM app_strategy s JOIN app_user u ON u.id=? AND u.user=u.id AND u.status=1 AND u.role IN ('user','admin')
        JOIN app_role_permission rp ON rp.role=u.role AND rp.user=0 AND rp.status=1 AND rp.permission_key='strategy.enable'
        WHERE s.id=? AND s.user=0 AND s.status=11
            AND (s.version_max_notional IS NULL OR CAST(? AS DECIMAL(8,2))<=s.version_max_notional)
        ON DUPLICATE KEY UPDATE status=1,paper_max_notional=?,
        modified=UTC_TIMESTAMP(),modified_at=UNIX_TIMESTAMP(),`by`=?");
    mysqli_stmt_bind_param($stmt,'siissi',$amount,$user,$id,$amount,$amount,$user);
    mysqli_stmt_execute($stmt);
    $ok = mysqli_stmt_affected_rows($stmt) > 0;
    mysqli_stmt_close($stmt);
    return $ok;
}

function UserStrategyUpdate($db, array $fields): bool { return UserStrategyNew($db, $fields); }

function UserStrategyStat($db, int $strategyId, int $status, int $user): bool
{
    if ($user < 1 || $status !== 0) { return false; }
    $stmt = mysqli_prepare($db, "UPDATE app_user_strategy es JOIN app_user u
        ON u.id=es.user AND u.user=u.id AND u.status=1
        SET es.status=0,es.modified=UTC_TIMESTAMP(),es.modified_at=UNIX_TIMESTAMP(),es.`by`=u.id
        WHERE es.user=? AND es.strategy_id=? AND es.status=1");
    mysqli_stmt_bind_param($stmt,'ii',$user,$strategyId);
    mysqli_stmt_execute($stmt);
    $ok = mysqli_stmt_affected_rows($stmt) === 1;
    mysqli_stmt_close($stmt);
    return $ok;
}
