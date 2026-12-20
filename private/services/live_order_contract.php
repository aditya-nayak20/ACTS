<?php
declare(strict_types=1);

/*
 * Offline CoinDCX spot order lifecycle contract.
 * No signing, transport, credentials, database writes or execution.
 * All quantities are normalized decimal strings, never floating point.
 */
function acts_live_contract_quantity(mixed $value): ?string
{
    if (!is_string($value) || !preg_match('/\A(?:0|[1-9][0-9]{0,15})(?:\.[0-9]{1,8})?\z/', $value)) {
        return null;
    }
    [$whole,$fraction]=array_pad(explode('.',$value,2),2,'');
    return str_pad($whole,16,'0',STR_PAD_LEFT).str_pad($fraction,8,'0');
}

function acts_live_contract_client_id(mixed $value): bool
{
    return is_string($value) && preg_match('/\Aacts-[a-f0-9]{32}\z/',$value)===1;
}

/* Requires the same locally recorded order intent for every status observation. */
function acts_live_contract_observation(array $intent,array $observation): ?array
{
    $client=$intent['client_order_id']??null;
    $market=$intent['market']??null;
    $side=$intent['side']??null;
    $total=acts_live_contract_quantity($intent['total_quantity']??null);
    $price=acts_live_contract_quantity($intent['price_per_unit']??null);
    if (!acts_live_contract_client_id($client) || !is_string($market) ||
        !preg_match('/\A[A-Z0-9]{2,30}(?:INR|USDT)\z/',$market) ||
        !in_array($side,['buy','sell'],true) || $total===null || $total===str_repeat('0',24) ||
        $price===null || $price===str_repeat('0',24)) { return null; }
    if (($observation['client_order_id']??null)!==$client || ($observation['market']??null)!==$market ||
        ($observation['side']??null)!==$side || ($observation['order_type']??null)!=='limit_order' ||
        acts_live_contract_quantity($observation['total_quantity']??null)!==$total ||
        acts_live_contract_quantity($observation['price_per_unit']??null)!==$price) { return null; }
    $id=$observation['id']??null;
    $status=$observation['status']??null;
    $remaining=acts_live_contract_quantity($observation['remaining_quantity']??null);
    $updated=$observation['updated_at']??null;
    $zero=str_repeat('0',24);
    if (!is_string($id) || !preg_match('/\A[1-9][0-9]{0,30}\z/',$id) ||
        $remaining===null || strcmp($remaining,$total)>0 || !is_int($updated) || $updated<1) { return null; }
    $unfilled=$remaining===$total;
    $full=$remaining===$zero;
    $partial=!$unfilled && !$full;
    $valid=match($status) {
        'init','open','rejected' => $unfilled,
        'partially_filled','partially_cancelled' => $partial,
        'filled' => $full,
        // Some exchanges zero remaining quantity after cancellation; refuse that
        // ambiguity until independently matched against trade records.
        'cancelled' => !$full,
        default => false,
    };
    if (!$valid) { return null; }
    return ['client_order_id'=>$client,'id'=>$id,'market'=>$market,'side'=>$side,'status'=>$status,
        'total'=>$total,'limit_price'=>$price,'remaining'=>$remaining,'updated_at'=>$updated];
}

/* Never treat a missing answer or HTTP failure as a rejected order. */
function acts_live_contract_reconcile(array $intent,?array $previous,?array $observation): array
{
    $failure=['state'=>'REVIEW_REQUIRED','observation'=>$previous,'retry_allowed'=>false,'execution_allowed'=>false];
    if ($observation===null) { return $failure; }
    $next=acts_live_contract_observation($intent,$observation);
    if ($next===null) { return $failure; }
    $terminal=['filled','partially_cancelled','cancelled','rejected'];
    if ($previous!==null) {
        if (($previous['client_order_id']??null)!==$next['client_order_id'] ||
            ($previous['id']??null)!==$next['id'] || ($previous['market']??null)!==$next['market'] ||
            ($previous['side']??null)!==$next['side'] || ($previous['total']??null)!==$next['total'] ||
            ($previous['limit_price']??null)!==$next['limit_price'] ||
            !is_string($previous['remaining']??null) || !is_int($previous['updated_at']??null) ||
            strcmp($next['remaining'],$previous['remaining'])>0 ||
            $next['updated_at']<$previous['updated_at']) { return $failure; }
        if ($next['updated_at']===$previous['updated_at'] && $next!==$previous) { return $failure; }
        if (in_array($previous['status']??null,$terminal,true) &&
            ($next['status']!==$previous['status'] || $next['remaining']!==$previous['remaining'])) { return $failure; }
        $allowed=match($previous['status']??null) {
            'init'=>['init','open','partially_filled','filled','partially_cancelled','cancelled','rejected'],
            'open'=>['open','partially_filled','filled','partially_cancelled','cancelled'],
            'partially_filled'=>['partially_filled','filled','partially_cancelled','cancelled'],
            'filled','partially_cancelled','cancelled','rejected'=>[$previous['status']],
            default=>[],
        };
        if (!in_array($next['status'],$allowed,true)) { return $failure; }
    }
    return ['state'=>in_array($next['status'],$terminal,true)?'TERMINAL_NEEDS_LEDGER_REVIEW':'EXCHANGE_OPEN',
        'observation'=>$next,'retry_allowed'=>false,'execution_allowed'=>false];
}
