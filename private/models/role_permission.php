<?php
declare(strict_types=1);

/* System-owned mappings are read only for this milestone. */
function RolePermission($db, int $id): ?array
{
    $stmt = mysqli_prepare($db, 'SELECT id,role,permission_key,status FROM app_role_permission WHERE id=? AND user=0 LIMIT 1');
    mysqli_stmt_bind_param($stmt, 'i', $id);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $row = mysqli_fetch_assoc($result);
    mysqli_free_result($result);
    mysqli_stmt_close($stmt);
    return $row ?: null;
}

function RolePermissions($db, array $filter): array
{
    if (($filter['role_overview']??false)===true) {
        return mysqli_fetch_all(mysqli_query($db,"SELECT role,permission_key,status
            FROM app_role_permission WHERE user=0 AND role IN ('user','admin')
            ORDER BY role,permission_key LIMIT 101"),MYSQLI_ASSOC);
    }
    $id = $filter['account_id'] ?? null;
    $key = $filter['permission_key'] ?? null;
    if (!is_int($id) || $id < 1 || !is_string($key) || $key === '') {
        return [];
    }
    $stmt = mysqli_prepare($db, "SELECT rp.id,rp.permission_key
        FROM app_user u JOIN app_role_permission rp ON rp.role=u.role
        WHERE u.id=? AND u.user=u.id AND u.status=1 AND u.role IN ('user','admin')
          AND rp.user=0 AND rp.status=1 AND rp.permission_key=? LIMIT 1");
    mysqli_stmt_bind_param($stmt, 'is', $id, $key);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $rows = mysqli_fetch_all($result, MYSQLI_ASSOC);
    mysqli_free_result($result);
    mysqli_stmt_close($stmt);
    return $rows;
}

/* No public privilege-management write paths until approval rules exist. */
function RolePermissionNew($db, array $fields): bool { return false; }
function RolePermissionUpdate($db, array $fields): bool { return false; }
function RolePermissionStat($db, int $id, int $status): bool { return false; }
