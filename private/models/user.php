<?php
declare(strict_types=1);

/* Identity is self-owned. Credential lookup is separate from aggregate role counts. */
function User($db, int $id): ?array
{
    $stmt = mysqli_prepare($db, "SELECT id,email,display_name FROM app_user
        WHERE id=? AND user=? AND status=1 AND role IN ('user','admin') LIMIT 1");
    mysqli_stmt_bind_param($stmt, 'ii', $id, $id);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $row = mysqli_fetch_assoc($result);
    mysqli_free_result($result);
    mysqli_stmt_close($stmt);
    return $row;
}

function Users($db, array $filter): array
{
    if (($filter['role_counts']??false)===true) {
        return mysqli_fetch_all(mysqli_query($db,"SELECT role,status,COUNT(*) AS total
            FROM app_user WHERE id=user AND role IN ('user','admin') GROUP BY role,status"),MYSQLI_ASSOC);
    }
    $email = $filter['login_email'] ?? null;
    if (!is_string($email) || $email === '') {
        return [];
    }
    $stmt = mysqli_prepare($db, "SELECT id,password_hash FROM app_user
        WHERE email=? AND id=user AND status=1 AND role IN ('user','admin') LIMIT 1");
    mysqli_stmt_bind_param($stmt, 's', $email);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $rows = mysqli_fetch_all($result, MYSQLI_ASSOC);
    mysqli_free_result($result);
    mysqli_stmt_close($stmt);
    return $rows;
}

/* CLI provisioning only. The account is not visible until it owns its row. */
function UserNew($db, array $fields): int
{
    if (PHP_SAPI !== 'cli') {
        throw new RuntimeException('Provisioning requires the local CLI.');
    }
    $email = $fields['email'];
    $name = $fields['display_name'];
    $hash = $fields['password_hash'];
    $role = $fields['role'] ?? 'user';
    if (!in_array($role, ['user','admin'], true)) {
        throw new InvalidArgumentException('Unsupported demo role.');
    }
    mysqli_begin_transaction($db);
    try {
        $stmt = mysqli_prepare($db, "INSERT INTO app_user
            (user,status,created,created_at,modified,modified_at,`by`,email,display_name,password_hash,role)
            VALUES (0,1,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),0,?,?,?,?)");
        mysqli_stmt_bind_param($stmt, 'ssss', $email, $name, $hash, $role);
        mysqli_stmt_execute($stmt);
        $id = (int) mysqli_insert_id($db);
        mysqli_stmt_close($stmt);
        $stmt = mysqli_prepare($db, 'UPDATE app_user SET user=? WHERE id=? AND user=0');
        mysqli_stmt_bind_param($stmt, 'ii', $id, $id);
        mysqli_stmt_execute($stmt);
        if ($id < 1 || mysqli_stmt_affected_rows($stmt) !== 1) {
            throw new RuntimeException('Could not establish account ownership.');
        }
        mysqli_stmt_close($stmt);
        mysqli_commit($db);
        return $id;
    } catch (Throwable $e) {
        mysqli_rollback($db);
        throw $e;
    }
}

/* Reserved until profile settings and lifecycle permissions are approved. */
function UserUpdate($db, array $fields): bool
{
    return false;
}

function UserStat($db, int $id, int $status): bool
{
    return false;
}
