<?php
declare(strict_types=1);
function DemoExitObservation($db,int $owner,int $id):?array
{
    return mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT * FROM app_demo_exit_observation WHERE user=? AND id=? AND status=1',[$owner,$id]))?:null;
}
function DemoExitObservations($db,int $owner,string $provider,string $symbol):array
{
    return mysqli_fetch_all(mysqli_execute_query($db,'SELECT id,provider,symbol,decision,observed_ms FROM app_demo_exit_observation WHERE user=? AND provider=? AND symbol=? AND status=1 ORDER BY id DESC LIMIT 100',[$owner,$provider,$symbol]),MYSQLI_ASSOC);
}
function DemoExitObservationNew($db,int $owner,string $provider,string $symbol,string $digest,int $at,string $decision,string $body,string $sha):int
{
    mysqli_execute_query($db,'INSERT INTO app_demo_exit_observation (user,status,created,created_at,modified,modified_at,`by`,provider,symbol,key_digest,observed_ms,decision,evidence_body,evidence_sha256)
        VALUES (?,1,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),?,?,?,?,?,?,?,?)',
        [$owner,$owner,$provider,$symbol,$digest,$at,$decision,$body,$sha]);
    return mysqli_affected_rows($db)===1?(int)mysqli_insert_id($db):0;
}
function DemoExitObservationUpdate($db,int $id,array $data):bool{return false;}
function DemoExitObservationStat($db,int $id,int $status):bool{return false;}
