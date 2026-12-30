<?php
declare(strict_types=1);
require_once __DIR__.'/../models/paper_drawdown_checkpoint.php';

/* Durable audit anchor only. Never a trading authorization, never a
 * substitute for replaying source candles and fills. Explicit application
 * consistency digest, not a signature against a privileged database editor. */
function acts_drawdown_checkpoint_hash(mixed $v): bool
{
    return is_string($v)&&preg_match('/\A[a-f0-9]{64}\z/',$v)===1;
}
function acts_drawdown_checkpoint_digest(int $owner,string $quote,int $at,int $n,int $bucket,int $gain,
    string $bootstrap,string $proof,string $previous): ?string
{
    if ($owner<1||!in_array($quote,['INR','USDT'],true)||$at<1||$n<1||$bucket<1000000000000||$bucket%60000!==0||
        $gain<0||$gain>1000000000000||!acts_drawdown_checkpoint_hash($bootstrap)||!acts_drawdown_checkpoint_hash($proof)||
        !acts_drawdown_checkpoint_hash($previous)) { return null; }
    return hash('sha256',json_encode(['paper-drawdown-checkpoint-v1',$owner,$quote,$at,$n,$bucket,$gain,$bootstrap,$proof,$previous],JSON_THROW_ON_ERROR));
}
function acts_drawdown_checkpoint_record(array $r,int $owner,string $quote,string $bootstrap,int $now): ?array
{
    $at=acts_priced_funding_int($r['created_at']??null,1,$now);
    $n=acts_priced_funding_int($r['verified_samples']??null,1,PHP_INT_MAX);
    $bucket=acts_priced_funding_int($r['last_bucket_ms']??null,1000000000000,PHP_INT_MAX);
    $gain=acts_priced_funding_int($r['peak_gain_minor']??null,0,1000000000000);
    if ($at===null||$n===null||$bucket===null||$gain===null||acts_priced_funding_int($r['user']??null,1,PHP_INT_MAX)!==$owner||
        acts_priced_funding_int($r['by']??null,1,PHP_INT_MAX)!==$owner||acts_priced_funding_int($r['status']??null,1,1)!==1||
        acts_priced_funding_int($r['modified_at']??null,1,PHP_INT_MAX)!==$at||($r['quote']??null)!==$quote||
        ($r['bootstrap_sha256']??null)!==$bootstrap||!acts_drawdown_checkpoint_hash($r['proof_chain_sha256']??null)||
        !acts_drawdown_checkpoint_hash($r['previous_checkpoint_sha256']??null)||!acts_drawdown_checkpoint_hash($r['checkpoint_sha256']??null)||
        ($sha=acts_drawdown_checkpoint_digest($owner,$quote,$at,$n,$bucket,$gain,$bootstrap,$r['proof_chain_sha256'],$r['previous_checkpoint_sha256']))===null||
        !hash_equals($sha,$r['checkpoint_sha256'])) { return null; }
    return ['created_at'=>$at,'verified_samples'=>$n,'last_bucket_ms'=>$bucket,'peak_gain_minor'=>$gain,
        'bootstrap_sha256'=>$bootstrap,'proof_chain_sha256'=>$r['proof_chain_sha256'],
        'previous_checkpoint_sha256'=>$r['previous_checkpoint_sha256'],'checkpoint_sha256'=>$sha];
}

/* Read complete prior checkpoint chain in indexed pages. If unsupported
 * history size, corrupt record, deletion/reorder or reset, fail closed.
 * Each anchor must subsequently be independently matched to the full proof
 * replay by acts_funded_equity_report; this metadata alone is insufficient. */
function acts_drawdown_checkpoint_history($db,int $owner,string $quote,?string $bootstrap): ?array
{
    $latest=PaperDrawdownCheckpoint($db,$owner,$quote);
    if ($latest===null) { return ['anchors'=>[],'latest'=>null]; }
    if ($bootstrap===null||!acts_drawdown_checkpoint_hash($bootstrap)) { return null; }
    $now=(int)mysqli_fetch_row(mysqli_query($db,'SELECT UNIX_TIMESTAMP()'))[0];
    $n=0;$bucket=0;$gain=0;$at=0;$previous=str_repeat('0',64);$anchors=[];$last=null;
    while (true) {
        $page=PaperDrawdownCheckpoints($db,$owner,$quote,$n);
        if ($page===[]) { break; }
        foreach ($page as $row) {
            $r=acts_drawdown_checkpoint_record($row,$owner,$quote,$bootstrap,$now);
            if ($r===null||$r['verified_samples']<=$n||$r['last_bucket_ms']<=$bucket||$r['peak_gain_minor']<$gain||
                $r['created_at']<$at||!hash_equals($previous,$r['previous_checkpoint_sha256'])||count($anchors)>=10000) { return null; }
            $n=$r['verified_samples'];$bucket=$r['last_bucket_ms'];$gain=$r['peak_gain_minor'];$at=$r['created_at'];
            $previous=$r['checkpoint_sha256'];$anchors[$n]=$r;$last=$r;
        }
    }
    if ($last===null||$last!==acts_drawdown_checkpoint_record($latest,$owner,$quote,$bootstrap,$now)) { return null; }
    return ['anchors'=>$anchors,'latest'=>$last];
}

