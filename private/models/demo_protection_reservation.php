<?php
declare(strict_types=1);
function DemoProtectionReservation($db,int $owner,string $claim):?array
{
    return mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT * FROM app_demo_protection_reservation WHERE user=? AND claim_sha256=?',[$owner,$claim]))?:null;
}
function DemoProtectionReservations($db,int $owner,string $provider,string $symbol):array
{
    return mysqli_fetch_all(mysqli_execute_query($db,'SELECT id,observation_id,client_id,created FROM app_demo_protection_reservation WHERE user=? AND provider=? AND symbol=? AND status=1 ORDER BY id DESC LIMIT 100',
        [$owner,$provider,$symbol]),MYSQLI_ASSOC);
}
function DemoProtectionReservationNew($db,int $owner,string $provider,string $symbol,string $digest,int $observation,int $control,string $claim,string $client,string $body,string $sha):int
{
    mysqli_execute_query($db,'INSERT INTO app_demo_protection_reservation (user,status,created,created_at,modified,modified_at,`by`,provider,symbol,key_digest,observation_id,
        control_id,claim_sha256,client_id,evidence_body,evidence_sha256) VALUES (?,1,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),?,?,?,?,?,?,?,?,?,?)',
        [$owner,$owner,$provider,$symbol,$digest,$observation,$control,$claim,$client,$body,$sha]);
    return mysqli_affected_rows($db)===1?(int)mysqli_insert_id($db):0;
}
function DemoProtectionReservationUpdate($db,int $id,array $data):bool{return false;}
function DemoProtectionReservationStat($db,int $id,int $status):bool{return false;}
