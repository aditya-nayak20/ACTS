<?php
declare(strict_types=1);
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/auth.php';

/* Local demo only. Do not expose this entry point through an Internet-facing proxy. */
if (!in_array(getenv('ACTS_ENV'), ['local','test'], true) ||
    !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1','::1'], true)) {
    http_response_code(404);
    exit;
}
header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_name('ACTSDEMO');
session_set_cookie_params(['path'=>'/', 'httponly'=>true, 'samesite'=>'Strict',
    'secure'=> !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off']);
session_start();
$_SESSION['acts_csrf'] ??= bin2hex(random_bytes(32));

$account = null;
$error = '';
try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $token = $_POST['csrf'] ?? null;
        if (!is_string($token) || !hash_equals($_SESSION['acts_csrf'], $token)) {
            http_response_code(403);
            exit('Request rejected.');
        }
        $action = $_POST['action'] ?? null;
        if ($action === 'logout') {
            $_SESSION = [];
            session_regenerate_id(true);
            header('Location: account.php', true, 303);
            exit;
        }
        if ($action !== 'login' || isset($_SESSION['acts_user_id'])) {
            http_response_code(400);
            exit('Invalid request.');
        }
        $db = acts_app_db();
        $id = acts_auth_login($db, $_POST['email'] ?? null, $_POST['password'] ?? null);
        mysqli_close($db);
        if ($id === null) {
            http_response_code(401);
            $error = 'Email or password is incorrect.';
        } else {
            if (!session_regenerate_id(true)) {
                throw new RuntimeException('Could not secure the session.');
            }
            $_SESSION = ['acts_user_id'=>$id, 'acts_csrf'=>bin2hex(random_bytes(32))];
            header('Location: account.php', true, 303);
            exit;
        }
    } elseif (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        header('Allow: GET, POST');
        http_response_code(405);
        exit;
    } elseif (isset($_SESSION['acts_user_id'])) {
        $db = acts_app_db();
        $account = acts_own_account($db, $_SESSION);
        mysqli_close($db);
        if ($account === null) {
            unset($_SESSION['acts_user_id']);
        }
    }
} catch (Throwable $e) {
    http_response_code(503);
    $error = 'The local account service is unavailable. Check the database setup.';
}
function acts_html(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>ACTS Demo Account</title><link rel="stylesheet" href="status.css"></head>
<body><main><p class="badge">LOCAL DEMO · PAPER ONLY</p><h1>ACTS account</h1>
<?php if ($error !== ''): ?><p role="alert"><?=acts_html($error)?></p><?php endif; ?>
<?php if ($account !== null): ?>
<h2><?=acts_html($account['display_name'])?></h2><p><?=acts_html($account['email'])?></p>
<form method="post"><input type="hidden" name="csrf" value="<?=acts_html($_SESSION['acts_csrf'])?>"><button name="action" value="logout">Sign out</button></form>
<?php elseif (!isset($_SESSION['acts_user_id'])): ?>
<form method="post">
<input type="hidden" name="csrf" value="<?=acts_html($_SESSION['acts_csrf'])?>">
<label>Email <input type="email" name="email" autocomplete="username" required></label>
<label>Password <input type="password" name="password" autocomplete="current-password" required></label>
<button name="action" value="login">Sign in</button>
</form>
<?php endif; ?>
<p><a href="index.php">Back to status</a></p></main></body></html>
