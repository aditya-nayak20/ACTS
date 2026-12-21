<?php
declare(strict_types=1);
function DemoFillReconciliation($db,int $owner,int $order):?array
{
    return mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT * FROM app_demo_fill_reconciliation WHERE user=? AND order_id=? AND status=1',[$owner,$order]))?:null;
}
function DemoFillReconciliations($db,int $owner,string $provider):array
{
    return mysqli_fetch_all(mysqli_execute_query($db,'SELECT client_id,filled_quantity,quote_total,fill_count,fee_totals,created
        FROM app_demo_fill_reconciliation WHERE user=? AND provider=? AND status=1 ORDER BY id DESC LIMIT 100',[$owner,$provider]),MYSQLI_ASSOC);
}
function DemoFillReconciliationNew($db,int $owner,array $order,array $e):bool
{
    mysqli_execute_query($db,'INSERT INTO app_demo_fill_reconciliation
        (user,status,created,created_at,modified,modified_at,`by`,order_id,provider,client_id,filled_quantity,quote_total,fill_count,fee_totals,fill_evidence,evidence_sha256)
        VALUES (?,1,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),?,?,?,?,?,?,?,?,?,?)',
        [$owner,$owner,$order['id'],$order['provider'],$order['client_id'],$e['filled_quantity'],$e['quote_total'],count($e['fills']),
            json_encode((object)$e['fees'],JSON_THROW_ON_ERROR),json_encode($e['fills'],JSON_THROW_ON_ERROR),$e['evidence_sha256']]);
    return mysqli_affected_rows($db)===1;
}
function DemoFillReconciliationUpdate($db,int $owner,int $order,array $e):bool{return false;}
function DemoFillReconciliationStat($db,int $owner,int $order,int $status):bool{return false;}
