<?php
declare(strict_types=1);
require __DIR__.'/../private/config/db.php';
require __DIR__.'/../private/services/local_session.php';
require __DIR__.'/../private/services/live_spot_filter.php';
require __DIR__.'/../private/services/rbac.php';
acts_local_session();
if(!isset($_SESSION['acts_user_id'])){http_response_code(401);exit('Sign in first.');}
$_SESSION['acts_csrf']??=bin2hex(random_bytes(32));$result=null;
try{
    $db=acts_app_db();$allowed=acts_can($db,$_SESSION,'admin.status.view')&&acts_can($db,$_SESSION,'risk.control');mysqli_close($db);
    if(!$allowed){http_response_code(403);exit('Admin access required.');}
    $method=$_SERVER['REQUEST_METHOD']??'GET';
    if($method==='POST'){
        $token=$_POST['csrf']??null;
        if(!is_string($token)||!hash_equals($_SESSION['acts_csrf'],$token)){http_response_code(403);exit('Request rejected.');}
        $pair=$_POST['pair']??null;$qty=$_POST['quantity']??null;$price=$_POST['price']??null;
        if(!is_string($pair)||!acts_market_pair_valid($pair)||acts_live_contract_quantity($qty)===null||acts_live_contract_quantity($price)===null){
            http_response_code(400);exit('Invalid hypothetical inputs.');
        }
        if(time()-(int)($_SESSION['acts_live_market_check_at']??0)<5){header('Retry-After: 5');http_response_code(429);exit('Wait before refreshing.');}
        $_SESSION['acts_live_market_check_at']=time();session_write_close();
        $result=acts_live_spot_filter_preview($pair,$qty,$price,acts_spot_filter_catalog_read());
    }elseif($method!=='GET'){header('Allow: GET, POST');http_response_code(405);exit;}
}catch(Throwable $e){http_response_code(503);exit('Public filter check unavailable. Live remains OFF.');}
function market_check_html(mixed $s):string{return htmlspecialchars(is_scalar($s)?(string)$s:'',ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>ACTS Public Spot Filter Check</title><link rel="stylesheet" href="status.css"></head>
<body><main><p class="badge">LIVE OFF · PUBLIC EXCHANGE FILTERS ONLY</p><h1>CoinDCX spot filter preview</h1>
<p>Check a hypothetical spot limit order against public exchange pair metadata. Only a credential-free GET is sent; no order, funds, or strategy is authorized. Missing or incompatible metadata is unverified. No automatic rounding.</p>
<form method="post"><input type="hidden" name="csrf" value="<?=market_check_html($_SESSION['acts_csrf'])?>">
<label>Exchange-specific INR/USDT pair <input name="pair" maxlength="48" placeholder="I-BTC_INR" required value="<?=market_check_html($_POST['pair']??'')?>"></label>
<label>Hypothetical quantity <input name="quantity" inputmode="decimal" maxlength="25" required value="<?=market_check_html($_POST['quantity']??'')?>"></label>
<label>Hypothetical limit price <input name="price" inputmode="decimal" maxlength="25" required value="<?=market_check_html($_POST['price']??'')?>"></label>
<button type="submit">Check public exchange filters</button></form>
<?php if($result!==null): ?><section><h2>Result</h2><p role="status"><?=market_check_html($result['reason'])?> · No execution</p><dl>
<?php foreach($result['filters'] as $key=>$v): ?><dt><?=market_check_html($key)?></dt><dd><?=market_check_html($v)?></dd><?php endforeach; ?></dl></section><?php endif; ?>
<p>Market availability, account balances, risk rules and provider reconciliation require separate review. <a href="live-order-preview.php">Offline risk preview</a> · <a href="live-trading.php">Readiness</a></p></main></body></html>
