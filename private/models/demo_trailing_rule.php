<?php
declare(strict_types=1);
function DemoTrailingRule($db,int $owner,string $provider,string $symbol):?array
{
    return mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT * FROM app_demo_trailing_rule WHERE user=? AND provider=? AND symbol=? ORDER BY sequence_no DESC LIMIT 1',[$owner,$provider,$symbol]))?:null;
}
function DemoTrailingRules($db,int $owner,string $provider,string $symbol):array
{
    return mysqli_fetch_all(mysqli_execute_query($db,'SELECT * FROM app_demo_trailing_rule WHERE user=? AND provider=? AND symbol=? ORDER BY sequence_no LIMIT 501',[$owner,$provider,$symbol]),MYSQLI_ASSOC);
}
function DemoTrailingRuleNew($db,int $owner,string $provider,string $symbol,int $seq,int $bps,string $body,string $sha):int
{
    mysqli_execute_query($db,'INSERT INTO app_demo_trailing_rule (user,status,created,created_at,modified,modified_at,`by`,provider,symbol,sequence_no,trailing_bps,evidence_body,evidence_sha256)
        VALUES (?,1,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),?,?,?,?,?,?,?)',[$owner,$owner,$provider,$symbol,$seq,$bps,$body,$sha]);
    return mysqli_affected_rows($db)===1?(int)mysqli_insert_id($db):0;
}
function DemoTrailingRuleUpdate($db,int $id,array $data):bool{return false;}
function DemoTrailingRuleStat($db,int $id,int $status):bool{return false;}
