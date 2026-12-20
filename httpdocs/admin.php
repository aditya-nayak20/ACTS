<?php
declare(strict_types=1);
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/rbac.php';
require __DIR__ . '/../private/services/local_session.php';

acts_local_session();
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    exit('Method not allowed.');
}
if (!isset($_SESSION['acts_user_id'])) {
    http_response_code(401);
    exit('Sign in first.');
}
try {
    $db = acts_app_db();
    $allowed = acts_can($db, $_SESSION, 'admin.status.view');
    mysqli_close($db);
} catch (Throwable $e) {
    http_response_code(503);
    exit('The local account service is unavailable.');
}
if (!$allowed) {
    http_response_code(403);
    exit('Access denied.');
}
?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>ACTS Admin Status</title><link rel="stylesheet" href="status.css"></head>
<body><main><p class="badge">LOCAL DEMO · PAPER ONLY</p><h1>Admin status</h1><dl><dt>Live trading</dt><dd>Disabled</dd><dt>Paper orders</dt><dd>Not implemented</dd><dt>Access editing</dt><dd>Disabled</dd></dl><p><a href="risk.php">Paper entry controls</a></p><p><a href="account.php">Back to account</a></p></main></body></html>
