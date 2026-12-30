<?php
declare(strict_types=1);
function DemoInstrumentEvidence($db,int $owner,string $provider,string $symbol,string $digest):?array
{
    return mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT * FROM app_demo_instrument_evidence WHERE user=? AND provider=? AND symbol=? AND key_digest=? ORDER BY id DESC LIMIT 1',[$owner,$provider,$symbol,$digest]))?:null;
}
function DemoInstrumentEvidences($db,int $owner):array
{
    return mysqli_fetch_all(mysqli_execute_query($db,'SELECT id,provider,symbol,observed_at FROM app_demo_instrument_evidence WHERE user=? AND status=1 ORDER BY id DESC LIMIT 100',[$owner]),MYSQLI_ASSOC);
}
function DemoInstrumentEvidenceNew($db,int $owner,string $provider,string $symbol,string $digest,int $observed,string $body,string $sha,?int $bandObserved=null,?string $bandBody=null,?int $feeObserved=null,?string $feeBody=null,?string $freeQuote=null):bool
{
    mysqli_execute_query($db,'INSERT INTO app_demo_instrument_evidence
        (user,status,created,created_at,modified,modified_at,`by`,provider,symbol,key_digest,observed_at,response_body,evidence_sha256,band_observed_ms,band_response_body,fee_observed_ms,fee_response_body,verified_free_quote_units)
        VALUES (?,1,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),?,?,?,?,?,?,?,?,?,?,?,?)',
        [$owner,$owner,$provider,$symbol,$digest,$observed,$body,$sha,$bandObserved,$bandBody,$feeObserved,$feeBody,$freeQuote]);
    return mysqli_affected_rows($db)===1;
}
function DemoInstrumentEvidenceUpdate($db,int $id,array $data):bool{return false;}
function DemoInstrumentEvidenceStat($db,int $id,int $status):bool{return false;}
