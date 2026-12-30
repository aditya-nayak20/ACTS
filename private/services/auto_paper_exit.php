<?php
declare(strict_types=1);
require_once __DIR__.'/paper_risk_rules.php';

/* Evaluate the whole pair position at an estimated one-lot-at-a-time net sale
 * price, using exact simulator fee and rounding. Each execution is only one lot. */
function acts_auto_exit_threshold(array $rules,int $held,int $cost,int $close): string
{
    if ($held===0 && $cost===0) { return 'NO_POSITION'; }
    if ($held<1 || $held>10000000 || $cost<1 || $cost>4294967295 || $close<1) { return 'REVIEW_REQUIRED'; }
    $one=intdiv($close,100000000);
    if ($one<1 || $one>4294967295) { return 'REVIEW_REQUIRED'; }
    $fee=intdiv($one*10+9999,10000);
    $net=$one-$fee;
    if ($net<0 || ($net>0 && $held>intdiv(4294967295,$net))) { return 'REVIEW_REQUIRED'; }
    return acts_paper_exit_preview($rules,$cost,$net*$held);
}

/* Advisory read. No order placement; the same calculation is repeated under
 * wallet/account and plan locks in the existing settlement transaction. */
function acts_auto_exit_candidate($db,int $owner,string $pair,int $close): string
{
    $policy=acts_priced_market_policy($pair);
    if ($policy===null || ($rules=acts_paper_rule_current($db,$owner,$policy['quote']))===null) { return 'REVIEW_REQUIRED'; }
    $w=PricedWallet($db,$owner,$pair);
    $r=mysqli_fetch_assoc(mysqli_execute_query($db,"SELECT
        COALESCE(SUM(IF(side='buy',CAST(lots AS SIGNED),-CAST(lots AS SIGNED))),0) AS lots,
        COALESCE(SUM(IF(side='buy',CAST(notional_minor AS SIGNED)+fee_minor,-CAST(released_cost_minor AS SIGNED))),0) AS cost,
        COALESCE(SUM(IF(side='buy',-CAST(notional_minor AS SIGNED)-CAST(fee_minor AS SIGNED),
            CAST(notional_minor AS SIGNED)-CAST(fee_minor AS SIGNED))),0) AS cash_delta
        FROM app_priced_fill WHERE user=? AND pair=? AND status=4",[$owner,$pair]));
    $held=(int)$r['lots']; $cost=(int)$r['cost'];
    if ($w===null) { return ($held===0 && $cost===0 && (int)$r['cash_delta']===0)?'NO_POSITION':'REVIEW_REQUIRED'; }
    if (($principal=acts_priced_wallet_opening($w))===null||(int)$w['cash_minor']!==$principal+(int)$r['cash_delta'] || (int)$w['lots']!==$held) { return 'REVIEW_REQUIRED'; }
    return acts_auto_exit_threshold($rules,$held,$cost,$close);
}
