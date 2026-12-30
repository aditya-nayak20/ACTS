<?php
declare(strict_types=1);
function DemoProtectionControl($db,int $owner,string $provider,string $symbol,array $scope):?array
{
    return mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT * FROM app_demo_protection_control WHERE user=? AND provider=? AND symbol=? AND key_digest=?
        AND profile_id=? AND profile_revision=? ORDER BY sequence_no DESC LIMIT 1',[$owner,$provider,$symbol,$scope['key_digest'],$scope['profile_id'],$scope['profile_revision']]))?:null;
}
function DemoProtectionControls($db,int $owner,string $provider,string $symbol,array $scope):array
{
    return mysqli_fetch_all(mysqli_execute_query($db,'SELECT * FROM app_demo_protection_control WHERE user=? AND provider=? AND symbol=? AND key_digest=?
        AND profile_id=? AND profile_revision=? ORDER BY sequence_no LIMIT 501',[$owner,$provider,$symbol,$scope['key_digest'],$scope['profile_id'],$scope['profile_revision']]),MYSQLI_ASSOC);
}
function DemoProtectionControlNew($db,int $owner,string $provider,string $symbol,array $scope,int $seq,int $enabled,string $body,string $sha):int
{
    mysqli_execute_query($db,'INSERT INTO app_demo_protection_control (user,status,created,created_at,modified,modified_at,`by`,provider,symbol,key_digest,profile_id,
        profile_revision,sequence_no,enabled,evidence_body,evidence_sha256) VALUES (?,1,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),?,?,?,?,?,?,?,?,?,?)',
        [$owner,$owner,$provider,$symbol,$scope['key_digest'],$scope['profile_id'],$scope['profile_revision'],$seq,$enabled,$body,$sha]);
    return mysqli_affected_rows($db)===1?(int)mysqli_insert_id($db):0;
}
function DemoProtectionControlUpdate($db,int $id,array $data):bool{return false;}
function DemoProtectionControlStat($db,int $id,int $status):bool{return false;}
