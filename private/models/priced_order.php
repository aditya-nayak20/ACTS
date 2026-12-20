<?php
declare(strict_types=1);

const ACTS_PAPER_DEADLINE='(created_at + ttl_minutes * 60)';
const ACTS_PAPER_ORDER_ACTIVE='status=3 AND '.ACTS_PAPER_DEADLINE.'>UNIX_TIMESTAMP()';

function PricedOrder($db,int $owner,int|string $id,bool $lock=false): ?array
{
    if ($owner<1) { return null; }
    $by=is_int($id) ? 'id' : 'request_key';
    $deadline=ACTS_PAPER_DEADLINE;
    $r=mysqli_execute_query($db,"SELECT id,status,pair,strategy_id,side,lots,remaining_lots,limit_micros,hold_per_lot,
        ttl_minutes,$deadline expires_epoch,expired_ms,($deadline<=UNIX_TIMESTAMP()) due
        FROM app_priced_order WHERE user=? AND $by=?".($lock?' FOR UPDATE':''),[$owner,$id]);
    return mysqli_fetch_assoc($r) ?: null;
}

function PricedOrders($db,array $filters): array
{
    $deadline=ACTS_PAPER_DEADLINE;
    if (($filters['expire_due']??false)===true) {
        $r=mysqli_execute_query($db,"SELECT id,user FROM app_priced_order
            WHERE status=3 AND created_at<=UNIX_TIMESTAMP()-900 AND $deadline<=UNIX_TIMESTAMP()
            ORDER BY created_at,id LIMIT 250");
        return mysqli_fetch_all($r,MYSQLI_ASSOC);
    }
    $owner=(int)($filters['owner']??0);
    if ($owner<1) { return []; }
    $open=($filters['open_only']??false)===true;
    $active=ACTS_PAPER_ORDER_ACTIVE;
    $where=$open ? " AND $active" : '';
    $limit=$open ? 51 : 50;
    $r=mysqli_execute_query($db,"SELECT id,status,pair,side,lots,remaining_lots,limit_micros,hold_per_lot,
        ttl_minutes,$deadline expires_epoch,expired_ms,($deadline<=UNIX_TIMESTAMP()) due
        FROM app_priced_order WHERE user=?$where ORDER BY ($active) DESC,id DESC LIMIT $limit",[$owner]);
    return mysqli_fetch_all($r,MYSQLI_ASSOC);
}

function PricedOrderNew($db,array $f): int
{
    mysqli_execute_query($db,"INSERT INTO app_priced_order
        (user,status,created,created_at,modified,modified_at,`by`,pair,request_key,strategy_id,side,
         lots,remaining_lots,limit_micros,hold_per_lot,ttl_minutes)
        VALUES (?,3,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),?,?,?,?,?,?,?,?,?,?)",
        [$f['owner'],$f['owner'],$f['pair'],$f['key'],$f['strategy'],$f['side'],$f['lots'],$f['lots'],$f['close'],$f['hold'],$f['ttl']??60]);
    return (int)mysqli_insert_id($db);
}

function PricedOrderUpdate($db,array $f): bool
{
    $active=ACTS_PAPER_ORDER_ACTIVE;
    mysqli_execute_query($db,"UPDATE app_priced_order
        SET status=?,remaining_lots=?,modified=UTC_TIMESTAMP(),modified_at=UNIX_TIMESTAMP(),`by`=?
        WHERE id=? AND user=? AND $active AND remaining_lots=?",
        [$f['remaining']===0 ? 4 : 3,$f['remaining'],$f['owner'],$f['id'],$f['owner'],$f['before']]);
    return mysqli_affected_rows($db)===1;
}

function PricedOrderStat($db,int $id,int $status,int $owner,bool $onlyExpired=false): bool
{
    if ($status!==6 || $id<1 || $owner<1) { return false; }
    $due=ACTS_PAPER_DEADLINE.'<=UNIX_TIMESTAMP()';
    $condition=$onlyExpired ? " AND $due" : '';
    mysqli_execute_query($db,"UPDATE app_priced_order SET status=6,
        expired_ms=IF($due,CAST(UNIX_TIMESTAMP(CURRENT_TIMESTAMP(3))*1000 AS UNSIGNED),NULL),
        modified=UTC_TIMESTAMP(),modified_at=UNIX_TIMESTAMP(),`by`=?
        WHERE id=? AND user=? AND status=3$condition",[$onlyExpired ? 0 : $owner,$id,$owner]);
    return mysqli_affected_rows($db)===1;
}
