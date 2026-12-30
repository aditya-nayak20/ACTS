<?php
declare(strict_types=1);
function PaperDrawdownBootstrap($db,int $owner,string $quote): ?array
{
    if ($owner<1||!in_array($quote,['INR','USDT'],true)) { return null; }
    return mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT user,status,created_at,modified_at,`by`,quote,
        opening_policy_minor,drawdown_cap_bps,approval_sha256 FROM app_paper_drawdown_bootstrap WHERE user=? AND quote=?',[$owner,$quote]))?:null;
}
function PaperDrawdownBootstraps($db,int $owner): array
{
    if ($owner<1) { return []; }
    return mysqli_fetch_all(mysqli_execute_query($db,'SELECT user,status,created_at,modified_at,`by`,quote,
        opening_policy_minor,drawdown_cap_bps,approval_sha256 FROM app_paper_drawdown_bootstrap WHERE user=? ORDER BY quote',[$owner]),MYSQLI_ASSOC);
}
function PaperDrawdownBootstrapNew($db,int $owner,string $quote,int $approved,int $opening,int $cap,string $sha): bool
{
    mysqli_execute_query($db,'INSERT INTO app_paper_drawdown_bootstrap
        (user,status,created,created_at,modified,modified_at,`by`,quote,opening_policy_minor,drawdown_cap_bps,approval_sha256)
        VALUES (?,1,FROM_UNIXTIME(?),?,FROM_UNIXTIME(?),?,?,?,?,?,?)',[$owner,$approved,$approved,$approved,$approved,$owner,$quote,$opening,$cap,$sha]);
    return mysqli_affected_rows($db)===1;
}
function PaperDrawdownBootstrapUpdate($db,array $f): bool { return false; }
function PaperDrawdownBootstrapStat($db,int $id,int $status): bool { return false; }
