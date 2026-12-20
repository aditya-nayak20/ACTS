<?php
declare(strict_types=1);

/* Only service-authorized session owners reach these storage functions. */
function PaperWallet($db, int $owner, bool $lock = false): ?array
{
    if ($owner < 1) { return null; }
    $r = mysqli_execute_query($db,'SELECT cash_minor,demo_units,daily_fees_minor,fee_day FROM app_paper_wallet
        WHERE user=? AND status=1' . ($lock ? ' FOR UPDATE' : ''),[$owner]);
    return mysqli_fetch_assoc($r) ?: null;
}
function PaperWallets($db, array $f): array
{
    $row = PaperWallet($db,(int)($f['owner'] ?? 0));
    return $row ? [$row] : [];
}
function PaperWalletNew($db, array $f): void
{
    mysqli_execute_query($db,'INSERT INTO app_paper_wallet
        (user,status,created,created_at,modified,modified_at,`by`,cash_minor,demo_units,daily_fees_minor,fee_day)
        VALUES (?,1,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),?, ?,0,0,UTC_DATE())',
        [$f['owner'],$f['owner'],$f['cash']]);
}
function PaperWalletUpdate($db, array $f): bool
{
    mysqli_execute_query($db,'UPDATE app_paper_wallet SET cash_minor=?,demo_units=?,daily_fees_minor=?,fee_day=?,
        modified=UTC_TIMESTAMP(),modified_at=UNIX_TIMESTAMP(),`by`=? WHERE user=? AND status=1',
        [$f['cash'],$f['units'],$f['fee'],$f['day'],$f['owner'],$f['owner']]);
    return mysqli_affected_rows($db) === 1;
}
function PaperWalletStat($db, int $id, int $status): bool { return false; }

function PaperOrder($db, int $owner, string $key): ?array
{
    if ($owner < 1) { return null; }
    $r = mysqli_execute_query($db,'SELECT id,strategy_id,side,units,price_minor,fee_minor,created FROM app_paper_order
        WHERE user=? AND request_key=? AND status=4',[$owner,$key]);
    return mysqli_fetch_assoc($r) ?: null;
}
function PaperOrders($db, array $f): array
{
    $owner = (int)($f['owner'] ?? 0);
    if ($owner < 1) { return []; }
    $r = mysqli_execute_query($db,'SELECT id,side,units,price_minor,fee_minor,created FROM app_paper_order
        WHERE user=? AND status=4 ORDER BY id DESC LIMIT 11',[$owner]);
    return mysqli_fetch_all($r,MYSQLI_ASSOC);
}
function PaperOrderNew($db, array $f): int
{
    mysqli_execute_query($db,'INSERT INTO app_paper_order
        (user,status,created,created_at,modified,modified_at,`by`,strategy_id,request_key,side,units,price_minor,fee_minor)
        VALUES (?,4,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),?,?,?,?,?,?,?)',
        [$f['owner'],$f['owner'],$f['strategy'],$f['key'],$f['side'],$f['units'],$f['price'],$f['fee']]);
    return (int) mysqli_insert_id($db);
}
function PaperOrderUpdate($db, array $f): bool { return false; }
function PaperOrderStat($db, int $id, int $status): bool { return false; }

function PaperLedger($db, int $owner, string $key): ?array
{
    if ($owner < 1) { return null; }
    $r = mysqli_execute_query($db,'SELECT order_id,cash_delta_minor,units_delta FROM app_paper_ledger
        WHERE user=? AND entry_key=? AND status=4',[$owner,$key]);
    return mysqli_fetch_assoc($r) ?: null;
}
function PaperLedgers($db, array $f): array
{
    $owner = (int)($f['owner'] ?? 0);
    if ($owner < 1) { return []; }
    $r = mysqli_execute_query($db,'SELECT order_id,cash_delta_minor,units_delta,created FROM app_paper_ledger
        WHERE user=? AND status=4 ORDER BY id DESC LIMIT 11',[$owner]);
    return mysqli_fetch_all($r,MYSQLI_ASSOC);
}
function PaperLedgerNew($db, array $f): void
{
    mysqli_execute_query($db,'INSERT INTO app_paper_ledger
        (user,status,created,created_at,modified,modified_at,`by`,order_id,entry_key,cash_delta_minor,units_delta)
        VALUES (?,4,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),?,?,?,?,?)',
        [$f['owner'],$f['owner'],$f['order'],$f['key'],$f['cash'],$f['units']]);
}
function PaperLedgerUpdate($db, array $f): bool { return false; }
function PaperLedgerStat($db, int $id, int $status): bool { return false; }
