<?php
declare(strict_types=1);

function PaperCycleRun($db,int $id): ?array
{
    return mysqli_fetch_assoc(mysqli_execute_query($db,
        'SELECT id,status,mode,outcome,created,modified FROM app_paper_cycle_run WHERE user=0 AND id=?',[$id]))?:null;
}
function PaperCycleRuns($db,array $filters): array
{
    if (($filters['pilot_range']??false)===true) {
        return mysqli_fetch_all(mysqli_execute_query($db,
            "SELECT DATE(created) AS day,COUNT(*) AS total,
                SUM(mode='sync') AS sync_runs,
                SUM(mode='paper') AS paper_runs,
                SUM(mode='paper' AND status=4 AND outcome='PAPER_CHECK_COMPLETE') AS paper_complete,
                COUNT(DISTINCT DATE_FORMAT(created,'%Y-%m-%d %H:%i')) AS observed_minutes,
                COUNT(DISTINCT CASE WHEN mode='paper' AND status=4 AND outcome='PAPER_CHECK_COMPLETE'
                    THEN DATE_FORMAT(created,'%Y-%m-%d %H:%i') END) AS completed_minutes,
                SUM(status IN (0,3)) AS unresolved
                FROM app_paper_cycle_run WHERE user=0 AND created>=? AND created<?
                GROUP BY DATE(created) ORDER BY DATE(created)",[$filters['from'],$filters['until']]),MYSQLI_ASSOC);
    }
    $pending=($filters['unresolved']??false)===true;
    return mysqli_fetch_all(mysqli_query($db,'SELECT id,status,mode,outcome,created,modified FROM app_paper_cycle_run WHERE user=0'.
        ($pending?' AND status IN (0,3)':'').' ORDER BY id DESC LIMIT 20'),MYSQLI_ASSOC);
}
function PaperCycleRunNew($db,array $fields): int
{
    mysqli_execute_query($db,"INSERT INTO app_paper_cycle_run
        (user,status,created,created_at,modified,modified_at,`by`,mode,outcome)
        VALUES (0,3,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),0,?,'RUNNING')",[$fields['mode']]);
    return (int)mysqli_insert_id($db);
}
function PaperCycleRunUpdate($db,array $fields): bool
{
    mysqli_execute_query($db,"UPDATE app_paper_cycle_run SET status=?,outcome=?,
        modified=UTC_TIMESTAMP(),modified_at=UNIX_TIMESTAMP() WHERE user=0 AND status=3 AND id=?",
        [$fields['status'],$fields['outcome'],$fields['id']]);
    return mysqli_affected_rows($db)===1;
}
function PaperCycleRunStat($db,int $id,int $status): bool
{
    if ($status!==6) { return false; }
    mysqli_execute_query($db,"UPDATE app_paper_cycle_run SET status=6,modified=UTC_TIMESTAMP(),modified_at=UNIX_TIMESTAMP()
        WHERE user=0 AND status=0 AND id=?",[$id]);
    return mysqli_affected_rows($db)===1;
}
