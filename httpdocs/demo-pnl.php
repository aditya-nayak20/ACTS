<?php
declare(strict_types=1);
require __DIR__.'/../private/services/local_session.php';
require __DIR__.'/../private/services/demo_pnl.php';
acts_local_session();
if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET'){header('Allow: GET');http_response_code(405);exit('Read only.');}
if(!isset($_SESSION['acts_user_id'])){http_response_code(401);exit('Sign in first.');}
try{
    $db=acts_app_db();$reports=[];
    foreach(['binance_testnet','bybit_demo'] as $provider){
        $reports[$provider]=acts_demo_pnl_report($db,$_SESSION,$provider);
        if($reports[$provider]===null){http_response_code(403);exit('Admin access required.');}
    }
    mysqli_close($db);
}catch(Throwable $e){http_response_code(503);exit('Demo profit/loss report unavailable.');}
function pnl_html(mixed $v):string{return htmlspecialchars(is_scalar($v)?(string)$v:'—',ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>ACTS Virtual Profit/Loss</title><link rel="stylesheet" href="status.css"><link rel="stylesheet" href="market-chart.css"></head>
<body><main class="market-chart"><p class="badge">VIRTUAL FUNDS ONLY · LIVE OFF</p><h1>Demo realized profit/loss</h1>
<p>Separate exchange/account groups, using only ACTS's terminal matched fills and weighted-average cost (8 decimal units; partial disposal allocation rounded down with remainder retained). These are historical virtual ledger results, not actual current wallet balances or unrealized P&amp;L. Transfers, existing exchange holdings, resets, external trades and other-asset fee conversions are not reconciled.</p>
<p>Any incomplete order evidence, untracked opening holdings or unvalued fees suppress that pair's result. No orders are sent.</p>
<?php foreach($reports as $provider=>$r): ?><section><h2><?=pnl_html($provider)?></h2><p><?=pnl_html($r['state'])?></p>
<div class="table-scroll"><table><thead><tr><th>Account group</th><th>Pair</th><th>Evidence state</th><th>Realized P/L (USDT)</th><th>Open ACTS quantity</th><th>Open ACTS cost (USDT)</th><th>Fees by asset</th></tr></thead><tbody>
<?php foreach($r['groups'] as $p): ?><tr><td><?=pnl_html($p['account_group'])?></td><td><?=pnl_html($p['symbol'])?></td><td><?=pnl_html($p['state'])?> <?=pnl_html($p['reason'])?></td>
<td><?=pnl_html($p['realized_pnl'])?></td><td><?=pnl_html($p['open_quantity'])?></td><td><?=pnl_html($p['open_cost'])?></td><td><?=pnl_html(isset($p['fees'])?json_encode($p['fees'],JSON_THROW_ON_ERROR):null)?></td></tr><?php endforeach; ?>
</tbody></table></div></section><?php endforeach; ?>
<p><a href="demo-exchanges.php">Demo orders and fill evidence</a> · <a href="demo-pairs.php">Demo pair settings</a></p></main></body></html>
