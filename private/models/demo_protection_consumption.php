<?php
declare(strict_types=1);
function DemoProtectionConsumption($db,int $owner,int $reservation):?array
{
    return mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT * FROM app_demo_protection_consumption WHERE user=? AND reservation_id=?',[$owner,$reservation]))?:null;
}
function DemoProtectionConsumptions($db,int $owner,string $provider,string $symbol):array
{
    return mysqli_fetch_all(mysqli_execute_query($db,'SELECT id,reservation_id,state,client_id,created FROM app_demo_protection_consumption WHERE user=? AND provider=? AND symbol=? ORDER BY id DESC LIMIT 100',
        [$owner,$provider,$symbol]),MYSQLI_ASSOC);
}
function DemoProtectionConsumptionNew($db,int $owner,string $provider,string $symbol,string $digest,int $reservation,?int $observation,?int $control,string $state,string $client,string $body,string $sha):int
{
    mysqli_execute_query($db,'INSERT INTO app_demo_protection_consumption (user,status,created,created_at,modified,modified_at,`by`,provider,symbol,key_digest,reservation_id,
        observation_id,execution_control_id,state,client_id,evidence_body,evidence_sha256) VALUES (?,1,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),?,?,?,?,?,?,?,?,?,?,?)',
        [$owner,$owner,$provider,$symbol,$digest,$reservation,$observation,$control,$state,$client,$body,$sha]);
    return mysqli_affected_rows($db)===1?(int)mysqli_insert_id($db):0;
}
function DemoProtectionConsumptionUpdate($db,int $id,array $data):bool{return false;}
function DemoProtectionConsumptionStat($db,int $id,int $status):bool{return false;}
