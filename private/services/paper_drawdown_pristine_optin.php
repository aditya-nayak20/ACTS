<?php
declare(strict_types=1);
require_once __DIR__.'/../models/paper_drawdown_pristine_optin.php';
require_once __DIR__.'/../models/paper_drawdown_optin.php';
require_once __DIR__.'/paper_funded_equity.php';

function acts_drawdown_pristine_optin_digest(int $owner,string $quote,int $at,string $boot,int $cap): ?string
{
    if ($owner<1||!in_array($quote,['INR','USDT'],true)||$at<1||$at>intdiv(PHP_INT_MAX-60000,1000)||
        $cap<1||$cap>1000||!acts_drawdown_checkpoint_hash($boot)) { return null; }
    return hash('sha256',json_encode(['paper-drawdown-pristine-readiness-v1',$owner,$quote,$at,$boot,$cap,'EMPTY_NO_PRINCIPAL_NO_PEAK_NO_ENTRY'],JSON_THROW_ON_ERROR));
}
function acts_drawdown_pristine_optin_record(array $r,int $owner,string $quote,int $now): ?array
{
    $at=acts_priced_funding_int($r['created_at']??null,1,$now);
    $cap=acts_priced_funding_int($r['cap_bps']??null,1,1000);
    if ($at===null||$cap===null||acts_priced_funding_int($r['user']??null,1,PHP_INT_MAX)!==$owner||
        acts_priced_funding_int($r['by']??null,1,PHP_INT_MAX)!==$owner||acts_priced_funding_int($r['status']??null,1,1)!==1||
        acts_priced_funding_int($r['modified_at']??null,1,PHP_INT_MAX)!==$at||($r['quote']??null)!==$quote||
        !acts_drawdown_checkpoint_hash($r['bootstrap_sha256']??null)||!acts_drawdown_checkpoint_hash($r['optin_sha256']??null)||
        ($sha=acts_drawdown_pristine_optin_digest($owner,$quote,$at,$r['bootstrap_sha256'],$cap))===null||
        !hash_equals($sha,$r['optin_sha256'])) { return null; }
    return ['created_at'=>$at,'bootstrap_sha256'=>$r['bootstrap_sha256'],'cap_bps'=>$cap,'optin_sha256'=>$sha];
}
function acts_drawdown_pristine_optin_result(string $state,?array $record=null): array
{
    return ['state'=>$state,'record'=>$record,'guard_ready'=>false,'execution_allowed'=>false,'live'=>false];
}

/* Recheck that no activity predates the later explicit opt-in, even if it
 * postdates initial bootstrap. Full sampled proof verification is separate.
 * Caller owns a consistent view/settlement lock. No fabricated checkpoint. */
