<?php
declare(strict_types=1);

/*
 * Paper-only conservative calculation of sampled account drawdown, not a
 * live risk decision. History is grouped over ALL immutable samples by funding
 * population, not the UI's rolling 1,000-row preview. This pure foundation is
 * not connected to order execution until the DB and settlement tests pass.
 *
 * ACTS's existing simulator funds each wallet with one fixed, reconciled
 * opening amount per quote, and permits no deposits or wallet deletion. Each
 * new wallet therefore increases both current capital and the historical
 * peak by the same principal, preserving earlier absolute losses. If this
 * funding contract changes, do not reuse this calculation.
 */
function acts_drawdown_guard_int(mixed $v,int $min,int $max): ?int
{
    if (!is_int($v)&&(!is_string($v)||!preg_match('/\A(?:0|[1-9][0-9]{0,18})\z/',$v))) { return null; }
    $i=filter_var($v,FILTER_VALIDATE_INT,['options'=>['min_range'=>$min,'max_range'=>$max]]);
    return $i===false?null:$i;
}

function acts_drawdown_guard_hash(mixed $v): bool
{
    return is_string($v)&&preg_match('/\A[a-f0-9]{64}\z/',$v)===1;
}

/* Groups must be ordered by wallet_count, and cover the complete historical
 * source (all samples, one immutable set per count). The caller must verify
 * the current actual wallet membership and funding, DB authorization and
 * freshness under settlement locks. No market, wallet or order is written. */
function acts_paper_drawdown_guard_calculate(array $groups,array $current,int $opening,int $cap,int $prospectiveLoss,int $now,bool $pristine): array
{
    $deny=static fn(string $reason):array=>['reason'=>$reason,'peak_minor'=>null,'projected_equity_minor'=>null,
        'projected_drawdown_bps'=>null,'executable'=>false,'live'=>false];
    if ($opening<1||$opening>4294967295||$cap<1||$cap>1000||$prospectiveLoss<0||$prospectiveLoss>4294967295||
        $now<1000000000000||count($groups)>51||!array_is_list($groups)) { return $deny('DRAWDOWN_UNVERIFIED'); }
    $count=acts_drawdown_guard_int($current['wallet_count']??null,1,51);
    $eq=acts_drawdown_guard_int($current['equity_minor']??null,0,1000000000000);
    $bucket=acts_drawdown_guard_int($current['bucket_ms']??null,1000000000000,PHP_INT_MAX);
    $set=$current['wallet_set']??null;
    if ($count===null||$eq===null||$bucket!==intdiv($now,60000)*60000||!acts_drawdown_guard_hash($set)) {
        return $deny('DRAWDOWN_CURRENT_EQUITY_UNVERIFIED');
    }
    $capital=$opening*$count;$lastCount=0;$lastBucket=0;$peakGain=0;
    foreach ($groups as $g) {
        if (!is_array($g)) { return $deny('DRAWDOWN_HISTORY_UNVERIFIED'); }
        $n=acts_drawdown_guard_int($g['wallet_count']??null,1,51);
        $distinct=acts_drawdown_guard_int($g['distinct_sets']??null,1,1);
        $maxEq=acts_drawdown_guard_int($g['peak_equity_minor']??null,0,1000000000000);
        $first=acts_drawdown_guard_int($g['first_bucket_ms']??null,1000000000000,PHP_INT_MAX);
        $last=acts_drawdown_guard_int($g['last_bucket_ms']??null,1000000000000,PHP_INT_MAX);
        $hash=$g['wallet_set']??null;
        if ($n===null||$n<=$lastCount||$n>$count||$distinct!==1||$maxEq===null||$first===null||$last===null||
            $first%60000!==0||$last%60000!==0||$first<=$lastBucket||$last<$first||$last>$bucket||
            !acts_drawdown_guard_hash($hash)||($n===$count&&!hash_equals($set,$hash))) {
            return $deny('DRAWDOWN_HISTORY_UNVERIFIED');
        }
        $lastCount=$n;$lastBucket=$last;
        $peakGain=max($peakGain,$maxEq-$n*$opening);
    }
    if ($groups===[]&&(!$pristine||$eq!==$capital)) { return $deny('DRAWDOWN_BASELINE_REQUIRED'); }
    // Original principal is a conservative minimum, even if all saved samples are lower.
    $peak=max($capital+$peakGain,$eq);
    if ($eq<$prospectiveLoss||$peak<1||$peak>1000000000000) { return $deny('DRAWDOWN_EQUITY_UNVERIFIED'); }
    $projected=$eq-$prospectiveLoss;
    $bps=intdiv(($peak-$projected)*10000+$peak-1,$peak);
    return ['reason'=>$bps>=$cap?'DRAWDOWN_LIMIT_REACHED':'DRAWDOWN_CHECK_PASSED',
        'peak_minor'=>$peak,'projected_equity_minor'=>$projected,'projected_drawdown_bps'=>$bps,
        'executable'=>false,'live'=>false];
}
