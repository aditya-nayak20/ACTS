<?php
declare(strict_types=1);
require_once __DIR__.'/live_fixture_risk.php';
require_once __DIR__.'/../adapters/coindcx_spot_fixture.php';

// Exact positive/zero fractions at scale 8. Reject rebates and unsupported precision.
function acts_demo_fee_units(mixed $v):?string
{
    if(!is_string($v)||!preg_match('/\A(?:0|1)(?:\.[0-9]{1,32})?\z/',$v)){return null;}
    if(str_contains($v,'.')){$v=rtrim(rtrim($v,'0'),'.');}
    $u=acts_live_contract_quantity($v);
    return $u!==null&&acts_live_cmp($u,'100000000')<0?acts_live_u($u):null;
}
function acts_demo_fee_rate(string $provider,string $symbol,array $reply,int $nowMs,string $side='buy'):?array
{
    if(!in_array($side,['buy','sell'],true)||!acts_demo_provider($provider)||!acts_demo_symbol($symbol)||($reply['status']??null)!==200||!is_string($reply['body']??null)){return null;}
    try{$r=acts_spot_lossless_json($reply['body'],65536,10000);}catch(Throwable $e){return null;}
    if(!$r instanceof stdClass){return null;}
    if($provider==='binance_testnet'){
        if(isset($r->code)||($r->symbol??null)!==$symbol||!($r->discount??null) instanceof stdClass){return null;}
        $d=$r->discount;
        if(!is_bool($d->enabledForAccount??null)||!is_bool($d->enabledForSymbol??null)||
            ($d->enabledForAccount&&$d->enabledForSymbol)){return null;}
        // Standard, special and tax all charge the maker/taker plus the relevant side component.
        $maker='0';$taker='0';
        foreach(['standardCommission','specialCommission','taxCommission'] as $key){
            $x=$r->$key??null;if(!$x instanceof stdClass){return null;}
            $m=acts_demo_fee_units($x->maker??null);$t=acts_demo_fee_units($x->taker??null);$b=acts_demo_fee_units($side==='buy'?($x->buyer??null):($x->seller??null));
            if($m===null||$t===null||$b===null){return null;}
            $maker=acts_live_add($maker,acts_live_add($m,$b));$taker=acts_live_add($taker,acts_live_add($t,$b));
        }
        // Binance response does not provide source timestamp. Freshness is
        // the measured authenticated request/response observation, not a server-time claim.
    }else{
        if(($r->retCode??null)!=='0'||!($r->result??null) instanceof stdClass||($r->result->category??null)!=='spot'||
            !is_array($r->result->list??null)||count($r->result->list)!==1||!($x=$r->result->list[0]) instanceof stdClass||
            ($x->symbol??null)!==$symbol){return null;}
        $ts=$r->time??null;
        if(!is_string($ts)||!preg_match('/\A[1-9][0-9]{12}\z/',$ts)||(int)$ts>$nowMs||$nowMs-(int)$ts>10000){return null;}
        $maker=acts_demo_fee_units($x->makerFeeRate??null);$taker=acts_demo_fee_units($x->takerFeeRate??null);
        if($maker===null||$taker===null){return null;}
    }
    $max=acts_live_cmp($maker,$taker)>=0?$maker:$taker;
    if(acts_live_cmp($max,'100000000')>=0){return null;}
    // Normal spot BUY fee is acquired base asset; quote-equivalent headroom
    // is intentionally conservative. Final currency/actual amount remains fill evidence.
    return ['rate_units'=>$max,'expected_fee_asset'=>$side==='buy'?substr($symbol,0,-4):'USDT','reserve_asset'=>'USDT'];
}
function acts_demo_fee_ceil(string $units,int $drop):string
{
    $units=str_pad(acts_live_u($units),$drop+1,'0',STR_PAD_LEFT);
    $high=acts_live_u(substr($units,0,-$drop));$tail=acts_live_u(substr($units,-$drop));
    return $tail==='0'?$high:acts_live_add($high,'1');
}
function acts_demo_fee_reserve(array $fee,mixed $quantity,mixed $price,string $free):?array
{
    $q=acts_live_contract_quantity($quantity);$p=acts_live_contract_quantity($price);
    if($q===null||$p===null||acts_live_u($q)==='0'||acts_live_u($p)==='0'||
        !preg_match('/\A[0-9]{1,24}\z/',$free)||!preg_match('/\A[0-9]{1,8}\z/',$fee['rate_units']??'')){return null;}
    $rate=$fee['rate_units'];$notional=acts_live_mul($q,$p);
    // Quote debit and full undiscounted fee-equivalent conservatively round
    // UP to 8-decimal accounting units. Check positive acquired base after fee.
    $quote=acts_demo_fee_ceil($notional,8);
    $feeQuote=acts_demo_fee_ceil(acts_live_mul($notional,$rate),16);
    $baseFee=acts_demo_fee_ceil(acts_live_mul($q,$rate),8);
    if(acts_live_cmp($baseFee,$q)>=0){return null;}
    return ['quote_units'=>$quote,'fee_quote_units'=>$feeQuote,'base_fee_units'=>$baseFee,
        'required_quote_units'=>acts_live_add($quote,$feeQuote),'within_free'=>acts_live_cmp(acts_live_add($quote,$feeQuote),$free)<0];
}
