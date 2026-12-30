<?php
declare(strict_types=1);
require_once __DIR__.'/../models/paper_drawdown_optin.php';
require_once __DIR__.'/paper_funded_equity.php';
require_once __DIR__.'/paper_drawdown_pristine_optin.php';

/* One immutable readiness declaration for a verified sampled owner/quote.
 * This is NOT entry permission, a new baseline, a reset, or activation. */
function acts_drawdown_optin_digest(int $owner,string $quote,int $at,string $boot,string $checkpoint,int $count,int $cap): ?string
{
    if ($owner<1||!in_array($quote,['INR','USDT'],true)||$at<1||$count<1||$cap<1||$cap>1000||
        !acts_drawdown_checkpoint_hash($boot)||!acts_drawdown_checkpoint_hash($checkpoint)) { return null; }
    return hash('sha256',json_encode(['paper-drawdown-readiness-only-v1',$owner,$quote,$at,$boot,$checkpoint,$count,$cap],JSON_THROW_ON_ERROR));
}
function acts_drawdown_optin_record(array $r,int $owner,string $quote,int $now): ?array
{
    $at=acts_priced_funding_int($r['created_at']??null,1,$now);
    $n=acts_priced_funding_int($r['verified_samples']??null,1,PHP_INT_MAX);
    $cap=acts_priced_funding_int($r['cap_bps']??null,1,1000);
    if ($at===null||$n===null||$cap===null||acts_priced_funding_int($r['user']??null,1,PHP_INT_MAX)!==$owner||
        acts_priced_funding_int($r['by']??null,1,PHP_INT_MAX)!==$owner||acts_priced_funding_int($r['status']??null,1,1)!==1||
        acts_priced_funding_int($r['modified_at']??null,1,PHP_INT_MAX)!==$at||($r['quote']??null)!==$quote||
        !acts_drawdown_checkpoint_hash($r['bootstrap_sha256']??null)||!acts_drawdown_checkpoint_hash($r['checkpoint_sha256']??null)||
        !acts_drawdown_checkpoint_hash($r['optin_sha256']??null)||
        ($sha=acts_drawdown_optin_digest($owner,$quote,$at,$r['bootstrap_sha256'],$r['checkpoint_sha256'],$n,$cap))===null||
        !hash_equals($sha,$r['optin_sha256'])) { return null; }
    return ['created_at'=>$at,'bootstrap_sha256'=>$r['bootstrap_sha256'],'checkpoint_sha256'=>$r['checkpoint_sha256'],
        'verified_samples'=>$n,'cap_bps'=>$cap,'optin_sha256'=>$sha];
}
function acts_drawdown_optin_result(string $state,?array $record=null): array
{
    return ['state'=>$state,'record'=>$record,'guard_ready'=>false,'execution_allowed'=>false,'live'=>false];
}

/* Caller holds a consistent read or the existing settlement locks. Never
 * trust the opt-in alone: replay all source history including its anchor. */
function acts_drawdown_optin_current($db,int $owner,string $quote,?array &$verifiedReport=null): array
{
    // Output only: never accept a caller-provided proof or cached report.
    $verifiedReport=null;
    if ($owner<1||!in_array($quote,['INR','USDT'],true)) { return acts_drawdown_optin_result('OPTIN_REVIEW_REQUIRED'); }
    $row=PaperDrawdownOptin($db,$owner,$quote);
    if ($row===null) { return acts_drawdown_optin_result('OPTIN_NOT_RECORDED'); }
    if (PaperDrawdownPristineOptin($db,$owner,$quote)!==null) { return acts_drawdown_optin_result('OPTIN_REVIEW_REQUIRED'); }
    $now=(int)mysqli_fetch_row(mysqli_query($db,'SELECT UNIX_TIMESTAMP()'))[0];
    $r=acts_drawdown_optin_record($row,$owner,$quote,$now);
    if ($r===null) { return acts_drawdown_optin_result('OPTIN_REVIEW_REQUIRED'); }
    $trace=[];$report=acts_funded_equity_report($db,$owner,$quote,$trace);
    if ($report['state']!=='RECORDED_SAMPLES_VERIFIED'||$report['baseline_state']!=='AUTHORIZED_PRISTINE_BASELINE_SAMPLED_ONLY'||
        $trace===[]||$trace['bootstrap_sha256']!==$r['bootstrap_sha256']) { return acts_drawdown_optin_result('OPTIN_REVIEW_REQUIRED'); }
    $history=acts_drawdown_checkpoint_history($db,$owner,$quote,$r['bootstrap_sha256']);
    $anchor=$history['anchors'][$r['verified_samples']]??null;
    if ($anchor===null||$anchor['created_at']>$r['created_at']||$anchor['checkpoint_sha256']!==$r['checkpoint_sha256']) {
        return acts_drawdown_optin_result('OPTIN_REVIEW_REQUIRED');
    }
    $verifiedReport=$report;return acts_drawdown_optin_result('OPTIN_RECORDED_MONITOR_ONLY',$r);
}

