<?php
declare(strict_types=1);
require_once __DIR__.'/market_data.php';

/* Exact canonical identity and digest; intentionally independent of today’s
 * starting-capital policy, so a later configuration cannot rewrite receipts. */
function acts_priced_funding_int(mixed $v,int $min,int $max): ?int
{
    if (!is_int($v)&&(!is_string($v)||!preg_match('/\A(?:0|[1-9][0-9]{0,18})\z/',$v))) { return null; }
    $n=filter_var($v,FILTER_VALIDATE_INT,['options'=>['min_range'=>$min,'max_range'=>$max]]);
    return $n===false?null:$n;
}
function acts_priced_funding_digest(int $owner,int $wallet,string $pair,string $quote,int $opening,int $created): ?string
{
    if ($owner<1||$wallet<1||!acts_market_pair_valid($pair)||!in_array($quote,['INR','USDT'],true)||
        !str_ends_with($pair,'_'.$quote)||$opening<1||$opening>4294967295||$created<1) { return null; }
    return hash('sha256',implode('|',['priced-paper-opening-v1',$owner,$wallet,$pair,$quote,$opening,$created]));
}

/* Existing legacy wallet arithmetic remains supported for earlier exits; this
 * compatibility principal is NEVER a verified receipt or new opening policy. */
function acts_priced_wallet_opening(array $row): ?int
{
    $pair=$row['pair']??null;
    $owner=acts_priced_funding_int($row['user']??null,1,PHP_INT_MAX);
    $id=acts_priced_funding_int($row['wallet_id']??null,1,PHP_INT_MAX);
    $stamp=acts_priced_funding_int($row['wallet_created_at']??null,1,PHP_INT_MAX);
    if (!is_string($pair)||!acts_market_pair_valid($pair)||$owner===null||$id===null||$stamp===null) { return null; }
    $quote=str_ends_with($pair,'_INR')?'INR':'USDT';
    if (($row['receipt_wallet_id']??null)===null) {
        foreach (['receipt_user','receipt_status','receipt_pair','receipt_quote','opening_minor','receipt_created_at','receipt_sha256'] as $k) {
            if (($row[$k]??null)!==null) { return null; }
        }
        return $quote==='INR'?1000000:100000;
    }
    $opening=acts_priced_funding_int($row['opening_minor']??null,1,4294967295);
    if ($opening===null||acts_priced_funding_int($row['receipt_wallet_id'],1,PHP_INT_MAX)!==$id||
        acts_priced_funding_int($row['receipt_user']??null,1,PHP_INT_MAX)!==$owner||
        acts_priced_funding_int($row['receipt_status']??null,1,1)!==1||($row['receipt_pair']??null)!==$pair||($row['receipt_quote']??null)!==$quote||
        acts_priced_funding_int($row['receipt_created_at']??null,1,PHP_INT_MAX)!==$stamp||
        ($sha=acts_priced_funding_digest($owner,$id,$pair,$quote,$opening,$stamp))===null||
        !is_string($row['receipt_sha256']??null)||!hash_equals($sha,$row['receipt_sha256'])) { return null; }
    return $opening;
}
