<?php
declare(strict_types=1);
require __DIR__.'/../private/config/db.php';
require __DIR__.'/../private/services/local_session.php';
require __DIR__.'/../private/services/paper_buy_preflight.php';
acts_local_session();
header('Cache-Control: private, no-store');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
if (($_SERVER['REQUEST_METHOD']??'GET')!=='GET') { header('Allow: GET');http_response_code(405);exit('Read only.'); }
if (!isset($_SESSION['acts_user_id'])) { http_response_code(401);exit('Sign in first.'); }
$result=null;$choice=$_GET['choice']??'';$lots=$_GET['lots']??'1';$reserved=$_GET['reserved_order']??'';$newReserve=$_GET['reserve_ttl']??'';
if (!is_string($choice)||!is_string($newReserve)||!in_array($newReserve,['','15','60','240'],true)||($newReserve!==''&&$reserved!=='')||!is_string($reserved)||($reserved!==''&&!preg_match('/\A[1-9][0-9]{0,17}\z/',$reserved))||!is_string($lots)||!preg_match('/\A[1-9][0-9]{0,4}\z/',$lots)||(int)$lots>10000) { http_response_code(400);exit('Invalid input.'); }
try {
    $db=acts_app_db();
    try {
        if (!acts_can($db,$_SESSION,'strategy.enable')) { http_response_code(403);exit('Access denied.'); }
        $choices=acts_paper_buy_choices($db,$_SESSION['acts_user_id']);
        if (count($choices)>100) { $choices=[]; }
        $open=PricedOrders($db,['owner'=>$_SESSION['acts_user_id'],'open_only'=>true]);
        $reservedChoices=count($open)>50?[]:array_values(array_filter($open,static fn(array $r):bool=>$r['side']==='buy'));
        if (isset($_GET['preview'])) {
            if (!preg_match('/\A([1-9][0-9]{0,17})\|([A-Z0-9_-]{1,48})\z/',$choice,$m)) { http_response_code(400);exit('Invalid selection.'); }
            $result=acts_paper_buy_preflight($db,$_SESSION,(int)$m[1],$m[2],(int)$lots,null,$reserved===''?null:(int)$reserved,$newReserve===''?null:(int)$newReserve);
        }
    } finally { mysqli_close($db); }
} catch(Throwable $e) { http_response_code(503);exit('Preflight unavailable. No order allowed.'); }
$esc=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$money=static fn(int $v):string=>acts_demo_amount($v);
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Paper BUY Preflight · ACTS</title><link rel="stylesheet" href="status.css"></head>
<body><main><p class="badge">PAPER ONLY · READ ONLY · LIVE OFF</p><h1>Paper BUY Preflight (sirf simulation preview)</h1>
<nav><a href="paper-drawdown.php">Paper Drawdown</a> · <a href="paper-dashboard.php">Paper dashboard</a></nav>
<p>Saved owner pair aur approved strategy select karein. Latest verified closed 1-minute DB candle, existing wallet risk, projected fee aur sampled drawdown dikhenge. Koi order ya wallet create nahi hoga. Yeh trading signal ya authorization nahi hai.</p>
<?php if ($choices===[]): ?><p>No saved owner pair and approved enabled strategy available.</p><?php else: ?>
<form method="get"><label>Saved pair / approved strategy <select name="choice" required>
<?php foreach($choices as $c): $v=$c['strategy_id'].'|'.$c['pair']; ?><option value="<?=$esc($v)?>"<?=$v===$choice?' selected':''?>><?=$esc($c['pair'].' · '.$c['title'])?></option><?php endforeach; ?>
</select></label><label>Hypothetical quantity (lots, 0.0001 asset per lot) <input name="lots" type="number" min="1" max="10000" required value="<?=$esc($lots)?>"></label>
<label>Optional existing reserved BUY (selected pair/strategy must match)
<select name="reserved_order"><option value="">New hypothetical market BUY</option>
<?php foreach($reservedChoices as $o): ?><option value="<?=$esc($o['id'])?>"<?=((string)$o['id']===$reserved)?' selected':''?>><?=$esc($o['pair'].' · Order '.$o['id'].' · Remaining '.$o['remaining_lots'].' lots')?></option><?php endforeach; ?></select></label>
<label>Optional new BUY reservation duration (existing reservation selection must be empty)
<select name="reserve_ttl"><option value="">No new reservation</option>
<?php foreach([15,60,240] as $ttl): ?><option value="<?=$ttl?>"<?=((string)$ttl===$newReserve)?' selected':''?>><?=$ttl?> minutes</option><?php endforeach; ?></select></label>
<button type="submit" name="preview" value="1">Calculate BUY preview</button></form><?php endif; ?>
<?php if ($result!==null): ?><p role="status"><?=$esc($result['state'].' · '.$result['reason'])?> <?=$esc($result['affected_pair']??'')?></p>
<?php if ($result['projection']!==null): $p=$result['projection']; ?><dl>
<dt>Preview type</dt><dd><?=$esc($p['preview_kind'])?> <?=$p['order_id']===null?'':$esc('Order '.$p['order_id'])?></dd>
<dt>Verified closed minute (IST / UTC)</dt><dd><?=$esc(gmdate('Y-m-d H:i:s',intdiv($p['candle_open_ms'],1000)+19800))?> IST · <?=$esc(gmdate('Y-m-d H:i:s',intdiv($p['candle_open_ms'],1000)))?> UTC</dd>
<?php foreach (['current_principal_minor'=>'Current recorded principal','current_equity_minor'=>'Fresh current paper equity','prospective_principal_minor'=>'Hypothetical new wallet principal',
 'notional_minor'=>'Projected buy notional','fee_minor'=>'Projected fictional fee','mark_loss_minor'=>'Fee and rounding mark loss','projected_equity_minor'=>'Projected equity',
 'adjusted_peak_minor'=>'Principal-adjusted sampled high-water peak','pair_exposure_after_minor'=>'Projected pair exposure','pair_exposure_cap_minor'=>'Pair exposure cap',
 'account_exposure_after_minor'=>'Projected account exposure','account_exposure_cap_minor'=>'Account exposure cap','available_cash_minor'=>'Available cash before BUY','reserved_cash_minor'=>'Reserved cash','released_reserved_cash_minor'=>'Reserved cash released for this fill slice'] as $key=>$label): ?>
