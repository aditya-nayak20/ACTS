<?php
declare(strict_types=1);
require __DIR__.'/../private/config/db.php';
require __DIR__.'/../private/services/local_session.php';
require __DIR__.'/../private/services/paper_drawdown.php';
require_once __DIR__.'/../private/services/paper_drawdown_optin.php';
require_once __DIR__.'/../private/services/paper_drawdown_entry_gate.php';
acts_local_session();
header('Cache-Control: private, no-store');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
if (!isset($_SESSION['acts_user_id'])) { http_response_code(401);exit('Sign in first.'); }
$_SESSION['acts_csrf']??=bin2hex(random_bytes(32));
$method=$_SERVER['REQUEST_METHOD']??'GET';
if (!in_array($method,['GET','POST'],true)) { header('Allow: GET, POST');http_response_code(405);exit('Method not allowed.'); }
$quote=$method==='POST'?($_POST['quote']??null):($_GET['quote']??'INR');
if (!is_string($quote)||!in_array($quote,['INR','USDT'],true)) { http_response_code(400);exit('Invalid quote.'); }
$notice=null;
try {
    $db=acts_app_db();
    try {
        if (!acts_can($db,$_SESSION,'strategy.enable')) { http_response_code(403);exit('Access denied.'); }
        if ($method==='POST') {
            $csrf=$_POST['csrf']??null;
            $action=$_POST['action']??null;
            if (!is_string($csrf)||!hash_equals($_SESSION['acts_csrf'],$csrf)||!in_array($action,['capture','authorize_bootstrap','verify_checkpoint','authorize_optin','authorize_pristine_optin'],true)) {
                http_response_code(403);exit('Request rejected.');
            }
            $_SESSION['acts_drawdown_notice']=$action==='capture'?acts_paper_capture_equity($db,$_SESSION,$quote)['state']:
                ($action==='authorize_bootstrap'?acts_drawdown_bootstrap_authorize($db,$_SESSION,$quote,($_POST['confirm_pristine']??null)==='1')['state']:
                    ($action==='verify_checkpoint'?acts_drawdown_checkpoint_refresh($db,$_SESSION,$quote)['state']:
                        ($action==='authorize_optin'?acts_drawdown_optin_authorize($db,$_SESSION,$quote,($_POST['confirm_optin']??null)==='1')['state']:
                        acts_drawdown_pristine_optin_authorize($db,$_SESSION,$quote,($_POST['confirm_pristine_optin']??null)==='1')['state'])));
            header('Location: paper-drawdown.php?quote='.$quote,true,303);exit;
        }
        $notice=$_SESSION['acts_drawdown_notice']??null;unset($_SESSION['acts_drawdown_notice']);
        mysqli_query($db,'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        mysqli_begin_transaction($db,MYSQLI_TRANS_START_READ_ONLY|MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
        $owner=$_SESSION['acts_user_id'];$rule=acts_paper_rule_current($db,$owner,$quote);
        $rows=PaperEquitySnapshots($db,$owner,$quote);
        $report=acts_paper_sampled_drawdown($rows,$rule['max_drawdown_bps']??0);
        $funded=acts_funded_equity_report($db,$owner,$quote);
        $optin=acts_drawdown_optin_current($db,$owner,$quote);
        $pristineOptin=acts_drawdown_pristine_optin_current($db,$owner,$quote);
        $drawdownGate=acts_drawdown_entry_gate_state($db);
        mysqli_commit($db);
    } finally { mysqli_close($db); }
} catch (Throwable $e) { http_response_code(503);exit('Drawdown evidence unavailable.'); }
$esc=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$amount=static fn(int $v):string=>intdiv($v,100).'.'.str_pad((string)($v%100),2,'0',STR_PAD_LEFT);
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Paper Drawdown · ACTS</title><link rel="stylesheet" href="status.css"></head>
<body><main><p class="badge">PAPER ONLY · LIVE OFF</p><h1>Sampled Paper Equity and Drawdown</h1>
<nav><a href="paper-buy-preflight.php">Read-only BUY Preflight</a> · <a href="paper-dashboard.php">Paper dashboard</a> · <a href="paper-risk-settings.php">Drawdown settings</a></nav>
<p>Recorded local paper equity uses reconciled wallets and last fully closed minute prices for every held pair. No stale-price fallback. Captures are at most one per minute per quote. Optional local background monitoring uses the same checked snapshot service. A new wallet population begins a separate comparable series.</p>
<p>These are sampled historical points, not continuous equity, real account data or a guaranteed maximum drawdown. The recorded samples are historical evidence. Paper BUY guard: <?=$drawdownGate===1?'ON':($drawdownGate===0?'OFF (monitoring only)':'REVIEW REQUIRED (BUY blocked)')?>. Risk controls and current verified data are checked independently; this report cannot authorize a trade.</p>
<p><a href="paper-drawdown.php?quote=INR">INR</a> · <a href="paper-drawdown.php?quote=USDT">USDT</a></p>
<form method="post"><input type="hidden" name="csrf" value="<?=$esc($_SESSION['acts_csrf'])?>"><input type="hidden" name="quote" value="<?=$esc($quote)?>"><button type="submit" name="action" value="capture">Capture verified <?=$esc($quote)?> equity</button></form>
<?php if (is_string($notice)): ?><p role="status"><?=$esc($notice)?></p><?php endif; ?>
<h2><?=$esc($quote)?> history</h2><p role="status"><?=$esc($report['state'])?></p>
<?php if ($rows!==[]): ?><p>Latest recorded equity: <?=$amount((int)$rows[0]['equity_minor'])?> <?=$esc($quote)?> · <?=$esc(gmdate('Y-m-d H:i:s',intdiv((int)$rows[0]['bucket_ms'],1000)))?> UTC (historical sample).</p><?php endif; ?>
<dl><dt>Comparable recorded samples</dt><dd><?=$report['samples']?></dd><dt>Latest sampled drawdown (%)</dt><dd><?=$report['current_bps']===null?'Not verified':$amount($report['current_bps'])?></dd>
<dt>Maximum sampled drawdown (%)</dt><dd><?=$report['max_bps']===null?'Not verified':$amount($report['max_bps'])?></dd>
<dt>Monitoring cap (%)</dt><dd><?=$rule===null?'Not verified':$amount($report['limit_bps'])?></dd>
<dt>Latest sample cap reached</dt><dd><?=$report['limit_reached']===null?'Not verified':($report['limit_reached']?'Yes':'No')?></dd></dl>
<?php if ($report['truncated']): ?><p>Only the latest 1,000 comparable samples are included.</p><?php endif; ?>
<h2>Immutable funding evidence (monitoring only)</h2><p><?=$esc($funded['state'])?></p>
<p>Verified samples: <?=$funded['verified_samples']?>. Current recorded principal: <?=$funded['current_principal_minor']===null?'Review required':$amount($funded['current_principal_minor'])?>.
Principal-adjusted sampled peak: <?=$funded['adjusted_sampled_peak_minor']===null?'Not verified':$amount($funded['adjusted_sampled_peak_minor'])?> <?=$esc($quote)?>.
Baseline status: <?=$esc($funded['baseline_state'])?>. Missing earlier evidence or legacy wallets require review; if BUY guard is ON, they cannot create new priced BUY entries.</p>
<?php if ($funded['state']==='PRISTINE_SCOPE_UNFUNDED'&&$funded['baseline_state']==='UNFUNDED_NO_BASELINE'): ?>
<section><h2>Authorize pristine paper baseline (naya, khaali <?=$esc($quote)?> scope)</h2>
<p>Paper entries pause karne ke baad hi authorize karein. Sirf empty account history ka immutable record save hoga. Wallet ya balance create nahi hoga, trading ON nahi hogi, aur purane orders ka baseline nahi banega.</p>
<form method="post"><input type="hidden" name="csrf" value="<?=$esc($_SESSION['acts_csrf'])?>"><input type="hidden" name="quote" value="<?=$esc($quote)?>">
<label><input type="checkbox" name="confirm_pristine" value="1" required> Main naye empty paper scope ka baseline record authorize karta hoon.</label>
<button type="submit" name="action" value="authorize_bootstrap">Authorize pristine baseline</button></form></section>
<?php endif; ?>
<h2>Durable historical audit checkpoint</h2>
<p>Last checkpoint confirmed against this full source replay: <?=$funded['checkpoint_verified_samples']===null?'None / review required':$esc($funded['checkpoint_verified_samples']).' verified samples'?>.
This is not a trading approval or a substitute for current source verification.</p>
<?php if ($funded['state']==='RECORDED_SAMPLES_VERIFIED'&&$funded['baseline_state']==='AUTHORIZED_PRISTINE_BASELINE_SAMPLED_ONLY'): ?>
<form method="post"><input type="hidden" name="csrf" value="<?=$esc($_SESSION['acts_csrf'])?>"><input type="hidden" name="quote" value="<?=$esc($quote)?>">
<button type="submit" name="action" value="verify_checkpoint">Verify and record checkpoint (paper entries paused)</button></form><?php endif; ?>
<h2>Paper drawdown readiness opt-in (monitoring only)</h2>
<p><?=$esc($optin['state'])?>. Yeh record trading ON nahi karta, purane peak ko reset nahi karta aur Live OFF rahega. Legacy/unverified history review required hai.</p>
<?php if ($optin['record']!==null): ?><p>Authorized: <?=$esc(gmdate('Y-m-d H:i:s',$optin['record']['created_at']+19800))?> IST · <?=$esc(gmdate('Y-m-d H:i:s',$optin['record']['created_at']))?> UTC; verified sample count: <?=$esc($optin['record']['verified_samples'])?>; cap at authorization: <?=$amount($optin['record']['cap_bps'])?>% (audit only).</p><?php endif; ?>
<?php if ($pristineOptin['state']==='PRISTINE_OPTIN_NOT_RECORDED'&&$optin['state']==='OPTIN_NOT_RECORDED'&&$funded['state']==='RECORDED_SAMPLES_VERIFIED'&&$funded['baseline_state']==='AUTHORIZED_PRISTINE_BASELINE_SAMPLED_ONLY'&&$funded['checkpoint_verified_samples']===$funded['verified_samples']): ?>
<form method="post"><input type="hidden" name="csrf" value="<?=$esc($_SESSION['acts_csrf'])?>"><input type="hidden" name="quote" value="<?=$esc($quote)?>">
<label><input type="checkbox" name="confirm_optin" value="1" required> Main verified historical checkpoint ka readiness record authorize karta hoon, trading enable nahi.</label>
<button type="submit" name="action" value="authorize_optin">Record paper readiness (entries paused)</button></form><?php endif; ?>
<h2>Pristine pre-entry readiness (paper only)</h2>
<p><?=$esc($pristineOptin['state'])?>. Naye empty scope ke liye separate readiness record; wallet, balance, equity, peak ya order create nahi hota. This declaration does not enable the gate or resume trading.</p>
<?php if ($pristineOptin['record']!==null): ?><p>Authorized: <?=$esc(gmdate('Y-m-d H:i:s',$pristineOptin['record']['created_at']+19800))?> IST · <?=$esc(gmdate('Y-m-d H:i:s',$pristineOptin['record']['created_at']))?> UTC; cap at authorization: <?=$amount($pristineOptin['record']['cap_bps'])?>% (audit only).</p><?php endif; ?>
<?php if ($pristineOptin['state']==='PRISTINE_OPTIN_NOT_RECORDED'&&$optin['state']==='OPTIN_NOT_RECORDED'&&$funded['state']==='PRISTINE_SCOPE_UNFUNDED'&&$funded['baseline_state']==='AUTHORIZED_PRISTINE_UNFUNDED'): ?>
<form method="post"><input type="hidden" name="csrf" value="<?=$esc($_SESSION['acts_csrf'])?>"><input type="hidden" name="quote" value="<?=$esc($quote)?>">
<label><input type="checkbox" name="confirm_pristine_optin" value="1" required> Main khaali paper scope ka pre-entry readiness record authorize karta hoon, trading enable nahi.</label>
<button type="submit" name="action" value="authorize_pristine_optin">Record pristine readiness (entries paused)</button></form><?php endif; ?>
<p>Local scheduled monitoring is separate from trade automation. Check Task Scheduler and the latest recorded timestamp; a failed or late market sync creates no verified sample.</p>
<p>Missing captures or unobserved intraminute lows can hide larger historical declines. A failed capture does not insert a zero value.</p></main></body></html>
