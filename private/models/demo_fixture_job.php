<?php
declare(strict_types=1);
function DemoFixtureJob($db,int $owner,int $id):?array
{
    return mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT * FROM app_demo_fixture_job WHERE user=? AND id=?',[$owner,$id]))?:null;
}
function DemoFixtureJobs($db,int $owner,int $now,int $limit):array
{
    return mysqli_fetch_all(mysqli_execute_query($db,"SELECT j.* FROM app_demo_fixture_job j LEFT JOIN app_demo_fixture_job_event e
        ON e.job_id=j.id AND e.sequence_no=(SELECT MAX(x.sequence_no) FROM app_demo_fixture_job_event x WHERE x.job_id=j.id)
        WHERE j.user=? AND j.status=1 AND j.due_ms<=? AND (e.phase IS NULL OR e.phase NOT IN ('RECONCILED','REVIEW_NO_JOURNAL','EXPIRED'))
        ORDER BY COALESCE(e.event_ms,j.due_ms),j.id LIMIT ?",[$owner,$now,$limit]),MYSQLI_ASSOC);
}
function DemoFixtureJobNew($db,int $owner,string $provider,string $symbol,int $reservation,int $consumption,int $due,string $body,string $sha):int
{
    mysqli_execute_query($db,'INSERT INTO app_demo_fixture_job (user,status,created,created_at,modified,modified_at,`by`,provider,symbol,reservation_id,consumption_id,due_ms,evidence_body,evidence_sha256)
        VALUES (?,1,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),?,?,?,?,?,?,?,?)',
        [$owner,$owner,$provider,$symbol,$reservation,$consumption,$due,$body,$sha]);
    return mysqli_affected_rows($db)===1?(int)mysqli_insert_id($db):0;
}
function DemoFixtureJobUpdate($db,int $id,array $data):bool{return false;}
function DemoFixtureJobStat($db,int $id,int $status):bool{return false;}