function acts_drawdown_proof_chain_seed(int $owner,string $quote,string $bootstrap): string
{
    return hash('sha256',json_encode(['paper-drawdown-proof-prefix-v1',$owner,$quote,$bootstrap],JSON_THROW_ON_ERROR));
}
function acts_drawdown_proof_chain_step(string $previous,array $sample,string $receipt): string
{
    return hash('sha256',json_encode([$previous,$sample['bucket'],$sample['equity'],$sample['principal'],$receipt],JSON_THROW_ON_ERROR));
}

/* Explicit owner audit refresh while paper paused. Full replay of ALL
 * verified source evidence and all earlier checkpoint anchors is mandatory
 * on every append; no suffix-only acceleration or automatic order gate. */
function acts_drawdown_checkpoint_refresh($db,array $session,string $quote): array
{
    $result=static fn(string $state,?array $record=null):array=>['state'=>$state,'checkpoint'=>$record,'guard_ready'=>false,'execution_allowed'=>false,'live'=>false];
    $owner=$session['acts_user_id']??null;
    if (!is_int($owner)||$owner<1||!in_array($quote,['INR','USDT'],true)||!acts_can($db,$session,'strategy.enable')) { return $result('DENIED'); }
    mysqli_query($db,'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    mysqli_begin_transaction($db);
    try {
        $control=mysqli_fetch_assoc(mysqli_query($db,"SELECT status FROM app_risk_control WHERE user=0 AND control_key='paper_entries' FOR UPDATE"));
        if ((int)($control['status']??-1)!==0||!acts_paper_lock_identity($db,$owner)||!acts_can($db,$session,'strategy.enable')) {
            mysqli_rollback($db);return $result('PAPER_PAUSE_REQUIRED_OR_DENIED');
        }
        $trace=[];$report=acts_funded_equity_report($db,$owner,$quote,$trace);
        if ($report['state']!=='RECORDED_SAMPLES_VERIFIED'||$report['baseline_state']!=='AUTHORIZED_PRISTINE_BASELINE_SAMPLED_ONLY'||
            $trace===[]) { mysqli_rollback($db);return $result('CHECKPOINT_EVIDENCE_REVIEW_REQUIRED'); }
        $latest=$trace['latest_checkpoint'];$count=$trace['verified_samples'];
        if ($latest!==null&&$latest['verified_samples']===$count) {
            mysqli_rollback($db);return $result('ALREADY_CHECKPOINTED',$latest);
        }
        $at=(int)mysqli_fetch_row(mysqli_query($db,'SELECT UNIX_TIMESTAMP()'))[0];
        $previous=$latest['checkpoint_sha256']??str_repeat('0',64);
        $sha=acts_drawdown_checkpoint_digest($owner,$quote,$at,$count,$trace['last_bucket_ms'],$trace['peak_gain_minor'],
            $trace['bootstrap_sha256'],$trace['proof_chain_sha256'],$previous);
        if ($sha===null) { mysqli_rollback($db);return $result('CHECKPOINT_EVIDENCE_REVIEW_REQUIRED'); }
        $v=['created_at'=>$at,'verified_samples'=>$count,'last_bucket_ms'=>$trace['last_bucket_ms'],'peak_gain_minor'=>$trace['peak_gain_minor'],
            'bootstrap_sha256'=>$trace['bootstrap_sha256'],'proof_chain_sha256'=>$trace['proof_chain_sha256'],
            'previous_checkpoint_sha256'=>$previous,'checkpoint_sha256'=>$sha];
        if (!PaperDrawdownCheckpointNew($db,$owner,$quote,$v)) { mysqli_rollback($db);return $result('CHECKPOINT_EVIDENCE_REVIEW_REQUIRED'); }
        mysqli_commit($db);return $result('CHECKPOINT_RECORDED',$v);
    } catch(Throwable $e) { mysqli_rollback($db);return $result('CHECKPOINT_EVIDENCE_REVIEW_REQUIRED'); }
}