<dt><?=$esc($label)?></dt><dd><?=$esc($money($p[$key]).' '.$p['quote'])?></dd><?php endforeach; ?>
<dt>Projected sampled drawdown / saved cap (%)</dt><dd><?=$esc($money($p['projected_drawdown_bps']).' / '.$money($p['drawdown_cap_bps']))?></dd>
<dt>Released reserved lots</dt><dd><?=$esc($p['released_reserved_lots'])?></dd>
<?php if ($p['reservation_ttl_minutes']!==null): ?>
<dt>Hypothetical new reservation hold</dt><dd><?=$esc($money($p['new_reservation_hold_minor']).' '.$p['quote'])?></dd>
<dt>Immediate equity after reservation (no fee charged)</dt><dd><?=$esc($money($p['reservation_equity_after_minor']).' '.$p['quote'])?></dd>
<dt>Worst-case later per-lot fill fees</dt><dd><?=$esc($money($p['reserved_worst_case_fee_minor']).' '.$p['quote'])?></dd>
<p>Projected drawdown includes conservative future fill losses, not a fee that was charged now.</p>
<?php endif; ?>
<dt>Drawdown preview</dt><dd><?=$esc($p['drawdown_reason'])?></dd>
<dt>Existing paper risk preview</dt><dd><?=$esc($p['ordinary_risk_reason'].' · '.$p['account_risk_reason'])?></dd>
</dl><?php endif; ?><?php endif; ?><p>Selected reservation preview does not modify its remaining quantity or hold. No settlement price-match is claimed by this standalone preview. All actual paper safety checks remain separate. Live and drawdown enforcement OFF.</p></main></body></html>
