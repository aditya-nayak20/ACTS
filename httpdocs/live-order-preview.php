<?php
declare(strict_types=1);
require __DIR__.'/../private/config/db.php';
require __DIR__.'/../private/services/local_session.php';
require __DIR__.'/../private/services/live_order_preview.php';
acts_local_session();
if(!isset($_SESSION['acts_user_id'])){http_response_code(401);exit('Sign in first.');}
$_SESSION['acts_csrf']??=bin2hex(random_bytes(32));
$result=null;
try {
    $db=acts_app_db();$drafts=acts_live_risk_plan_view($db,$_SESSION);
    if($drafts===null){http_response_code(403);exit('Admin access required.');}
    $method=$_SERVER['REQUEST_METHOD']??'GET';
    if($method==='POST'){
        $token=$_POST['csrf']??null;
        if(!is_string($token)||!hash_equals($_SESSION['acts_csrf'],$token)){http_response_code(403);exit('Request rejected.');}
        $result=acts_live_order_preview($db,$_SESSION,$_POST);
    }elseif($method!=='GET'){header('Allow: GET, POST');http_response_code(405);exit;}
    mysqli_close($db);
}catch(Throwable $e){http_response_code(503);exit('Offline preview unavailable. Live remains OFF.');}
function live_preview_html(mixed $v):string{return htmlspecialchars(is_string($v)?$v:'',ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
$labels=['quantity'=>'Hypothetical order quantity','price'=>'Hypothetical limit price per unit','available_base'=>'Hypothetical available base currency','available_quote'=>'Hypothetical available quote currency','exposure'=>'Hypothetical existing exposure (quote currency)','daily_loss'=>'Hypothetical daily realized loss (quote currency)'];
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>ACTS Offline Live Order Preview</title><link rel="stylesheet" href="status.css"></head>
<body><main><p class="badge">LIVE OFF · OFFLINE HYPOTHETICAL CHECK</p><h1>Live order risk preview</h1>
<p>Use hypothetical values only. This check reads your saved inactive INR/USDT draft, not exchange balances. No API keys, orders, wallet changes, market verification, strategy approval or trade authorization. Even a matching draft is never permission to trade.</p>
<p>Drafts: INR <?=($drafts['INR']===null?'not configured':'saved OFF')?> · USDT <?=($drafts['USDT']===null?'not configured':'saved OFF')?>. <a href="live-risk-settings.php">Edit drafts</a></p>
<form method="post"><input type="hidden" name="csrf" value="<?=live_preview_html($_SESSION['acts_csrf'])?>">
<label>Hypothetical spot symbol <input name="symbol" maxlength="34" required value="<?=live_preview_html($_POST['symbol']??'')?>"></label>
<label>Side <select name="side"><option value="buy">Buy</option><option value="sell" <?=($_POST['side']??null)==='sell'?'selected':''?>>Sell</option></select></label>
<?php foreach($labels as $key=>$label): ?><label><?=live_preview_html($label)?> <input name="<?=live_preview_html($key)?>" inputmode="decimal" maxlength="25" required value="<?=live_preview_html($_POST[$key]??'')?>"></label><?php endforeach; ?>
<button type="submit">Check hypothetical order</button></form>
<?php if($result!==null): ?><section><h2>Preview result</h2>
<p role="status"><?=live_preview_html($result['reason'])?> · <strong>Live OFF / no execution</strong></p>
<?php foreach(['gross_quote'=>'Gross notional','gross_plus_fee_cap'=>'Gross plus maximum fee allowance','max_order_quote'=>'Saved order cap'] as $key=>$label): ?>
<?php if(isset($result[$key])): ?><p><?=live_preview_html($label)?>: <?=live_preview_html($result[$key])?> <?=live_preview_html($result['quote']??'')?></p><?php endif; ?>
<?php endforeach; ?></section><?php endif; ?>
<p><a href="live-trading.php">Readiness checklist</a> · <a href="live-market-check.php">CoinDCX public spot filter preview</a></p></main></body></html>
