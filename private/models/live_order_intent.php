<?php
declare(strict_types=1);

/* Only disposable CLI fixture writes, never an application or exchange execution path. */
function acts_live_journal_fixture_allowed($db): bool
{
    if (PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='test'||getenv('ACTS_DB_NAME')!=='acts_test') { return false; }
    return (mysqli_fetch_row(mysqli_query($db,'SELECT DATABASE()'))[0]??null)==='acts_test';
}

function LiveOrderIntent($db,int $owner,string $client,bool $lock=false): ?array
{
    return mysqli_fetch_assoc(mysqli_execute_query($db,
        'SELECT * FROM app_live_order_intent WHERE user=? AND client_order_id=? AND status=1'.
        ($lock?' FOR UPDATE':''),[$owner,$client]))?:null;
}
function LiveOrderIntents($db,int $owner): array
{
    return mysqli_fetch_all(mysqli_execute_query($db,
        'SELECT id,client_order_id,market,side,total_quantity,price_per_unit,recovery_state,revision
        FROM app_live_order_intent WHERE user=? AND status=1 ORDER BY id DESC LIMIT 100',[$owner]),MYSQLI_ASSOC);
}
function LiveOrderIntentNew($db,int $owner,array $intent): void
{
    if (!acts_live_journal_fixture_allowed($db)||$owner<1) { throw new RuntimeException('Fixture journal only.'); }
    mysqli_execute_query($db,"INSERT INTO app_live_order_intent
        (user,status,created,created_at,modified,modified_at,`by`,client_order_id,market,side,total_quantity,
        price_per_unit,source,recovery_state)
        VALUES (?,1,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),?,?,?,?,
            ?,?,'fixture','DRAFT')",[$owner,$owner,$intent['client_order_id'],$intent['market'],$intent['side'],
                $intent['total_quantity'],$intent['price_per_unit']]);
}
function LiveOrderIntentUpdate($db,int $owner,string $client,int $revision,string $state,?string $observation): bool
{
    if (!acts_live_journal_fixture_allowed($db)||!in_array($state,['REVIEW_REQUIRED','EXCHANGE_OPEN','TERMINAL_NEEDS_LEDGER_REVIEW'],true)) { return false; }
    mysqli_execute_query($db,"UPDATE app_live_order_intent SET recovery_state=?,observation_json=?,revision=revision+1,
        modified=UTC_TIMESTAMP(),modified_at=UNIX_TIMESTAMP(),`by`=?
        WHERE user=? AND client_order_id=? AND revision=? AND status=1 AND source='fixture'",
        [$state,$observation,$owner,$owner,$client,$revision]);
    return mysqli_affected_rows($db)===1;
}
function LiveOrderIntentStat($db,int $owner,string $client,int $revision,int $status): bool
{
    // This immutable-status journal deliberately has no deletion/clear operation.
    return false;
}
