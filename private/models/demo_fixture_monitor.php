<?php
declare(strict_types=1);
function DemoFixtureMonitor($db,int $owner,int $id):?array
{
    return mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT * FROM app_demo_fixture_monitor WHERE user=? AND id=?',[$owner,$id]))?:null;
}
function DemoFixtureMonitors($db,int $owner,int $limit):array
{
    return mysqli_fetch_all(mysqli_execute_query($db,"SELECT m.* FROM app_demo_fixture_monitor m LEFT JOIN app_demo_fixture_monitor_event e
        ON e.monitor_id=m.id AND e.sequence_no=(SELECT MAX(x.sequence_no) FROM app_demo_fixture_monitor_event x WHERE x.monitor_id=m.id)
        WHERE m.user=? AND m.status=1 AND (e.terminal IS NULL OR e.terminal=0)
        ORDER BY COALESCE(e.event_ms,m.due_ms),m.id LIMIT ?",[$owner,$limit]),MYSQLI_ASSOC);
}
function DemoFixtureMonitorNew($db,int $owner,string $provider,string $symbol,int $due,string $body,string $sha):int
{
    mysqli_execute_query($db,'INSERT INTO app_demo_fixture_monitor (user,status,created,created_at,modified,modified_at,`by`,provider,symbol,due_ms,evidence_body,evidence_sha256)
        VALUES (?,1,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),?,?,?,?,?,?)',[$owner,$owner,$provider,$symbol,$due,$body,$sha]);
    return mysqli_affected_rows($db)===1?(int)mysqli_insert_id($db):0;
}
function DemoFixtureMonitorUpdate($db,int $id,array $data):bool{return false;}
function DemoFixtureMonitorStat($db,int $id,int $status):bool{return false;}
