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
