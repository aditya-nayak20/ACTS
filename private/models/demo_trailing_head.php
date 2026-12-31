<?php
declare(strict_types=1);
function DemoTrailingHead($db,int $buy):?array
{
    return mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT * FROM app_demo_trailing_head WHERE buy_order_id=?',[$buy]))?:null;
}
function DemoTrailingHeads($db,int $owner,string $provider,string $symbol):array
{
    return mysqli_fetch_all(mysqli_execute_query($db,'SELECT * FROM app_demo_trailing_head WHERE user=? AND provider=? AND symbol=? ORDER BY id LIMIT 100',[$owner,$provider,$symbol]),MYSQLI_ASSOC);
}
function DemoTrailingHeadNew($db,int $owner,string $provider,string $symbol,string $digest,int $buy,string $sha,string $peak):bool
{
    mysqli_execute_query($db,'INSERT INTO app_demo_trailing_head (user,status,created,created_at,modified,modified_at,`by`,provider,symbol,key_digest,buy_order_id,sample_count,first_sha256,last_sha256,peak_price_units)
        VALUES (?,1,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),?,?,?,?,?,1,?,?,?)',[$owner,$owner,$provider,$symbol,$digest,$buy,$sha,$sha,$peak]);
    return mysqli_affected_rows($db)===1;
}
function DemoTrailingHeadUpdate($db,array $head,string $sha,string $peak):bool
{
    mysqli_execute_query($db,'UPDATE app_demo_trailing_head SET sample_count=sample_count+1,last_sha256=?,peak_price_units=?,modified=UTC_TIMESTAMP(),modified_at=UNIX_TIMESTAMP()
        WHERE id=? AND user=? AND status=1 AND sample_count=? AND last_sha256=? AND peak_price_units=?',
        [$sha,$peak,$head['id'],$head['user'],$head['sample_count'],$head['last_sha256'],$head['peak_price_units']]);
    return mysqli_affected_rows($db)===1;
}
function DemoTrailingHeadStat($db,int $id,int $status):bool{return false;}