function acts_drawdown_pristine_optin_current($db,int $owner,string $quote,?array &$verifiedReport=null): array
{
    // Output only: never accept a caller-provided proof or cached report.
    $verifiedReport=null;
    $result=static fn(string $state,?array $record=null):array=>acts_drawdown_pristine_optin_result($state,$record);
    if ($owner<1||!in_array($quote,['INR','USDT'],true)) { return $result('PRISTINE_OPTIN_REVIEW_REQUIRED'); }
    $row=PaperDrawdownPristineOptin($db,$owner,$quote);
    if ($row===null) { return $result('PRISTINE_OPTIN_NOT_RECORDED'); }
    if (PaperDrawdownOptin($db,$owner,$quote)!==null) { return $result('PRISTINE_OPTIN_REVIEW_REQUIRED'); }
    $now=(int)mysqli_fetch_row(mysqli_query($db,'SELECT UNIX_TIMESTAMP()'))[0];
    $r=acts_drawdown_pristine_optin_record($row,$owner,$quote,$now);
    $boot=acts_drawdown_bootstrap_current($db,$owner,$quote);
    if ($r===null||$boot['state']!=='PRISTINE_BOOTSTRAP_AUTHORIZED'||
        $boot['record']['approval_sha256']!==$r['bootstrap_sha256']||$boot['record']['approved_at']>$r['created_at']) {
        return $result('PRISTINE_OPTIN_REVIEW_REQUIRED');
    }
    $at=$r['created_at'];$minBucket=intdiv($at*1000,60000)*60000;
    foreach (['app_priced_wallet','app_priced_fill','app_priced_order'] as $table) {
        $found=mysqli_fetch_row(mysqli_execute_query($db,"SELECT EXISTS(SELECT 1 FROM $table WHERE user=? AND SUBSTRING_INDEX(pair,'_',-1)=? AND created_at<?)",[$owner,$quote,$at]));
        if ((int)($found[0]??1)!==0) { return $result('PRISTINE_OPTIN_REVIEW_REQUIRED'); }
    }
    $found=mysqli_fetch_row(mysqli_execute_query($db,'SELECT EXISTS(SELECT 1 FROM app_priced_wallet_funding
        WHERE user=? AND quote=? AND (created_at<? OR wallet_created_at<?))',[$owner,$quote,$at,$at]));
    if ((int)($found[0]??1)!==0) { return $result('PRISTINE_OPTIN_REVIEW_REQUIRED'); }
    foreach (['app_paper_equity_snapshot','app_paper_equity_evidence','app_paper_drawdown_checkpoint'] as $table) {
        $bucketColumn=$table==='app_paper_drawdown_checkpoint'?'last_bucket_ms':'bucket_ms';
        $found=mysqli_fetch_row(mysqli_execute_query($db,"SELECT EXISTS(SELECT 1 FROM $table WHERE user=? AND quote=? AND (created_at<? OR $bucketColumn<?))",[$owner,$quote,$at,$minBucket]));
        if ((int)($found[0]??1)!==0) { return $result('PRISTINE_OPTIN_REVIEW_REQUIRED'); }
    }
    $report=acts_funded_equity_report($db,$owner,$quote);
    if ($report['state']==='PRISTINE_SCOPE_UNFUNDED'&&$report['baseline_state']==='AUTHORIZED_PRISTINE_UNFUNDED') {
        $verifiedReport=$report;return $result('PRISTINE_OPTIN_EMPTY_MONITOR_ONLY',$r);
    }
    if ($report['state']==='BASELINE_REQUIRED'&&$report['baseline_state']==='AUTHORIZED_BASELINE_AWAITING_SAMPLES') {
        return $result('PRISTINE_OPTIN_AWAITING_VERIFIED_SAMPLE',$r);
    }
    if ($report['state']==='RECORDED_SAMPLES_VERIFIED'&&$report['baseline_state']==='AUTHORIZED_PRISTINE_BASELINE_SAMPLED_ONLY') {
        $verifiedReport=$report;return $result('PRISTINE_OPTIN_SAMPLED_MONITOR_ONLY',$r);
    }
    return $result('PRISTINE_OPTIN_REVIEW_REQUIRED');
}

function acts_drawdown_pristine_optin_authorize($db,array $session,string $quote,bool $confirmed): array
{
    $result=static fn(string $state,?array $record=null):array=>acts_drawdown_pristine_optin_result($state,$record);
    $owner=$session['acts_user_id']??null;
    if (!$confirmed||!is_int($owner)||$owner<1||!in_array($quote,['INR','USDT'],true)||!acts_can($db,$session,'strategy.enable')) { return $result('DENIED'); }
    mysqli_query($db,'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    mysqli_begin_transaction($db);
    try {
        $control=mysqli_fetch_assoc(mysqli_query($db,"SELECT status FROM app_risk_control WHERE user=0 AND control_key='paper_entries' FOR UPDATE"));
        if ((int)($control['status']??-1)!==0||!acts_paper_lock_identity($db,$owner)||!acts_can($db,$session,'strategy.enable')) {
            mysqli_rollback($db);return $result('PAPER_PAUSE_REQUIRED_OR_DENIED');
        }
        $prior=acts_drawdown_pristine_optin_current($db,$owner,$quote);
        if ($prior['state']!=='PRISTINE_OPTIN_NOT_RECORDED') { mysqli_rollback($db);return $prior; }
        $boot=acts_drawdown_bootstrap_current($db,$owner,$quote);
        $rules=acts_paper_rule_current($db,$owner,$quote);
        $cap=acts_priced_funding_int($rules['max_drawdown_bps']??null,1,1000);
        if (PaperDrawdownOptin($db,$owner,$quote)!==null||$boot['state']!=='PRISTINE_BOOTSTRAP_AUTHORIZED'||
            acts_funded_equity_empty_scope($db,$owner,$quote)!=='PRISTINE_SCOPE_UNFUNDED'||
            $cap===null||acts_priced_funding_current($db,$owner,$quote)===null||acts_account_paper_risk($db,$owner,$quote)===null) {
            mysqli_rollback($db);return $result('PRISTINE_OPTIN_EVIDENCE_REVIEW_REQUIRED');
        }
        $at=(int)mysqli_fetch_row(mysqli_query($db,'SELECT UNIX_TIMESTAMP()'))[0];
        $sha=acts_drawdown_pristine_optin_digest($owner,$quote,$at,$boot['record']['approval_sha256'],$cap);
        $v=['created_at'=>$at,'bootstrap_sha256'=>$boot['record']['approval_sha256'],'cap_bps'=>$cap,'optin_sha256'=>$sha];
        if ($sha===null||!PaperDrawdownPristineOptinNew($db,$owner,$quote,$v)) {
            mysqli_rollback($db);return $result('PRISTINE_OPTIN_EVIDENCE_REVIEW_REQUIRED');
        }
        mysqli_commit($db);return $result('PRISTINE_OPTIN_EMPTY_MONITOR_ONLY',$v);
    } catch(Throwable $e) { mysqli_rollback($db);return $result('PRISTINE_OPTIN_EVIDENCE_REVIEW_REQUIRED'); }
}
