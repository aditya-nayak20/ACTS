<?php
declare(strict_types=1);
require __DIR__.'/../private/config/db.php';
require __DIR__.'/../private/services/local_session.php';
require __DIR__.'/../private/services/live_risk_plan.php';
acts_local_session();
if(!isset($_SESSION['acts_user_id'])){http_response_code(401);exit('Sign in first.');}
$_SESSION['acts_csrf']??=bin2hex(random_bytes(32));
try{
    $db=acts_app_db();$drafts=acts_live_risk_plan_view($db,$_SESSION);
    if($drafts===null){http_response_code(403);exit('Admin access required.');}
    $method=$_SERVER['REQUEST_METHOD']??'GET';
    if($method==='POST'){
        $csrf=$_POST['csrf']??null;$quote=$_POST['quote']??null;$confirm=$_POST['confirmation']??null;
        if(!is_string($csrf)||!hash_equals($_SESSION['acts_csrf'],$csrf)){http_response_code(403);exit('Request rejected.');}
        if(!is_string($quote)||!is_string($confirm)||!acts_live_risk_plan_save($db,$_SESSION,$quote,$_POST,$confirm)){http_response_code(409);exit('No draft saved. Check limits and confirmation.');}
        header('Location: live-risk-settings.php',true,303);exit;
    }
    if($method!=='GET'){header('Allow: GET, POST');http_response_code(405);exit;}
    mysqli_close($db);
}catch(Throwable $e){http_response_code(503);exit('Live risk drafts unavailable. Live remains OFF.');}
function live_risk_html(mixed $v):string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
$labels=['max_order_minor'=>'Maximum order notional','max_exposure_minor'=>'Maximum total exposure','max_daily_loss_minor'=>'Maximum daily loss','max_fee_minor'=>'Maximum fee allowance per order','stop_loss_bps'=>'Stop loss (%)','take_profit_bps'=>'Take profit (%)'];
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>ACTS Live Risk Drafts</title><link rel="stylesheet" href="status.css"></head>
<body><main><p class="badge">LIVE OFF · CONFIGURATION DRAFT ONLY</p><h1>Live risk settings</h1>
<p>These settings are separate from paper/demo wallets. No amounts are preselected, and no drafted limit is active. Save only the limits you intend to review later. Saving cannot activate real trading and does not place or cancel orders.</p>
<?php foreach($drafts as $quote=>$r): ?><section><h2><?=live_risk_html($quote)?> · <?=($r===null?'Not configured':'Draft saved (OFF)')?></h2>
<form method="post"><input type="hidden" name="csrf" value="<?=live_risk_html($_SESSION['acts_csrf'])?>"><input type="hidden" name="quote" value="<?=live_risk_html($quote)?>">
<?php foreach($labels as $k=>$label): ?><label><?=live_risk_html($label)?> <input type="number" step="0.01" min="0.01" required name="<?=live_risk_html($k)?>" value="<?=($r===null?'':live_risk_html(sprintf('%d.%02d',intdiv($r[$k],100),$r[$k]%100)))?>"></label><?php endforeach; ?>
<label>Type SAVE OFF DRAFT <input name="confirmation" autocomplete="off" required></label><button type="submit">Save inactive draft</button></form></section><?php endforeach; ?>
<p>Real order transport, actual exchange balances, risk enforcement and the paper pilot still require separate verification. <a href="live-trading.php">Readiness checklist</a> · <a href="live-order-preview.php">Offline order preview</a></p></main></body></html>
