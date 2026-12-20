<?php
declare(strict_types=1);
require_once __DIR__ . '/../models/user.php';
require_once __DIR__ . '/rbac.php';

function acts_auth_email(mixed $value): ?string
{
    if (!is_string($value)) {
        return null;
    }
    $email = strtolower(trim($value));
    return strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
}

function acts_auth_login($db, mixed $email, mixed $pass): ?int
{
    $email = acts_auth_email($email);
    if ($email === null || !is_string($pass) || strlen($pass) > 72 || str_contains($pass, "\0")) {
        return null;
    }
    $row = Users($db, ['login_email'=>$email])[0] ?? null;
    /* Unknown accounts follow the same password verification path. */
    $dummy = '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi';
    $ok = password_verify($pass, $row['password_hash'] ?? $dummy);
    return $row !== null && $ok ? (int) $row['id'] : null;
}

function acts_own_account($db, array $session): ?array
{
    $id = $session['acts_user_id'] ?? null;
    return is_int($id) && $id > 0 && acts_can($db, $session, 'account.view.self') ? User($db, $id) : null;
}
