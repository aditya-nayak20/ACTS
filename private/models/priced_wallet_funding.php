<?php
declare(strict_types=1);

/* Opening receipt, append-only application model. No field can be edited or
 * soft-deleted through the model. Digest is a consistency check, not a
 * signature or defense against a fully privileged database actor. */
function PricedWalletFunding($db,int $owner,int $wallet): ?array
{
    if ($owner<1||$wallet<1) { return null; }
    $r=mysqli_execute_query($db,'SELECT wallet_id,user,status,pair,quote,opening_minor,wallet_created_at,receipt_sha256
        FROM app_priced_wallet_funding WHERE user=? AND wallet_id=?',[$owner,$wallet]);
    return mysqli_fetch_assoc($r)?:null;
}
function PricedWalletFundings($db,array $f): array
{
    $owner=$f['owner']??null;
    if (!is_int($owner)||$owner<1) { return []; }
    // Select only the caller's own active wallets and their scoped receipt.
    return mysqli_fetch_all(mysqli_execute_query($db,"SELECT w.id wallet_id,w.user,w.pair,w.created_at wallet_created_at,
        w.cash_minor,w.lots,r.wallet_id receipt_wallet_id,r.user receipt_user,r.status receipt_status,
        r.pair receipt_pair,r.quote receipt_quote,r.opening_minor,r.wallet_created_at receipt_created_at,r.receipt_sha256
        FROM app_priced_wallet w LEFT JOIN app_priced_wallet_funding r ON r.wallet_id=w.id AND r.user=w.user
        WHERE w.user=? AND w.status=1 ORDER BY w.pair LIMIT 51",[$owner]),MYSQLI_ASSOC);
}
function PricedWalletFundingNew($db,int $owner,int $wallet,string $pair,string $quote,int $amount,int $created,string $sha): bool
{
    // Called immediately after the new wallet insert, in the SAME settlement
    // transaction. Never used to manufacture a historical opening record.
    mysqli_execute_query($db,'INSERT INTO app_priced_wallet_funding
        (user,status,created,created_at,modified,modified_at,`by`,wallet_id,pair,quote,opening_minor,wallet_created_at,receipt_sha256)
        VALUES (?,1,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),?,?,?,?,?,?,?)',
        [$owner,$owner,$wallet,$pair,$quote,$amount,$created,$sha]);
    return mysqli_affected_rows($db)===1;
}
function PricedWalletFundingUpdate($db,array $f): bool { return false; }
function PricedWalletFundingStat($db,int $owner,int $wallet,int $status): bool { return false; }
