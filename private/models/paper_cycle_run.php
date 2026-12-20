<?php
declare(strict_types=1);

function PaperCycleRun($db,int $id): ?array
{
    return mysqli_fetch_assoc(mysqli_execute_query($db,
        'SELECT id,status,mode,outcome,created,modified FROM app_paper_cycle_run WHERE user=0 AND id=?',[$id]))?:null;
}
function PaperCycleRuns($db,array $filters): array
{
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
