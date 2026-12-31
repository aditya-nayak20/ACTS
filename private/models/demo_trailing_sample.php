<?php
declare(strict_types=1);
function DemoTrailingSample($db,int $buy,int $seq):?array
{
    return mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT * FROM app_demo_trailing_sample WHERE buy_order_id=? AND sequence_no=?',[$buy,$seq]))?:null;
}
function DemoTrailingSamples($db,int $buy):array
{
    return mysqli_fetch_all(mysqli_execute_query($db,'SELECT * FROM app_demo_trailing_sample WHERE buy_order_id=? ORDER BY sequence_no LIMIT 501',[$buy]),MYSQLI_ASSOC);
}
function DemoTrailingSampleNew($db,int $owner,string $provider,string $symbol,string $digest,int $buy,int $seq,int $obs,string $peak,string $body,string $sha):int
{
    mysqli_execute_query($db,'INSERT INTO app_demo_trailing_sample (user,status,created,created_at,modified,modified_at,`by`,provider,symbol,key_digest,buy_order_id,sequence_no,observation_id,peak_price_units,evidence_body,evidence_sha256)
        VALUES (?,1,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),?,?,?,?,?,?,?,?,?,?)',[$owner,$owner,$provider,$symbol,$digest,$buy,$seq,$obs,$peak,$body,$sha]);
    return mysqli_affected_rows($db)===1?(int)mysqli_insert_id($db):0;
}
function DemoTrailingSampleUpdate($db,int $id,array $data):bool{return false;}
function DemoTrailingSampleStat($db,int $id,int $status):bool{return false;}
