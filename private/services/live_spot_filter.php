<?php
declare(strict_types=1);
require_once __DIR__.'/../adapters/coindcx_spot_filters.php';
require_once __DIR__.'/live_fixture_risk.php';
require_once __DIR__.'/market_data.php';

/* Selected exchange-specific pair only; rejects missing, duplicate or ambiguous rows. */
function acts_live_spot_filters(string $pair,array $reply):?array
{
    if(!acts_market_pair_valid($pair)||($reply['status']??null)!==200||!is_string($reply['body']??null)){return null;}
    try{$rows=acts_spot_lossless_json($reply['body'],4194304,350000);}catch(Throwable $e){return null;}
    if(!is_array($rows)||!array_is_list($rows)||count($rows)>10000){return null;}
    $selected=null;
    foreach($rows as $row){
        if(!$row instanceof stdClass){return null;}
        if(($row->pair??null)===$pair){if($selected!==null){return null;}$selected=$row;}
    }
    if($selected===null||($selected->status??null)!=='active'||!is_array($selected->order_types??null)||
        !in_array('limit_order',$selected->order_types,true)){return null;}
    [$ecode,$market]=explode('-',$pair,2);[$asset,$quote]=explode('_',$market,2);
    if($asset===$quote||($selected->ecode??null)!==$ecode||
        ($selected->target_currency_short_name??null)!==$asset||($selected->base_currency_short_name??null)!==$quote){return null;}
    $symbol=$selected->coindcx_name??null;
    if(!is_string($symbol)||$symbol!==$asset.$quote||($selected->symbol??null)!==$symbol){return null;}
    $filters=['pair'=>$pair,'symbol'=>$symbol,'quote'=>$quote];
    foreach(['base_currency_precision','target_currency_precision'] as $key){
        $p=$selected->{$key}??null;
        if(!is_string($p)||!preg_match('/\A[0-8]\z/',$p)){return null;}
        $filters[$key]=(int)$p;
    }
    foreach(['min_quantity','max_quantity','min_price','max_price','min_notional','step'] as $key){
        $v=acts_spot_decimal($selected->{$key}??null);
        if($v===null||acts_live_u(acts_live_contract_quantity($v))==='0'){return null;}
        $filters[$key]=$v;
    }
    if(acts_live_cmp(acts_live_contract_quantity($filters['min_quantity']),acts_live_contract_quantity($filters['max_quantity']))>0||
        acts_live_cmp(acts_live_contract_quantity($filters['min_price']),acts_live_contract_quantity($filters['max_price']))>0){return null;}
    return $filters;
}
function acts_live_spot_mod(string $n,string $step):?string
{
    $step=acts_live_u($step);if($step==='0'){return null;}$r='0';
    // Each next digit permits at most nine subtractions. No float or integer overflow.
    foreach(str_split(acts_live_u($n)) as $digit){
        $r=acts_live_u($r.$digit);
        while(acts_live_cmp($r,$step)>=0){$r=acts_live_sub($r,$step);}
    }return $r;
}
function acts_live_spot_filter_preview(string $pair,mixed $quantity,mixed $price,array $reply):array
{
    $result=static fn(string $reason,array $filters=[]):array=>[
        'reason'=>$reason,'filter_match'=>$reason==='PUBLIC_FILTERS_MATCH','filters'=>$filters,
        'execution_allowed'=>false,'live'=>false];
    $q=acts_live_contract_quantity($quantity);$p=acts_live_contract_quantity($price);
    if($q===null||$p===null||acts_live_u($q)==='0'||acts_live_u($p)==='0'||!acts_market_pair_valid($pair)){return $result('INVALID_INPUT');}
    $f=acts_live_spot_filters($pair,$reply);if($f===null){return $result('PUBLIC_FILTERS_UNVERIFIED');}
    if(acts_live_cmp($q,acts_live_contract_quantity($f['min_quantity']))<0||acts_live_cmp($q,acts_live_contract_quantity($f['max_quantity']))>0){return $result('QUANTITY_RANGE',$f);}
    if(acts_live_cmp($p,acts_live_contract_quantity($f['min_price']))<0||acts_live_cmp($p,acts_live_contract_quantity($f['max_price']))>0){return $result('PRICE_RANGE',$f);}
    $qStep='1'.str_repeat('0',8-$f['target_currency_precision']);$pStep='1'.str_repeat('0',8-$f['base_currency_precision']);
    if(acts_live_spot_mod($q,$qStep)!=='0'||acts_live_spot_mod($p,$pStep)!=='0'){return $result('DECIMAL_PRECISION',$f);}
    if(acts_live_spot_mod($q,acts_live_contract_quantity($f['step']))!=='0'){return $result('QUANTITY_INCREMENT',$f);}
    if(acts_live_cmp(acts_live_mul($q,$p),acts_live_q16(acts_live_contract_quantity($f['min_notional'])))<0){return $result('MINIMUM_NOTIONAL',$f);}
    return $result('PUBLIC_FILTERS_MATCH',$f);
}
