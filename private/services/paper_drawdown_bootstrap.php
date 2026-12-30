<?php
declare(strict_types=1);
require_once __DIR__.'/../models/paper_drawdown_bootstrap.php';
require_once __DIR__.'/priced_funding_setting.php';

/* Approval is an immutable declaration of an EMPTY paper scope checked by the
 * serialized settlement transaction. It is not an opening receipt, a balance,
 * a sampled equity point or trade permission. Policy values are audit-only. */
function acts_drawdown_bootstrap_digest(int $owner,string $quote,int $at,int $opening,int $cap): ?string
{
    $ceiling=acts_priced_funding_ceiling($quote);
    if ($owner<1||$ceiling===null||$at<1||$at>intdiv(PHP_INT_MAX-60000,1000)||$opening<1||$opening>$ceiling||$cap<1||$cap>1000) { return null; }
    return hash('sha256',implode('|',['pristine-paper-drawdown-approval-v1',$owner,$quote,$at,$opening,$cap,'EMPTY_NO_EQUITY_NO_EXECUTION']));
}

function acts_drawdown_bootstrap_record(array $row,int $owner,string $quote,int $now): ?array
{
    $at=acts_priced_funding_int($row['created_at']??null,1,$now);
    $opening=acts_priced_funding_int($row['opening_policy_minor']??null,1,1000000);
    $cap=acts_priced_funding_int($row['drawdown_cap_bps']??null,1,1000);
    if ($at===null||$opening===null||$cap===null||acts_priced_funding_int($row['user']??null,1,PHP_INT_MAX)!==$owner||
        acts_priced_funding_int($row['by']??null,1,PHP_INT_MAX)!==$owner||acts_priced_funding_int($row['status']??null,1,1)!==1||
        ($row['quote']??null)!==$quote||acts_priced_funding_int($row['modified_at']??null,1,PHP_INT_MAX)!==$at||
        ($sha=acts_drawdown_bootstrap_digest($owner,$quote,$at,$opening,$cap))===null||
        !is_string($row['approval_sha256']??null)||!hash_equals($sha,$row['approval_sha256'])) { return null; }
    return ['approved_at'=>$at,'opening_policy_minor'=>$opening,'drawdown_cap_bps'=>$cap,'approval_sha256'=>$sha];
}

/* No historical retrofit. Model record is owner-scoped immutable; caller
 * uses a consistent read or holds the same user/control lock as settlement.
 * Any evidence predating approval invalidates bootstrap classification. */
