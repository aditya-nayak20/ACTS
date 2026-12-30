<?php
declare(strict_types=1);
require_once __DIR__.'/paper_buy_preflight.php';
require_once __DIR__.'/paper_drawdown_optin.php';

/* System-wide, DB-backed extension of existing paper risk. Default OFF;
 * missing or malformed control is not equivalent to OFF. Call under existing
 * paper control lock for settlement. Activation is one-way in the app. */
function acts_drawdown_entry_gate_state($db,bool $lock=false): ?int
{
    $row=mysqli_fetch_assoc(mysqli_query($db,"SELECT status,user,`by` FROM app_risk_control
        WHERE control_key='paper_drawdown_buy_gate'".($lock?' FOR UPDATE':'')));
    if ($row===null||acts_priced_funding_int($row['user'],0,0)!==0) { return null; }
    $status=acts_priced_funding_int($row['status'],0,1);
    $actor=acts_priced_funding_int($row['by'],0,PHP_INT_MAX);
    return $status!==null&&$actor!==null&&(($status===0&&$actor===0)||($status===1&&$actor>0))?$status:null;
}

/* Admin intentionally enables additional BUY-only checks for all local
 * priced-paper owners. This does not resume trading or bypass owner consent.
 * The one-way control retains actor/time; emergency paper pause is separate. */
function acts_drawdown_entry_gate_enable($db,array $session,string $confirmation): bool
{
    if ($confirmation!=='ENABLE PAPER DRAWDOWN GATE'||!acts_can($db,$session,'risk.control')) { return false; }
    $owner=$session['acts_user_id'];
    mysqli_begin_transaction($db);
    try {
        $paper=mysqli_fetch_assoc(mysqli_query($db,"SELECT status FROM app_risk_control WHERE user=0 AND control_key='paper_entries' FOR UPDATE"));
        if ((int)($paper['status']??-1)!==0||acts_drawdown_entry_gate_state($db,true)!==0||
            !acts_paper_lock_identity($db,$owner)||!acts_can($db,$session,'risk.control')) {
            mysqli_rollback($db);return false;
        }
        mysqli_execute_query($db,"UPDATE app_risk_control rc JOIN app_user u ON u.id=? AND u.user=u.id AND u.role='admin' AND u.status=1
            SET rc.status=1,rc.`by`=u.id,rc.modified=UTC_TIMESTAMP(),rc.modified_at=UNIX_TIMESTAMP()
            WHERE rc.user=0 AND rc.control_key='paper_drawdown_buy_gate' AND rc.status=0 AND rc.`by`=0",[$owner]);
        if (mysqli_affected_rows($db)!==1) { mysqli_rollback($db);return false; }
        mysqli_commit($db);return true;
    } catch(Throwable $e) { mysqli_rollback($db);return false; }
}

/* Admission validates either exact original readiness receipt, never a
 * fallback to unenrolled or legacy history. Called under settlement locks.
 * The consent record is not a trade authorization by itself. */
function acts_drawdown_entry_admission($db,int $owner,string $quote): ?string
{
    $pristine=acts_drawdown_pristine_optin_current($db,$owner,$quote);
    if (in_array($pristine['state'],['PRISTINE_OPTIN_EMPTY_MONITOR_ONLY','PRISTINE_OPTIN_SAMPLED_MONITOR_ONLY'],true)) { return null; }
    if ($pristine['state']!=='PRISTINE_OPTIN_NOT_RECORDED') { return 'DRAWDOWN_'.$pristine['state']; }
    $sampled=acts_drawdown_optin_current($db,$owner,$quote);
    return $sampled['state']==='OPTIN_RECORDED_MONITOR_ONLY'?null:'DRAWDOWN_'.$sampled['state'];
}
function acts_drawdown_entry_clock_matches(int $now,?int $fixtureNow): bool
{
    $current=$fixtureNow??(int)floor(microtime(true)*1000);
    return $current>=$now&&intdiv($current,60000)===intdiv($now,60000);
}

/* Shared actual BUY guard, before wallet creation/hold/fill mutation.
 * Requires one exact current-minute sample, except explicitly pristine
 * first activity. That anchors an observed peak rather than letting a
 * previous-minute sample omit the current candidate's higher mark. */
function acts_drawdown_entry_check_locked($db,array $session,int $strategy,string $pair,int $lots,int $now,
    int $candle,int $close,?int $orderId,bool $reserve,int $ttl,?array $auto,?int $fixtureNow): ?string
{
    try {
        $gate=acts_drawdown_entry_gate_state($db,true);
        if ($gate===0) { return null; }
        if ($gate!==1) { return 'DRAWDOWN_CONTROL_UNVERIFIED'; }
        $owner=$session['acts_user_id'];$policy=acts_priced_market_policy($pair);
        if ($policy===null) { return 'DRAWDOWN_SCOPE_UNVERIFIED'; }
        $quote=$policy['quote'];
        $admit=acts_drawdown_entry_admission($db,$owner,$quote);
        if ($admit!==null) { return $admit; }
        $r=acts_paper_buy_preflight_locked($db,$session,$strategy,$pair,$lots,$now,$orderId,$candle,$close,
            $reserve?$ttl:null,$auto===null?null:['id'=>$auto['id'],'rule'=>$auto['rule']],true);
        $p=$r['projection'];
        if ($r['state']!=='BUY_PREFLIGHT_MONITOR_ONLY'||$p===null||!$p['settlement_price_matched']) { return 'DRAWDOWN_'.$r['reason']; }
        if ($p['ordinary_risk_reason']!=='PAPER_CHECKS_PASSED') { return $p['ordinary_risk_reason']; }
        if ($p['account_risk_reason']!=='ACCOUNT_LIMITS_BELOW_CAP') { return $p['account_risk_reason']; }
        if ($p['projected_drawdown_bps']>=$p['drawdown_cap_bps']) { return 'DRAWDOWN_LIMIT_REACHED'; }
        return acts_drawdown_entry_clock_matches($now,$fixtureNow)?null:'DRAWDOWN_CANDLE_WINDOW_CHANGED';
    } catch(Throwable $e) { return 'DRAWDOWN_CHECK_UNAVAILABLE'; }
}
