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
            ['filterType'=>'NOTIONAL','minNotional'=>'10','maxNotional'=>'500']]]]]:
        ['retCode'=>0,'result'=>['category'=>'spot','list'=>[['symbol'=>$symbol,'baseCoin'=>substr($symbol,0,-4),'quoteCoin'=>'USDT',
            'status'=>'Trading','lotSizeFilter'=>['basePrecision'=>'0.0001','minOrderQty'=>'0.0001','maxLimitOrderQty'=>'10',
                'minOrderAmt'=>'10','maxOrderAmt'=>'500'],'priceFilter'=>['tickSize'=>'0.01']]]]];
    $body=json_encode($r,JSON_THROW_ON_ERROR);
    if($mode==='tight_max'){$body=str_replace('"500"','"40"',$body);}
    return ['status'=>200,'body'=>$body];
}
