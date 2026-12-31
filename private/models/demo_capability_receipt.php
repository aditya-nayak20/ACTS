<?php
declare(strict_types=1);
function DemoCapabilityReceipt($db,int $owner,string $provider,string $symbol):?array
{
    return mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT * FROM app_demo_capability_receipt WHERE user=? AND provider=? AND symbol=? ORDER BY id DESC LIMIT 1',[$owner,$provider,$symbol]))?:null;
}
function DemoCapabilityReceipts($db,int $owner,string $provider,string $symbol):array
{
    return mysqli_fetch_all(mysqli_execute_query($db,'SELECT id,plan_id,profile_revision,mode,result_state,observed_ms FROM app_demo_capability_receipt WHERE user=? AND provider=? AND symbol=? ORDER BY id DESC LIMIT 100',[$owner,$provider,$symbol]),MYSQLI_ASSOC);
}
function DemoCapabilityReceiptNew($db,int $owner,string $provider,string $symbol,int $plan,array $scope,string $mode,string $state,int $at,string $body,string $sha):int
{
    mysqli_execute_query($db,'INSERT INTO app_demo_capability_receipt (user,status,created,created_at,modified,modified_at,`by`,provider,symbol,plan_id,key_digest,profile_id,profile_revision,mode,result_state,observed_ms,evidence_body,evidence_sha256)
        VALUES (?,1,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),?,?,?,?,?,?,?,?,?,?,?,?)',
        [$owner,$owner,$provider,$symbol,$plan,$scope['key_digest'],$scope['profile_id'],$scope['profile_revision'],$mode,$state,$at,$body,$sha]);
    return mysqli_affected_rows($db)===1?(int)mysqli_insert_id($db):0;
}
function DemoCapabilityReceiptUpdate($db,int $id,array $data):bool{return false;}
function DemoCapabilityReceiptStat($db,int $id,int $status):bool{return false;}
