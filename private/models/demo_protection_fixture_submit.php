<?php
declare(strict_types=1);
function DemoProtectionFixtureSubmit($db,int $owner,int $consumption):?array
{
    return mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT * FROM app_demo_protection_fixture_submit WHERE user=? AND consumption_id=?',[$owner,$consumption]))?:null;
}
function DemoProtectionFixtureSubmits($db,int $owner,string $provider,string $symbol):array
{
    return mysqli_fetch_all(mysqli_execute_query($db,'SELECT id,reservation_id,consumption_id,order_id,client_id,created FROM app_demo_protection_fixture_submit WHERE user=? AND provider=? AND symbol=? ORDER BY id DESC LIMIT 100',
        [$owner,$provider,$symbol]),MYSQLI_ASSOC);
}
function DemoProtectionFixtureSubmitNew($db,int $owner,string $provider,string $symbol,string $digest,int $reservation,int $consumption,int $observation,int $order,string $client,string $body,string $sha):int
{
    mysqli_execute_query($db,'INSERT INTO app_demo_protection_fixture_submit (user,status,created,created_at,modified,modified_at,`by`,provider,symbol,key_digest,reservation_id,
        consumption_id,observation_id,order_id,client_id,evidence_body,evidence_sha256) VALUES (?,1,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),?,?,?,?,?,?,?,?,?,?,?)',
        [$owner,$owner,$provider,$symbol,$digest,$reservation,$consumption,$observation,$order,$client,$body,$sha]);
    return mysqli_affected_rows($db)===1?(int)mysqli_insert_id($db):0;
}
function DemoProtectionFixtureSubmitUpdate($db,int $id,array $data):bool{return false;}
function DemoProtectionFixtureSubmitStat($db,int $id,int $status):bool{return false;}
