<?php
declare(strict_types=1);
function DemoFixtureJobEvent($db,int $owner,int $job,int $sequence):?array
{
    return mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT * FROM app_demo_fixture_job_event WHERE user=? AND job_id=? AND sequence_no=?',[$owner,$job,$sequence]))?:null;
}
function DemoFixtureJobEvents($db,int $job):array
{
    return mysqli_fetch_all(mysqli_execute_query($db,'SELECT * FROM app_demo_fixture_job_event WHERE job_id=? ORDER BY sequence_no LIMIT 501',[$job]),MYSQLI_ASSOC);
}
function DemoFixtureJobEventNew($db,int $owner,int $job,int $sequence,int $at,string $phase,string $body,string $sha):int
{
    mysqli_execute_query($db,'INSERT INTO app_demo_fixture_job_event (user,status,created,created_at,modified,modified_at,`by`,job_id,sequence_no,event_ms,phase,evidence_body,evidence_sha256)
        VALUES (?,1,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),?,?,?,?,?,?,?)',
        [$owner,$owner,$job,$sequence,$at,$phase,$body,$sha]);
    return mysqli_affected_rows($db)===1?(int)mysqli_insert_id($db):0;
}
function DemoFixtureJobEventUpdate($db,int $id,array $data):bool{return false;}
function DemoFixtureJobEventStat($db,int $id,int $status):bool{return false;}
