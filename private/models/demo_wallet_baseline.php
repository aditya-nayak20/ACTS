<?php
declare(strict_types=1);
function DemoWalletBaseline($db,int $owner,string $provider,string $digest):?array
{
    return mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT * FROM app_demo_wallet_baseline WHERE user=? AND provider=? AND key_digest=? AND status=1',[$owner,$provider,$digest]))?:null;
}
function DemoWalletBaselines($db,int $owner):array
{
    return mysqli_fetch_all(mysqli_execute_query($db,'SELECT provider,created,cutoff_order_id FROM app_demo_wallet_baseline WHERE user=? AND status=1 ORDER BY id DESC LIMIT 100',[$owner]),MYSQLI_ASSOC);
}
function DemoWalletBaselineNew($db,int $owner,string $provider,string $digest,int $cutoff,array $balances,string $sha):bool
{
    mysqli_execute_query($db,'INSERT INTO app_demo_wallet_baseline
        (user,status,created,created_at,modified,modified_at,`by`,provider,key_digest,cutoff_order_id,balances,evidence_sha256)
        VALUES (?,1,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),?,?,?,?,?,?)',
        [$owner,$owner,$provider,$digest,$cutoff,json_encode((object)$balances,JSON_THROW_ON_ERROR),$sha]);
    return mysqli_affected_rows($db)===1;
}
function DemoWalletBaselineUpdate($db,int $id,array $data):bool{return false;}
function DemoWalletBaselineStat($db,int $id,int $status):bool{return false;}
