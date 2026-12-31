<?php
declare(strict_types=1);
function DemoPilotRun($db,int $owner,int $id):?array
{
    return mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT * FROM app_demo_pilot_run WHERE user=? AND id=?',[$owner,$id]))?:null;
}
function DemoPilotRuns($db,int $owner,int $plan):array
{
    return mysqli_fetch_all(mysqli_execute_query($db,'SELECT created,modified,status,result_state,request_attempted,recovery_only
        FROM app_demo_pilot_run WHERE user=? AND plan_id=? ORDER BY id DESC LIMIT 30',[$owner,$plan]),MYSQLI_ASSOC);
}
function DemoPilotRunNew($db,int $owner,array $plan,?string $scope=null):int
{
    mysqli_execute_query($db,'INSERT INTO app_demo_pilot_run
        (user,status,created,created_at,modified,modified_at,`by`,plan_id,provider,symbol,scope_body,scope_sha256)
        VALUES (?,3,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),?,?,?,?,?,?)',
        [$owner,$owner,$plan['id'],$plan['provider'],$plan['symbol'],$scope,$scope===null?null:hash('sha256',$scope)]);
    return mysqli_affected_rows($db)===1?(int)mysqli_insert_id($db):0;
}
function DemoPilotRunUpdate($db,int $owner,int $id,string $state,bool $request,bool $recovery,?string $sameScope=null):bool
{
    if(!preg_match('/\A[A-Z_]{1,64}\z/',$state)||$state==='RUNNING'){return false;}
    mysqli_execute_query($db,"UPDATE app_demo_pilot_run SET status=4,result_state=?,request_attempted=?,recovery_only=?,
        scope_state=CASE WHEN scope_body IS NULL THEN 'UNATTESTED' WHEN scope_body=? AND scope_sha256=SHA2(scope_body,256) THEN 'MATCHED' ELSE 'CHANGED' END,
        modified=UTC_TIMESTAMP(),modified_at=UNIX_TIMESTAMP() WHERE id=? AND user=? AND status=3",
        [$state,(int)$request,(int)$recovery,$sameScope,$id,$owner]);
    return mysqli_affected_rows($db)===1;
}
function DemoPilotRunStat($db,int $owner,int $id,int $status):bool{return false;}