/* Deliberate signed-in owner's paused-paper action. No historical retrofit;
 * no empty, legacy, partially checkpointed or corrupt scope is authorized. */
function acts_drawdown_optin_authorize($db,array $session,string $quote,bool $confirmed): array
{
    $owner=$session['acts_user_id']??null;
    if (!$confirmed||!is_int($owner)||$owner<1||!in_array($quote,['INR','USDT'],true)||!acts_can($db,$session,'strategy.enable')) {
        return acts_drawdown_optin_result('DENIED');
    }
    mysqli_query($db,'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    mysqli_begin_transaction($db);
    try {
        $control=mysqli_fetch_assoc(mysqli_query($db,"SELECT status FROM app_risk_control WHERE user=0 AND control_key='paper_entries' FOR UPDATE"));
        if ((int)($control['status']??-1)!==0||!acts_paper_lock_identity($db,$owner)||!acts_can($db,$session,'strategy.enable')) {
            mysqli_rollback($db);return acts_drawdown_optin_result('PAPER_PAUSE_REQUIRED_OR_DENIED');
        }
        if (PaperDrawdownPristineOptin($db,$owner,$quote)!==null) { mysqli_rollback($db);return acts_drawdown_optin_result('PRISTINE_OPTIN_ALREADY_EXISTS_REVIEW'); }
        $prior=acts_drawdown_optin_current($db,$owner,$quote);
        if ($prior['state']!=='OPTIN_NOT_RECORDED') { mysqli_rollback($db);return $prior; }
        $trace=[];$report=acts_funded_equity_report($db,$owner,$quote,$trace);
        $checkpoint=$trace['latest_checkpoint']??null;
        $rules=acts_paper_rule_current($db,$owner,$quote);
        $cap=acts_priced_funding_int($rules['max_drawdown_bps']??null,1,1000);
        if ($report['state']!=='RECORDED_SAMPLES_VERIFIED'||$report['baseline_state']!=='AUTHORIZED_PRISTINE_BASELINE_SAMPLED_ONLY'||
            $checkpoint===null||$checkpoint['verified_samples']!==$trace['verified_samples']||$cap===null||
            acts_account_paper_risk($db,$owner,$quote)===null) {
            mysqli_rollback($db);return acts_drawdown_optin_result('OPTIN_EVIDENCE_REVIEW_REQUIRED');
        }
        $at=(int)mysqli_fetch_row(mysqli_query($db,'SELECT UNIX_TIMESTAMP()'))[0];
        $sha=acts_drawdown_optin_digest($owner,$quote,$at,$trace['bootstrap_sha256'],$checkpoint['checkpoint_sha256'],$checkpoint['verified_samples'],$cap);
        $v=['created_at'=>$at,'bootstrap_sha256'=>$trace['bootstrap_sha256'],'checkpoint_sha256'=>$checkpoint['checkpoint_sha256'],
            'verified_samples'=>$checkpoint['verified_samples'],'cap_bps'=>$cap,'optin_sha256'=>$sha];
        if ($sha===null||!PaperDrawdownOptinNew($db,$owner,$quote,$v)) {
            mysqli_rollback($db);return acts_drawdown_optin_result('OPTIN_EVIDENCE_REVIEW_REQUIRED');
        }
        mysqli_commit($db);return acts_drawdown_optin_result('OPTIN_RECORDED_MONITOR_ONLY',$v);
    } catch(Throwable $e) { mysqli_rollback($db);return acts_drawdown_optin_result('OPTIN_EVIDENCE_REVIEW_REQUIRED'); }
}
