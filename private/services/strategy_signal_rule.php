<?php
declare(strict_types=1);

/* Allowlisted rule definitions, deliberately not arbitrary code or SQL. */
function acts_strategy_signal_rule(array $row): ?array
{
    $rule=$row['signal_rule']??null;
    $raw=$row['signal_min_move_bps']??null;
    if (!in_array($rule,['reversal','momentum'],true) ||
        (!is_int($raw) && !(is_string($raw)&&ctype_digit($raw)&&strlen($raw)<=5)) ||
        (int)$raw<0 || (int)$raw>10000) { return null; }
    return ['signal_rule'=>$rule,'signal_min_move_bps'=>(int)$raw];
}

function acts_strategy_signal_side(array $config,int $oldest,int $middle,int $latest): ?string
{
    $v=acts_strategy_signal_rule($config);
    if ($v===null || min($oldest,$middle,$latest)<=0 || max($oldest,$middle,$latest)>99999999999999) { return null; }
    $bps=$v['signal_min_move_bps'];
    // Both consecutive close movements must meet the configured minimum.
    // Products stay below the signed 64-bit bound.
    if (abs($middle-$oldest)*10000<$oldest*$bps ||
        abs($latest-$middle)*10000<$middle*$bps) { return null; }
    if ($v['signal_rule']==='reversal') {
        return $oldest>$middle && $latest>$middle ? 'buy' : ($oldest<$middle && $latest<$middle ? 'sell' : null);
    }
    return $oldest<$middle && $middle<$latest ? 'buy' : ($oldest>$middle && $middle>$latest ? 'sell' : null);
}
