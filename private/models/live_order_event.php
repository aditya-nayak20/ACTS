<?php
declare(strict_types=1);
require_once __DIR__.'/live_order_intent.php';

function LiveOrderEvent($db,int $owner,int $intent,int $revision): ?array
{
    return mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT revision,recovery_state,observation_json
        FROM app_live_order_event WHERE user=? AND intent_id=? AND revision=? AND status=1',[$owner,$intent,$revision]))?:null;
}
function LiveOrderEvents($db,int $owner,int $intent): array
{
    return mysqli_fetch_all(mysqli_execute_query($db,'SELECT revision,recovery_state,observation_json
        FROM app_live_order_event WHERE user=? AND intent_id=? AND status=1 ORDER BY revision DESC LIMIT 100',[$owner,$intent]),MYSQLI_ASSOC);
}
function LiveOrderEventNew($db,int $owner,int $intent,int $revision,string $state,?string $observation): bool
{
    if (!acts_live_journal_fixture_allowed($db)||$owner<1||$intent<1||$revision<0||
        !in_array($state,['DRAFT','REVIEW_REQUIRED','EXCHANGE_OPEN','TERMINAL_NEEDS_LEDGER_REVIEW'],true)) { return false; }
    mysqli_execute_query($db,"INSERT INTO app_live_order_event
        (user,status,created,created_at,modified,modified_at,`by`,intent_id,revision,recovery_state,observation_json,source)
        SELECT user,1,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),user,id,revision,recovery_state,observation_json,'fixture'
        FROM app_live_order_intent WHERE user=? AND id=? AND revision=? AND recovery_state=? AND observation_json <=> ? AND status=1 AND source='fixture'",
        [$owner,$intent,$revision,$state,$observation]);
    return mysqli_affected_rows($db)===1;
}
function LiveOrderEventUpdate($db,array $f): bool { return false; }
function LiveOrderEventStat($db,int $id,int $status): bool { return false; }
