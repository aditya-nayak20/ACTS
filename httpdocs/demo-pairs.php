<?php
declare(strict_types=1);
require __DIR__.'/../private/services/demo_auto.php';
require __DIR__.'/../private/services/local_session.php';
acts_local_session();
if (!isset($_SESSION['acts_user_id'])) { http_response_code(401); exit('Sign in first.'); }
$_SESSION['acts_csrf']??=bin2hex(random_bytes(32));
try {
    $db=acts_app_db();
    if (!acts_can($db,$_SESSION,'admin.status.view')||!acts_can($db,$_SESSION,'risk.control')||!acts_can($db,$_SESSION,'strategy.enable')) { http_response_code(403);exit('Admin access required.'); }
    $method=$_SERVER['REQUEST_METHOD']??'GET';
    if ($method==='POST') {
        $csrf=$_POST['csrf']??null;$action=$_POST['action']??null;
        if (!is_string($csrf)||!hash_equals($_SESSION['acts_csrf'],$csrf)) { http_response_code(403);exit('Request rejected.'); }
        if ($action==='save') {
            $f=['provider'=>$_POST['provider']??null,'symbol'=>$_POST['symbol']??null,
                'strategy_id'=>filter_var($_POST['strategy_id']??null,FILTER_VALIDATE_INT),
                'quantity'=>$_POST['quantity']??null,'max_daily_attempts'=>filter_var($_POST['max_daily_attempts']??null,FILTER_VALIDATE_INT)];
            $ok=acts_demo_auto_control($db,$_SESSION,'save',$f);
        } elseif (in_array($action,['on','off'],true)) {
            $id=filter_var($_POST['plan_id']??null,FILTER_VALIDATE_INT);$confirm=$_POST['confirmation']??'';
            $ok=is_int($id)&&$id>0&&is_string($confirm)&&acts_demo_auto_control($db,$_SESSION,$action,[],$id,$confirm);
        } else { http_response_code(400);exit('Unknown action.'); }
        if (!$ok) { http_response_code(409);exit('No change saved. Check approval, pair, quantity, confirmation or an active worker; refresh and retry.'); }
        header('Location: demo-pairs.php',true,303);exit;
    }
    if ($method!=='GET') { header('Allow: GET, POST');http_response_code(405);exit; }
    $owner=$_SESSION['acts_user_id'];$plans=DemoAutoPlans($db,$owner);
    $choices=array_filter(Strategies($db,['recent'=>true]),static fn(array $s):bool=>acts_demo_auto_version($db,$_SESSION,(int)$s['id'])!==null);
    mysqli_close($db);
} catch(Throwable $e) { http_response_code(503);exit('Demo pair settings unavailable.'); }
function demo_pair_html(mixed $v):string { return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>ACTS Demo Pair Settings</title><link rel="stylesheet" href="status.css"><link rel="stylesheet" href="market-chart.css"></head>
<body><main class="market-chart"><p class="badge">VIRTUAL FUNDS ONLY · LIVE OFF</p><h1>Demo pair settings</h1>
<p>Choose any supported USDT spot symbol for either sandbox. Each pair and its strategy, quantity, daily attempt limit and ON/OFF status are stored in the database. Saving new or changed settings always sets the pair OFF. ON does not send an order or register a worker. Actual API credentials, local worker and all risk gates are still required.</p>
<p>OFF stops new automatic requests from this plan after the change succeeds. It does not cancel existing exchange orders; review their status separately.</p>
<?php if (!$choices): ?><p>No approved and enabled USDT strategy available. <a href="strategies.php">Configure strategy first</a>.</p><?php endif; ?>
<form method="post"><input type="hidden" name="csrf" value="<?=demo_pair_html($_SESSION['acts_csrf'])?>">
<label>Demo exchange <select name="provider"><option value="binance_testnet">Binance Spot Testnet</option><option value="bybit_demo">Bybit Demo Spot</option></select></label>
<label>Pair symbol <input name="symbol" required maxlength="28" placeholder="BTCUSDT" pattern="[A-Z0-9]{2,24}USDT"></label>
<label>Approved strategy <select name="strategy_id" required><option value="">Select</option><?php foreach($choices as $s): ?><option value="<?=(int)$s['id']?>"><?=demo_pair_html($s['title'])?> v<?=(int)$s['version']?></option><?php endforeach; ?></select></label>
<label>Virtual quantity <input name="quantity" required maxlength="25" inputmode="decimal"></label>
<label>Max daily order attempts (shared provider count) <input name="max_daily_attempts" type="number" min="1" max="5" required></label>
<button name="action" value="save" <?=!$choices?'disabled':''?>>Save pair OFF</button></form>
<h2>Saved pairs</h2>
<?php if (!$plans): ?><p>No pairs saved.</p><?php endif; ?>
<div class="table-scroll"><table><thead><tr><th>Exchange</th><th>Pair</th><th>Strategy</th><th>Quantity</th><th>Daily max</th><th>State</th><th>Change</th></tr></thead><tbody>
<?php foreach($plans as $p): ?><tr><?php foreach(['provider','symbol','strategy_id','quantity','max_daily_attempts'] as $key): ?><td><?=demo_pair_html($p[$key])?></td><?php endforeach; ?>
<td><?=((int)$p['status']===1?'ON':'OFF')?></td><td><form method="post"><input type="hidden" name="csrf" value="<?=demo_pair_html($_SESSION['acts_csrf'])?>"><input type="hidden" name="plan_id" value="<?=(int)$p['id']?>">
<?php if ((int)$p['status']===1): ?><button name="action" value="off">Turn OFF</button><?php else: ?><label>Type ENABLE DEMO AUTO <input name="confirmation" required autocomplete="off"></label><button name="action" value="on">Turn ON</button><?php endif; ?></form></td></tr><?php endforeach; ?>
</tbody></table></div><p><a href="demo-exchanges.php">Demo exchange history</a> · <a href="demo-chart.php">Candlestick chart</a> · <a href="risk.php">Emergency Stop</a></p></main></body></html>
