<?php
declare(strict_types=1);
function PaperDrawdownOptin($db,int $owner,string $quote): ?array
{
    if ($owner<1||!in_array($quote,['INR','USDT'],true)) { return null; }
    return mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT user,status,created_at,modified_at,`by`,quote,bootstrap_sha256,
        checkpoint_sha256,verified_samples,cap_bps,optin_sha256 FROM app_paper_drawdown_optin WHERE user=? AND quote=?',[$owner,$quote]))?:null;
}
function PaperDrawdownOptins($db,int $owner): array
{
    if ($owner<1) { return []; }
    return mysqli_fetch_all(mysqli_execute_query($db,'SELECT user,status,created_at,modified_at,`by`,quote,bootstrap_sha256,
        checkpoint_sha256,verified_samples,cap_bps,optin_sha256 FROM app_paper_drawdown_optin WHERE user=? ORDER BY quote',[$owner]),MYSQLI_ASSOC);
}
function PaperDrawdownOptinNew($db,int $owner,string $quote,array $v): bool
{
    mysqli_execute_query($db,'INSERT INTO app_paper_drawdown_optin (user,status,created,created_at,modified,modified_at,`by`,quote,
        bootstrap_sha256,checkpoint_sha256,verified_samples,cap_bps,optin_sha256)
        VALUES (?,1,FROM_UNIXTIME(?),?,FROM_UNIXTIME(?),?,?,?,?,?,?,?,?)',
        [$owner,$v['created_at'],$v['created_at'],$v['created_at'],$v['created_at'],$owner,$quote,
        $v['bootstrap_sha256'],$v['checkpoint_sha256'],$v['verified_samples'],$v['cap_bps'],$v['optin_sha256']]);
    return mysqli_affected_rows($db)===1;
}
function PaperDrawdownOptinUpdate($db,array $f): bool { return false; }
function PaperDrawdownOptinStat($db,int $id,int $status): bool { return false; }
