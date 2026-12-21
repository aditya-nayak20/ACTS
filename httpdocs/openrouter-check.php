<?php
declare(strict_types=1);
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/local_session.php';
require __DIR__ . '/../private/services/rbac.php';
require __DIR__ . '/../private/services/openrouter_probe.php';

acts_local_session();
header('Cache-Control: private, no-store');
if (!isset($_SESSION['acts_user_id'])) { http_response_code(401); exit('Sign in first.'); }
try {
    $db=acts_app_db();
    $admin=acts_can($db,$_SESSION,'admin.status.view');
    mysqli_close($db);
    if (!$admin) { http_response_code(403); exit('Administrator access required.'); }
} catch (Throwable $e) { http_response_code(503); exit('Setup check unavailable.'); }

$_SESSION['acts_csrf']??=bin2hex(random_bytes(32));
$notice='';
$method=$_SERVER['REQUEST_METHOD']??'GET';
if ($method==='POST') {
    $token=$_POST['csrf']??null;
    if (!is_string($token) || !hash_equals($_SESSION['acts_csrf'],$token)) {
        http_response_code(403); exit('Request rejected.');
    }
    if (($_POST['action']??null)!=='probe') { http_response_code(400); exit('Invalid setup check.'); }
    if (time()-(int)($_SESSION['acts_openrouter_probe_at']??0)<60) {
        http_response_code(429);
        $notice='Wait 60 seconds before the next connection test.';
    } else {
        $probe=acts_openrouter_probe();
        if ($probe['requested']) { $_SESSION['acts_openrouter_probe_at']=time(); }
        $_SESSION['acts_openrouter_probe_result']=['state'=>$probe['state'],'time'=>time(),'requested'=>$probe['requested']];
        header('Location: openrouter-check.php',true,303); exit;
    }
} elseif ($method!=='GET') { header('Allow: GET, POST'); http_response_code(405); exit; }

$labels=[
    'advisor_off'=>'OpenRouter is off. No request was sent.',
    'key_missing_or_invalid'=>'The local key is missing or its format is invalid. No request was sent.',
    'php_curl_missing'=>'PHP cURL is missing. No request was sent.',
    'connection_failed'=>'Could not reach OpenRouter over HTTPS.',
    'access_rejected'=>'OpenRouter refused access. Check the key and account permissions locally.',
    'free_request_not_authorized'=>'The provider did not authorize the free request. No paid fallback was tried.',
    'free_rate_limit'=>'The free quota or request rate limit was reached. Try again later.',
    'free_route_unavailable'=>'No free model was available for this request. No paid fallback was tried.',
    'request_rejected'=>'OpenRouter rejected this free request.',
    'reply_not_verified'=>'The response did not meet the zero-cost and valid-output checks.',
    'free_reply_verified'=>'Free API verified: a valid zero-cost response was received.',
];
$last=$_SESSION['acts_openrouter_probe_result']??null;
function acts_probe_html(mixed $v): string { return htmlspecialchars((string)$v,ENT_QUOTES | ENT_SUBSTITUTE,'UTF-8'); }
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>ACTS OpenRouter Free Connection Test</title><link rel="stylesheet" href="status.css"></head>
<body><main><p class="badge">OPTIONAL · NO ORDERS</p><h1>OpenRouter Free connection test</h1>
<p>Run test sends one synthetic free request to OpenRouter. It may use one free request from your quota. It does not send market data, strategy IDs or wallet information.</p>
<p>The API key must be configured in the selected local credential source. Use API settings in database mode; never paste keys into connection test messages.</p>
<?php if ($notice!==''): ?><p role="alert"><?=acts_probe_html($notice)?></p><?php endif; ?>
<?php if ($last!==null): ?>
<p role="status"><?=acts_probe_html($labels[$last['state']]??'Test unavailable.')?> · <?=gmdate('Y-m-d H:i:s',(int)$last['time'])?> UTC</p>
<?php else: ?><p>No connection test in this session yet.</p><?php endif; ?>
<form method="post"><input type="hidden" name="csrf" value="<?=acts_probe_html($_SESSION['acts_csrf'])?>">
<button name="action" value="probe">Run free connection test</button></form>
<p><a href="setup-check.php">Back to Setup check</a></p></main></body></html>
