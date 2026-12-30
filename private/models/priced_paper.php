<?php
declare(strict_types=1);
require_once __DIR__ . '/priced_order.php';
require_once __DIR__ . '/priced_wallet_funding.php';
require_once __DIR__ . '/../services/priced_funding_identity.php';
function PricedWallet($db,int $owner,string $pair,bool $lock=false): ?array
{
    if ($owner<1) { return null; }
    $r=mysqli_execute_query($db,'SELECT id wallet_id,user,pair,created_at wallet_created_at,cash_minor,lots
        FROM app_priced_wallet WHERE user=? AND pair=? AND status=1'.($lock?' FOR UPDATE':''),[$owner,$pair]);
    $wallet=mysqli_fetch_assoc($r);
    if (!$wallet) { return null; }
    // Check by wallet identity, not receipt owner, so a mismatched receipt is
    // detected rather than mistaken for an unattested historical wallet.
    $receipt=mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT wallet_id receipt_wallet_id,user receipt_user,
        status receipt_status,pair receipt_pair,quote receipt_quote,opening_minor,wallet_created_at receipt_created_at,
        receipt_sha256 FROM app_priced_wallet_funding WHERE wallet_id=?'.($lock?' FOR UPDATE':''),[$wallet['wallet_id']]));
    return $wallet+($receipt?:array_fill_keys(['receipt_wallet_id','receipt_user','receipt_status','receipt_pair',
        'receipt_quote','opening_minor','receipt_created_at','receipt_sha256'],null));
}
function PricedWallets($db,array $f): array
{
    $owner=(int)($f['owner']??0);
    if ($owner<1) { return []; }
    if (($f['summary']??false)===true) {
        $active=ACTS_PAPER_ORDER_ACTIVE;
        $r=mysqli_execute_query($db,"SELECT w.id wallet_id,w.user,w.pair,w.created_at wallet_created_at,w.cash_minor,w.lots,
        r.wallet_id receipt_wallet_id,r.user receipt_user,r.status receipt_status,r.pair receipt_pair,r.quote receipt_quote,
        r.opening_minor,r.wallet_created_at receipt_created_at,r.receipt_sha256,
            COALESCE(f.cash_delta,0) cash_delta,COALESCE(f.filled_lots,0) filled_lots,
            COALESCE(f.total_fees,0) total_fees,COALESCE(f.realized_pnl,0) realized_pnl,
            COALESCE(o.cash_held,0) cash_held,COALESCE(o.lots_held,0) lots_held,
            COALESCE(o.open_count,0) open_count
            FROM app_priced_wallet w
            LEFT JOIN app_priced_wallet_funding r ON r.wallet_id=w.id
            LEFT JOIN (
                SELECT pair,
                    SUM(IF(side='buy',-CAST(notional_minor AS SIGNED)-CAST(fee_minor AS SIGNED),
                        CAST(notional_minor AS SIGNED)-CAST(fee_minor AS SIGNED))) cash_delta,
                    SUM(IF(side='buy',CAST(lots AS SIGNED),-CAST(lots AS SIGNED))) filled_lots,
                    SUM(fee_minor) total_fees,
                    SUM(IF(side='sell',CAST(notional_minor AS SIGNED)-CAST(fee_minor AS SIGNED)-
                        CAST(released_cost_minor AS SIGNED),0)) realized_pnl
                FROM app_priced_fill WHERE user=? AND status=4 GROUP BY pair
            ) f ON f.pair=w.pair
            LEFT JOIN (
                SELECT pair,
                    SUM(IF(side='buy',remaining_lots*hold_per_lot,0)) cash_held,
                    SUM(IF(side='sell',remaining_lots,0)) lots_held,COUNT(*) open_count
                FROM app_priced_order WHERE user=? AND $active GROUP BY pair
            ) o ON o.pair=w.pair
            WHERE w.user=? AND w.status=1 ORDER BY w.pair LIMIT 51",[$owner,$owner,$owner]);
        return mysqli_fetch_all($r,MYSQLI_ASSOC);
    }
    $r=mysqli_execute_query($db,'SELECT pair,cash_minor,lots FROM app_priced_wallet WHERE user=? AND status=1 ORDER BY id DESC LIMIT 11',[$owner]);
    return mysqli_fetch_all($r,MYSQLI_ASSOC);
}
function PricedWalletNew($db,array $f): void
{
    mysqli_execute_query($db,'INSERT INTO app_priced_wallet
        (user,status,created,created_at,modified,modified_at,`by`,pair,cash_minor,lots)
        VALUES (?,1,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),?,?,?,0)',
        [$f['owner'],$f['owner'],$f['pair'],$f['opening_cash']]);
    $id=(int)mysqli_insert_id($db);
    if ($id<1||mysqli_affected_rows($db)!==1) { throw new RuntimeException('Wallet opening unavailable.'); }
    // The insert and opening receipt commit (or roll back) together with the
    // initial reserved order/fill. No receipt is created for an existing wallet.
    $r=mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT id,user,pair,created_at,cash_minor,lots
        FROM app_priced_wallet WHERE id=? AND user=? AND status=1 FOR UPDATE',[$id,$f['owner']]));
    $amount=acts_priced_funding_int($r['cash_minor']??null,1,4294967295);
    $created=acts_priced_funding_int($r['created_at']??null,1,PHP_INT_MAX);
    $quote=str_ends_with($f['pair'],'_INR')?'INR':'USDT';
    if ($r===null||$r['pair']!==$f['pair']||$amount!==$f['opening_cash']||$created===null||
        acts_priced_funding_int($r['lots'],0,0)!==0||
        ($sha=acts_priced_funding_digest($f['owner'],$id,$f['pair'],$quote,$amount,$created))===null||
        !PricedWalletFundingNew($db,$f['owner'],$id,$f['pair'],$quote,$amount,$created,$sha)) {
        throw new RuntimeException('Wallet opening receipt unavailable.');
    }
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
    $r=mysqli_execute_query($db,'SELECT id,pair,strategy_id,lots,side,priced_order_id,auto_plan_id FROM app_priced_fill WHERE user=? AND request_key=? AND status=4',[$owner,$key]);
    return mysqli_fetch_assoc($r) ?: null;
}
function PricedFills($db,array $f): array
{
    $owner=(int)($f['owner']??0);
    if ($owner<1) { return []; }
    if (($f['report']??false)===true) {
        $r=mysqli_execute_query($db,"SELECT f.id,f.created,f.pair,f.side,f.lots,f.strategy_id,
            f.close_micros,f.candle_open_ms,f.notional_minor,f.fee_minor,f.released_cost_minor,
            f.priced_order_id,f.auto_plan_id,s.title AS strategy_title,s.version AS strategy_version
            FROM app_priced_fill f LEFT JOIN app_strategy s ON s.id=f.strategy_id AND s.user=0
            WHERE f.user=? AND f.status=4 AND f.created>=? AND f.created<?
            AND (?='ALL' OR SUBSTRING_INDEX(f.pair,'_',-1)=?) ORDER BY f.created,f.id LIMIT 5001",
            [$owner,$f['from'],$f['until'],$f['quote'],$f['quote']]);
        return mysqli_fetch_all($r,MYSQLI_ASSOC);
    }
    $r=mysqli_execute_query($db,'SELECT id,pair,lots,close_micros,candle_open_ms,notional_minor,fee_minor,side,released_cost_minor,priced_order_id,auto_plan_id
        FROM app_priced_fill WHERE user=? AND status=4 ORDER BY id DESC LIMIT 11',[$owner]);
    return mysqli_fetch_all($r,MYSQLI_ASSOC);
}
function PricedFillNew($db,array $f): int
{
    mysqli_execute_query($db,'INSERT INTO app_priced_fill
        (user,status,created,created_at,modified,modified_at,`by`,pair,request_key,strategy_id,lots,close_micros,
            candle_open_ms,observed_ms,notional_minor,fee_minor,side,released_cost_minor,priced_order_id,auto_plan_id)
        VALUES (?,4,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
        [$f['owner'],$f['owner'],$f['pair'],$f['key'],$f['strategy'],$f['lots'],$f['close'],$f['time'],
            $f['observed'],$f['notional'],$f['fee'],$f['side'],$f['released_cost'],$f['order_id']??null,$f['auto_plan_id']??null]);
    return (int) mysqli_insert_id($db);
}
function PricedFillUpdate($db,array $f): bool { return false; }
function PricedFillStat($db,int $id,int $status): bool { return false; }
