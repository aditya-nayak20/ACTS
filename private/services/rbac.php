<?php
declare(strict_types=1);
require_once __DIR__ . '/../models/role_permission.php';

function acts_permission_keys(): array
{
    return ['account.view.self','admin.status.view','strategy.review','strategy.enable','risk.control','alert.inbox'];
}

function acts_can($db, array $session, string $permission): bool
{
    $id = $session['acts_user_id'] ?? null;
    if (!is_int($id) || $id < 1 ||
        !in_array($permission, acts_permission_keys(), true)) {
        return false;
    }
    return RolePermissions($db, ['account_id'=>$id,'permission_key'=>$permission]) !== [];
}
