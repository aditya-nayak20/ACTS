<?php
declare(strict_types=1);

function PricedOrder($db,int $owner,int|string $id,bool $lock=false): ?array
{
    if ($owner<1) { return null; }
    $by=is_int($id) ? 'id' : 'request_key';
    $r=mysqli_execute_query($db,"SELECT id,status,pair,strategy_id,side,lots,remaining_lots,limit_micros,hold_per_lot
        FROM app_priced_order WHERE user=? AND $by=?" . ($lock ? ' FOR UPDATE' : ''),[$owner,$id]);
    return mysqli_fetch_assoc($r) ?: null;
}

function PricedOrders($db,array $filters): array
{
    $owner=(int)($filters['owner']??0);
    if ($owner<1) { return []; }
    $open=($filters['open_only']??false)===true;
    $where=$open ? ' AND status=3' : '';
    $limit=$open ? 51 : 50;
    $r=mysqli_execute_query($db,"SELECT id,status,pair,side,lots,remaining_lots,limit_micros,hold_per_lot
        FROM app_priced_order WHERE user=?$where ORDER BY (status=3) DESC,id DESC LIMIT $limit",[$owner]);
    return mysqli_fetch_all($r,MYSQLI_ASSOC);
}

function PricedOrderNew($db,array $f): int
{
    mysqli_execute_query($db,"INSERT INTO app_priced_order
        (user,status,created,created_at,modified,modified_at,`by`,pair,request_key,strategy_id,side,
         lots,remaining_lots,limit_micros,hold_per_lot)
        VALUES (?,3,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),?,?,?,?,?,?,?,?,?)",
        [$f['owner'],$f['owner'],$f['pair'],$f['key'],$f['strategy'],$f['side'],$f['lots'],$f['lots'],$f['close'],$f['hold']]);
    return (int)mysqli_insert_id($db);
}

function PricedOrderUpdate($db,array $f): bool
{
    mysqli_execute_query($db,"UPDATE app_priced_order
        SET status=?,remaining_lots=?,modified=UTC_TIMESTAMP(),modified_at=UNIX_TIMESTAMP(),`by`=?
        WHERE id=? AND user=? AND status=3 AND remaining_lots=?",
        [$f['remaining']===0 ? 4 : 3,$f['remaining'],$f['owner'],$f['id'],$f['owner'],$f['before']]);
    return mysqli_affected_rows($db)===1;
}

function PricedOrderStat($db,int $id,int $status,int $owner): bool
{
    if ($status!==6 || $id<1 || $owner<1) { return false; }
    mysqli_execute_query($db,"UPDATE app_priced_order
        SET status=6,modified=UTC_TIMESTAMP(),modified_at=UNIX_TIMESTAMP(),`by`=?
        WHERE id=? AND user=? AND status=3",[$owner,$id,$owner]);
    return mysqli_affected_rows($db)===1;
}
