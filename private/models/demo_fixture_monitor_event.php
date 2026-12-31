<?php
declare(strict_types=1);
function DemoFixtureMonitorEvent($db,int $owner,int $monitor,int $seq):?array
{
    return mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT * FROM app_demo_fixture_monitor_event WHERE user=? AND monitor_id=? AND sequence_no=?',[$owner,$monitor,$seq]))?:null;
}
function DemoFixtureMonitorEvents($db,int $monitor):array
{
    return mysqli_fetch_all(mysqli_execute_query($db,'SELECT * FROM app_demo_fixture_monitor_event WHERE monitor_id=? ORDER BY sequence_no LIMIT 202',[$monitor]),MYSQLI_ASSOC);
}
function DemoFixtureMonitorEventNew($db,int $owner,int $monitor,int $seq,string $phase,int $at,int $terminal,string $body,string $sha):int
{
    mysqli_execute_query($db,'INSERT INTO app_demo_fixture_monitor_event (user,status,created,created_at,modified,modified_at,`by`,monitor_id,sequence_no,phase,event_ms,terminal,evidence_body,evidence_sha256)
        VALUES (?,1,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),?,?,?,?,?,?,?,?)',[$owner,$owner,$monitor,$seq,$phase,$at,$terminal,$body,$sha]);
    return mysqli_affected_rows($db)===1?(int)mysqli_insert_id($db):0;
}
function DemoFixtureMonitorEventUpdate($db,int $id,array $data):bool{return false;}
function DemoFixtureMonitorEventStat($db,int $id,int $status):bool{return false;}