function acts_drawdown_bootstrap_current($db,int $owner,string $quote): array
{
    $result=static fn(string $state,?array $record=null):array=>['state'=>$state,'record'=>$record,'guard_ready'=>false,'execution_allowed'=>false,'live'=>false];
    if ($owner<1||!in_array($quote,['INR','USDT'],true)) { return $result('BOOTSTRAP_RECORD_REVIEW_REQUIRED'); }
    $row=PaperDrawdownBootstrap($db,$owner,$quote);
    if ($row===null) { return $result('BOOTSTRAP_NOT_AUTHORIZED'); }
    $now=(int)mysqli_fetch_row(mysqli_query($db,'SELECT UNIX_TIMESTAMP()'))[0];
    $record=acts_drawdown_bootstrap_record($row,$owner,$quote,$now);
    if ($record===null) { return $result('BOOTSTRAP_RECORD_REVIEW_REQUIRED'); }
    $at=$record['approved_at'];$minBucket=intdiv($at*1000,60000)*60000;
    foreach (['app_priced_wallet','app_priced_fill','app_priced_order'] as $table) {
        $r=mysqli_fetch_row(mysqli_execute_query($db,"SELECT EXISTS(SELECT 1 FROM $table WHERE user=? AND SUBSTRING_INDEX(pair,'_',-1)=? AND created_at<?)",[$owner,$quote,$at]));
        if ((int)($r[0]??1)!==0) { return $result('PREAPPROVAL_HISTORY_REVIEW_REQUIRED'); }
    }
    $r=mysqli_fetch_row(mysqli_execute_query($db,'SELECT EXISTS(SELECT 1 FROM app_priced_wallet_funding
        WHERE user=? AND quote=? AND (created_at<? OR wallet_created_at<?))',[$owner,$quote,$at,$at]));
    if ((int)($r[0]??1)!==0) { return $result('PREAPPROVAL_HISTORY_REVIEW_REQUIRED'); }
    foreach (['app_paper_equity_snapshot','app_paper_equity_evidence'] as $table) {
        $r=mysqli_fetch_row(mysqli_execute_query($db,"SELECT EXISTS(SELECT 1 FROM $table WHERE user=? AND quote=? AND (created_at<? OR bucket_ms<?))",[$owner,$quote,$at,$minBucket]));
        if ((int)($r[0]??1)!==0) { return $result('PREAPPROVAL_HISTORY_REVIEW_REQUIRED'); }
    }
    if ($quote==='INR') {
        foreach (['app_paper_wallet','app_paper_order','app_paper_ledger'] as $table) {
            $r=mysqli_fetch_row(mysqli_execute_query($db,"SELECT EXISTS(SELECT 1 FROM $table WHERE user=?)",[$owner]));
            if ((int)($r[0]??1)!==0) { return $result('LEGACY_FIXED_SCOPE_REVIEW_REQUIRED'); }
        }
    }
    return $result('PRISTINE_BOOTSTRAP_AUTHORIZED',$record);
}

/* Only a deliberate signed-in owner action may establish a pristine scope.
 * Check empty history AFTER existing paper-entry and owner locks are held.
 * Approval creates only its audit record. No wallet/fill/sample/control change. */
function acts_drawdown_bootstrap_authorize($db,array $session,string $quote,bool $confirmed): array
{
    $result=static fn(string $state):array=>['state'=>$state,'guard_ready'=>false,'execution_allowed'=>false,'live'=>false];
    $owner=$session['acts_user_id']??null;
    if (!$confirmed||!is_int($owner)||$owner<1||!in_array($quote,['INR','USDT'],true)||!acts_can($db,$session,'strategy.enable')) {
        return $result('DENIED');
    }
    mysqli_query($db,'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    mysqli_begin_transaction($db);
    try {
        $control=mysqli_fetch_assoc(mysqli_query($db,"SELECT status FROM app_risk_control WHERE user=0 AND control_key='paper_entries' FOR UPDATE"));
        if ((int)($control['status']??-1)!==0||!acts_paper_lock_identity($db,$owner)||!acts_can($db,$session,'strategy.enable')) {
            mysqli_rollback($db);return $result('PAPER_PAUSE_REQUIRED_OR_DENIED');
        }
        $prior=acts_drawdown_bootstrap_current($db,$owner,$quote);
        if ($prior['state']!=='BOOTSTRAP_NOT_AUTHORIZED') {
            mysqli_rollback($db);return $result($prior['state']==='PRISTINE_BOOTSTRAP_AUTHORIZED'?'ALREADY_AUTHORIZED':$prior['state']);
        }
        if (acts_funded_equity_empty_scope($db,$owner,$quote)!=='PRISTINE_SCOPE_UNFUNDED') {
            mysqli_rollback($db);return $result('EXISTING_HISTORY_REVIEW_REQUIRED');
        }
        $opening=acts_priced_funding_current($db,$owner,$quote);$rules=acts_paper_rule_current($db,$owner,$quote);
        $cap=acts_priced_funding_int($rules['max_drawdown_bps']??null,1,1000);
        $at=(int)mysqli_fetch_row(mysqli_query($db,'SELECT UNIX_TIMESTAMP()'))[0];
        if ($opening===null||$cap===null||acts_account_paper_risk($db,$owner,$quote)===null||
            ($sha=acts_drawdown_bootstrap_digest($owner,$quote,$at,$opening,$cap))===null||
            !PaperDrawdownBootstrapNew($db,$owner,$quote,$at,$opening,$cap,$sha)) {
            mysqli_rollback($db);return $result('BOOTSTRAP_RECORD_REVIEW_REQUIRED');
        }
        mysqli_commit($db);return $result('PRISTINE_BOOTSTRAP_AUTHORIZED');
    } catch(Throwable $e) { mysqli_rollback($db);return $result('BOOTSTRAP_RECORD_REVIEW_REQUIRED'); }
}
