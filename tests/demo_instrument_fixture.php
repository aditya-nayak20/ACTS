<?php
declare(strict_types=1);
// Fictional metadata exclusively for test transport.
function demo_instrument_fixture(string $provider,string $symbol,string $mode):array
{
    if($mode==='unavailable'){return ['status'=>503,'body'=>''];}
    if($mode==='wrong_symbol'){$symbol='WRONGUSDT';}
    $r=$provider==='binance_testnet'?['symbols'=>[['symbol'=>$symbol,'baseAsset'=>substr($symbol,0,-4),'quoteAsset'=>'USDT',
        'status'=>'TRADING','isSpotTradingAllowed'=>true,'orderTypes'=>['LIMIT'],'filters'=>[
            ['filterType'=>'PRICE_FILTER','minPrice'=>'0.01','maxPrice'=>'1000000','tickSize'=>'0.01'],
            ['filterType'=>'LOT_SIZE','minQty'=>'0.0001','maxQty'=>'10','stepSize'=>'0.0001'],
            ['filterType'=>'NOTIONAL','minNotional'=>'10','maxNotional'=>'500'],
            ['filterType'=>'PERCENT_PRICE','multiplierDown'=>'0.8','multiplierUp'=>'1.2','avgPriceMins'=>5],
            ['filterType'=>'PERCENT_PRICE_BY_SIDE','bidMultiplierDown'=>'0.9','bidMultiplierUp'=>'1.1','askMultiplierDown'=>'0.1','askMultiplierUp'=>'10','avgPriceMins'=>5]]]]]:
        ['retCode'=>0,'result'=>['category'=>'spot','list'=>[['symbol'=>$symbol,'baseCoin'=>substr($symbol,0,-4),'quoteCoin'=>'USDT',
            'status'=>'Trading','lotSizeFilter'=>['basePrecision'=>'0.0001','minOrderQty'=>'0.0001','maxLimitOrderQty'=>'10',
                'minOrderAmt'=>'10','maxOrderAmt'=>'500'],'priceFilter'=>['tickSize'=>'0.01']]]]];
    $body=json_encode($r,JSON_THROW_ON_ERROR);
    if($mode==='tight_max'){$body=str_replace('"500"','"40"',$body);}
    return ['status'=>200,'body'=>$body];
}

function demo_price_band_fixture(string $provider,string $symbol,string $mode='good'):array
{
    if($mode==='band_unavailable'){return ['status'=>503,'body'=>''];}
    $ts=(int)floor(microtime(true)*1000);
    if($mode==='band_stale'){$ts-=11000;}
    if($mode==='band_future'){$ts+=11000;}
    if($mode==='band_wrong_symbol'){$symbol='WRONGUSDT';}
    $p=$mode==='band_low'?'40000':($mode==='sell_band_block'?'70000':'50000');
    $r=$provider==='binance_testnet'?['symbol'=>$symbol,'referencePrice'=>$mode==='band_null'?null:$p,'timestamp'=>$ts]:
        ['retCode'=>0,'result'=>['symbol'=>$symbol,'buyLmt'=>$mode==='band_null'?null:($mode==='band_low'?'40000':'55000'),
            'sellLmt'=>$mode==='sell_band_block'?'51000':'45000','ts'=>(string)$ts]];
    return ['status'=>200,'body'=>json_encode($r,JSON_THROW_ON_ERROR)];
}

function demo_fee_fixture(string $provider,string $symbol,string $mode='good'):array
{
    if($mode==='fee_unavailable'){return ['status'=>503,'body'=>''];}
    if($mode==='fee_wrong_symbol'){$symbol='WRONGUSDT';}
    $rate=$mode==='fee_high'?'0.06':($mode==='fee_negative'?'-0.001':'0.001');
    if($provider==='binance_testnet'){
        $r=['symbol'=>$symbol,'standardCommission'=>['maker'=>'0.0005','taker'=>$rate,'buyer'=>'0.0002','seller'=>'0.0003'],
            'specialCommission'=>['maker'=>'0','taker'=>'0.0001','buyer'=>'0.0001','seller'=>'0'],
            'taxCommission'=>['maker'=>'0','taker'=>'0.0001','buyer'=>'0.0001','seller'=>'0'],
            'discount'=>['enabledForAccount'=>$mode==='fee_discount','enabledForSymbol'=>true,'discountAsset'=>'BNB','discount'=>'0.25']];
        if($mode==='fee_missing'){unset($r['taxCommission']['buyer']);}
    }else{
        $ts=(int)floor(microtime(true)*1000);
        if($mode==='fee_stale'){$ts-=11000;}
        $r=['retCode'=>0,'result'=>['category'=>'spot','list'=>[['symbol'=>$symbol,'makerFeeRate'=>'0.0005','takerFeeRate'=>$rate]]],'time'=>$ts];
        if($mode==='fee_missing'){unset($r['result']['list'][0]['takerFeeRate']);}
    }
    return ['status'=>200,'body'=>json_encode($r,JSON_THROW_ON_ERROR)];
}

function demo_exit_book_fixture(string $provider,string $symbol,string $mode='hold'):array
{
    if($mode==='book_unavailable'){return ['status'=>503,'body'=>''];}
    if($mode==='wrong_symbol'){$symbol='WRONGUSDT';}
    $bid=match($mode){'sl'=>'46000','tp'=>'55000','off_tick'=>'50000.009',default=>'50000'};
    $ask=match($mode){'sl'=>'46000.01','tp'=>'55000.01','crossed'=>'49000',default=>'50000.01'};
    $qty=match($mode){'thin'=>'0.0001','partial_depth'=>'0.00055',default=>'0.01'};
    $ts=(int)floor(microtime(true)*1000);
    if($mode==='book_stale'){$ts-=11000;}
    if($mode==='book_future'){$ts+=11000;}
    $r=$provider==='binance_testnet'?['symbol'=>$symbol,'bidPrice'=>$bid,'bidQty'=>$qty,'askPrice'=>$ask,'askQty'=>'0.01']:
        ['retCode'=>0,'result'=>['s'=>$symbol,'b'=>[[$bid,$qty]],'a'=>[[$ask,'0.01']],'ts'=>$ts,'cts'=>$ts,'u'=>1,'seq'=>2]];
    return ['status'=>200,'body'=>json_encode($r,JSON_THROW_ON_ERROR)];
}
