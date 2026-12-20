<?php
declare(strict_types=1);
function PricedWallet($db,int $owner,string $pair,bool $lock=false): ?array
{
    if ($owner<1) { return null; }
    $r=mysqli_execute_query($db,'SELECT cash_minor,lots FROM app_priced_wallet WHERE user=? AND pair=? AND status=1'
        . ($lock ? ' FOR UPDATE' : ''),[$owner,$pair]);
    return mysqli_fetch_assoc($r) ?: null;
}
function PricedWallets($db,array $f): array
{
    $owner=(int)($f['owner']??0);
    if ($owner<1) { return []; }
    $r=mysqli_execute_query($db,'SELECT pair,cash_minor,lots FROM app_priced_wallet WHERE user=? AND status=1 ORDER BY id DESC LIMIT 11',[$owner]);
    return mysqli_fetch_all($r,MYSQLI_ASSOC);
}
function PricedWalletNew($db,array $f): void
{
    mysqli_execute_query($db,'INSERT INTO app_priced_wallet
        (user,status,created,created_at,modified,modified_at,`by`,pair,cash_minor,lots)
        VALUES (?,1,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),?,?,?,0)',
        [$f['owner'],$f['owner'],$f['pair'],$f['opening_cash']]);
}
function PricedWalletUpdate($db,array $f): bool
{
    mysqli_execute_query($db,'UPDATE app_priced_wallet SET cash_minor=?,lots=?,modified=UTC_TIMESTAMP(),
        modified_at=UNIX_TIMESTAMP(),`by`=? WHERE user=? AND pair=? AND status=1',
        [$f['cash'],$f['lots'],$f['owner'],$f['owner'],$f['pair']]);
    return mysqli_affected_rows($db)===1;
}
function PricedWalletStat($db,int $id,int $status): bool { return false; }

function PricedFill($db,int $owner,string $key): ?array
{
    if ($owner<1) { return null; }
    $r=mysqli_execute_query($db,'SELECT id,pair,strategy_id,lots,side,priced_order_id FROM app_priced_fill WHERE user=? AND request_key=? AND status=4',[$owner,$key]);
    return mysqli_fetch_assoc($r) ?: null;
}
function PricedFills($db,array $f): array
{
    $owner=(int)($f['owner']??0);
    if ($owner<1) { return []; }
    $r=mysqli_execute_query($db,'SELECT id,pair,lots,close_micros,candle_open_ms,notional_minor,fee_minor,side,released_cost_minor,priced_order_id
        FROM app_priced_fill WHERE user=? AND status=4 ORDER BY id DESC LIMIT 11',[$owner]);
    return mysqli_fetch_all($r,MYSQLI_ASSOC);
}
function PricedFillNew($db,array $f): int
{
    mysqli_execute_query($db,'INSERT INTO app_priced_fill
        (user,status,created,created_at,modified,modified_at,`by`,pair,request_key,strategy_id,lots,close_micros,
            candle_open_ms,observed_ms,notional_minor,fee_minor,side,released_cost_minor,priced_order_id)
        VALUES (?,4,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),?,?,?,?,?,?,?,?,?,?,?,?,?)',
        [$f['owner'],$f['owner'],$f['pair'],$f['key'],$f['strategy'],$f['lots'],$f['close'],$f['time'],
            $f['observed'],$f['notional'],$f['fee'],$f['side'],$f['released_cost'],$f['order_id']??null]);
    return (int) mysqli_insert_id($db);
}
function PricedFillUpdate($db,array $f): bool { return false; }
function PricedFillStat($db,int $id,int $status): bool { return false; }
