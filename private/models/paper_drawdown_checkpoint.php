<?php
declare(strict_types=1);
function PaperDrawdownCheckpoint($db,int $owner,string $quote): ?array
{
    if ($owner<1||!in_array($quote,['INR','USDT'],true)) { return null; }
    return mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT user,status,created_at,modified_at,`by`,quote,verified_samples,
        last_bucket_ms,peak_gain_minor,bootstrap_sha256,proof_chain_sha256,previous_checkpoint_sha256,checkpoint_sha256
        FROM app_paper_drawdown_checkpoint WHERE user=? AND quote=? ORDER BY verified_samples DESC LIMIT 1',[$owner,$quote]))?:null;
}
function PaperDrawdownCheckpoints($db,int $owner,string $quote,int $after=0): array
{
    if ($owner<1||!in_array($quote,['INR','USDT'],true)||$after<0) { throw new InvalidArgumentException('Invalid checkpoint scope.'); }
    return mysqli_fetch_all(mysqli_execute_query($db,'SELECT user,status,created_at,modified_at,`by`,quote,verified_samples,
        last_bucket_ms,peak_gain_minor,bootstrap_sha256,proof_chain_sha256,previous_checkpoint_sha256,checkpoint_sha256
        FROM app_paper_drawdown_checkpoint WHERE user=? AND quote=? AND verified_samples>? ORDER BY verified_samples LIMIT 100',
        [$owner,$quote,$after]),MYSQLI_ASSOC);
}
function PaperDrawdownCheckpointNew($db,int $owner,string $quote,array $v): bool
{
    mysqli_execute_query($db,'INSERT INTO app_paper_drawdown_checkpoint
        (user,status,created,created_at,modified,modified_at,`by`,quote,verified_samples,last_bucket_ms,peak_gain_minor,
         bootstrap_sha256,proof_chain_sha256,previous_checkpoint_sha256,checkpoint_sha256)
        VALUES (?,1,FROM_UNIXTIME(?),?,FROM_UNIXTIME(?),?,?,?,?,?,?,?,?,?,?)',
        [$owner,$v['created_at'],$v['created_at'],$v['created_at'],$v['created_at'],$owner,$quote,$v['verified_samples'],
         $v['last_bucket_ms'],$v['peak_gain_minor'],$v['bootstrap_sha256'],$v['proof_chain_sha256'],$v['previous_checkpoint_sha256'],$v['checkpoint_sha256']]);
    return mysqli_affected_rows($db)===1;
}
function PaperDrawdownCheckpointUpdate($db,array $f): bool { return false; }
function PaperDrawdownCheckpointStat($db,int $id,int $status): bool { return false; }
