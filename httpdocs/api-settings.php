<?php
declare(strict_types=1);
require __DIR__.'/../private/services/local_session.php';
require __DIR__.'/../private/services/api_profile.php';
acts_local_session();
if (!isset($_SESSION['acts_user_id'])) { http_response_code(401); exit('Sign in first.'); }
$_SESSION['acts_csrf']??=bin2hex(random_bytes(32));
$method=$_SERVER['REQUEST_METHOD']??'GET';
try {
    $db=acts_app_db();
    if (!acts_can($db,$_SESSION,'admin.status.view')) { http_response_code(403); exit('Administrator access required.'); }
    if ($method==='POST') {
        $csrf=$_POST['csrf']??null;
        if (!is_string($csrf)||!hash_equals($_SESSION['acts_csrf'],$csrf)) { http_response_code(403); exit('Request rejected.'); }
        $provider=$_POST['provider']??null;
        $action=$_POST['action']??null;
        if (!is_string($provider)||!is_string($action)) { http_response_code(400); exit('Invalid request.'); }
        $data=['key'=>$_POST['key']??null];
        if (in_array($provider,['coindcx','bybit_demo','binance_testnet'],true)) { $data['secret']=$_POST['secret']??null; }
        try { $ok=acts_api_profile_change($db,$_SESSION,$provider,$action,$data); }
        catch (Throwable $e) { $ok=false; }
        $_SESSION['acts_api_notice']=$ok?'Settings saved. No provider request was sent.':'Settings not changed. Check mode, local master key and input.';
        header('Location: api-settings.php',true,303); exit;
    }
    if ($method!=='GET') { header('Allow: GET, POST'); http_response_code(405); exit; }
    $rows=array_column(ApiProfiles($db),'status','provider');
    mysqli_close($db);
} catch (Throwable $e) { http_response_code(503); exit('API settings unavailable.'); }
$notice=$_SESSION['acts_api_notice']??''; unset($_SESSION['acts_api_notice']);
$database=acts_api_source()==='database';
function acts_api_html(string $v): string { return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>ACTS API settings</title><link rel="stylesheet" href="status.css"></head>
<body><main><p class="badge">LOCAL ONLY · NO ORDERS</p><h1>API settings</h1>
<p>Mode: <?=acts_api_html(acts_api_source())?>. Database credentials are encrypted with an external local master key. Saving new keys disables the profile until explicitly enabled. Keys are never displayed.</p>
<p>OpenRouter remains Free only. CoinDCX permits only the existing no-order connection test. Bybit and Binance require separate DEMO / TESTNET keys, never production keys. Live trading is OFF.</p>
<?php if ($notice!==''): ?><p role="status"><?=acts_api_html($notice)?></p><?php endif; ?>
<?php foreach (['openrouter'=>'OpenRouter Free','coindcx'=>'CoinDCX account probe','bybit_demo'=>'Bybit DEMO Spot only','binance_testnet'=>'Binance Spot TESTNET only'] as $provider=>$label): ?>
<section><h2><?=acts_api_html($label)?></h2>
<p>Database profile: <?=!isset($rows[$provider])?'Not configured':((int)$rows[$provider]===1?'Enabled (connection unverified)':'Disabled')?></p>
<?php if ($database): ?>
<form method="post" autocomplete="off"><input type="hidden" name="csrf" value="<?=acts_api_html($_SESSION['acts_csrf'])?>">
<input type="hidden" name="provider" value="<?=acts_api_html($provider)?>">
<label>New API key <input type="password" name="key" maxlength="512" required autocomplete="new-password"></label>
<?php if (in_array($provider,['coindcx','bybit_demo','binance_testnet'],true)): ?><label>API secret <input type="password" name="secret" maxlength="512" required autocomplete="new-password"></label><?php endif; ?>
<button name="action" value="save">Save encrypted (disabled)</button></form>
<form method="post"><input type="hidden" name="csrf" value="<?=acts_api_html($_SESSION['acts_csrf'])?>">
<input type="hidden" name="provider" value="<?=acts_api_html($provider)?>">
<button name="action" value="enable">Enable profile</button><button name="action" value="disable">Disable profile</button></form>
<?php endif; ?></section><?php endforeach; ?>
<p><a href="openrouter-check.php">Free API connection test</a> · <a href="setup-check.php">Setup check</a></p></main></body></html>
