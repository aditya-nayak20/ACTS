<?php
declare(strict_types=1);
require_once __DIR__.'/demo_protection.php';
require_once __DIR__.'/demo_instrument.php';
require_once __DIR__.'/../models/demo_exit_observation.php';

// One best bid and its advertised base depth. Binance bookTicker has no
// exchange timestamp; only bounded local observation is claimed.
function acts_demo_exit_book(string $provider,string $symbol,array $reply,int $nowMs):?array
{
    if(!acts_demo_provider($provider)||!acts_demo_symbol($symbol)||($reply['status']??null)!==200||
        !is_string($reply['body']??null)||$nowMs<1000000000000){return null;}
    try{$r=acts_spot_lossless_json($reply['body'],65536,10000);}catch(Throwable $e){return null;}
    if(!$r instanceof stdClass){return null;}
    $source=null;
    if($provider==='binance_testnet'){
        if(isset($r->code)||($r->symbol??null)!==$symbol){return null;}
        [$b,$bq,$a,$aq]=[$r->bidPrice??null,$r->bidQty??null,$r->askPrice??null,$r->askQty??null];
    }else{
        if(($r->retCode??null)!=='0'||!($r->result??null) instanceof stdClass||($r->result->s??null)!==$symbol){return null;}
        $x=$r->result;
        if(!is_array($x->b??null)||count($x->b)!==1||!is_array($x->a??null)||count($x->a)!==1||
            !is_array($x->b[0])||count($x->b[0])!==2||!is_array($x->a[0])||count($x->a[0])!==2){return null;}
        foreach(['ts','cts'] as $f){
            $t=$x->$f??null;
            if(!is_string($t)||!preg_match('/\A[1-9][0-9]{12}\z/',$t)||(int)$t>$nowMs||$nowMs-(int)$t>10000){return null;}
        }
        if((int)$x->cts>(int)$x->ts){return null;}
        $source=(int)$x->cts;[$b,$bq]=$x->b[0];[$a,$aq]=$x->a[0];
    }
    $p=acts_demo_instrument_decimal($b);$qty=acts_demo_instrument_decimal($bq);$ask=acts_demo_instrument_decimal($a);$askQty=acts_demo_instrument_decimal($aq);
    if($p===null||$qty===null||$ask===null||$askQty===null||acts_live_u($p)==='0'||acts_live_u($qty)==='0'||acts_live_u($askQty)==='0'||
        acts_live_cmp($p,$ask)>=0){return null;}
    return ['bid_price'=>acts_demo_fill_decimal($p,8),'bid_quantity'=>acts_demo_fill_decimal($qty,8),'source_ms'=>$source];
}

// Only oldest remaining FIFO lot. No assumption that a later lot can be
// exited ahead of earlier exposure. Gross floors and full fee rounds UP.
function acts_demo_exit_valuation(array $lot,array $book,array $fee,array $balances,string $symbol):array
{
    $deny=static fn(string $state):array=>['state'=>$state,'execution_allowed'=>false,'live'=>false];
    $qty=acts_demo_fill_units($lot['open_quantity']??null);$cost=acts_demo_fill_units($lot['open_cost']??null);
    $bid=acts_demo_fill_units($book['bid_price']??null);$depth=acts_demo_fill_units($book['bid_quantity']??null);
    $free=acts_demo_fill_units($balances[substr($symbol,0,-4)]??'0');$r=$lot['frozen_rule']??null;
    if($qty===null||$cost===null||$bid===null||$depth===null||$free===null||!is_array($r)||
        acts_live_u($qty)==='0'||acts_live_u($cost)==='0'||acts_live_u($bid)==='0'||
        !is_int($r['stop_loss_bps']??null)||!is_int($r['take_profit_bps']??null)||
        $r['stop_loss_bps']<1||$r['stop_loss_bps']>10000||$r['take_profit_bps']<1||$r['take_profit_bps']>10000||
        ($fee['expected_fee_asset']??null)!=='USDT'||!preg_match('/\A[0-9]{1,8}\z/',$fee['rate_units']??'')){return $deny('EXIT_VALUATION_REVIEW_REQUIRED');}
    if(acts_live_cmp($qty,$free)>0){return $deny('FREE_BASE_INSUFFICIENT');}
    if(acts_live_cmp($qty,$depth)>0){return $deny('BID_DEPTH_INSUFFICIENT');}
    $gross16=acts_live_mul($qty,$bid);
    $gross8=acts_live_u(substr(str_pad($gross16,9,'0',STR_PAD_LEFT),0,-8));
    $fee8=acts_demo_fee_ceil(acts_live_mul($gross16,$fee['rate_units']),16);
    $net=acts_live_sub($gross8,$fee8);
    if($net===null||$net==='0'){return $deny('EXIT_VALUATION_REVIEW_REQUIRED');}
    $value=acts_live_mul($net,'10000');$stop=acts_live_mul($cost,(string)(10000-$r['stop_loss_bps']));
    $target=acts_live_mul($cost,(string)(10000+$r['take_profit_bps']));
    $decision=acts_live_cmp($value,$stop)<=0?'STOP_LOSS_THRESHOLD':(acts_live_cmp($value,$target)>=0?'TAKE_PROFIT_THRESHOLD':'HOLD_THRESHOLD_NOT_REACHED');
    return $deny($decision)+['quantity'=>$lot['open_quantity'],'bid_price'=>$book['bid_price'],'bid_quantity'=>$book['bid_quantity'],
        'gross_quote'=>acts_demo_fill_decimal($gross8,8),'fee_quote_ceiling'=>acts_demo_fill_decimal($fee8,8),'net_quote'=>acts_demo_fill_decimal($net,8),
        'stop_value'=>acts_demo_fill_decimal($stop,12),'target_value'=>acts_demo_fill_decimal($target,12)];
}
// Preview only: cap at oldest FIFO lot, visible bid depth, matched free
// base, provider max quantity and max notional. Never round quantity UP or
// skip to a newer lot; residual dust is explicitly reported.
function acts_demo_exit_candidate(array $lot,array $book,array $fee,array $balances,string $symbol,array $filters,array $bands):array
{
    $deny=static fn(string $state):array=>['state'=>$state,'execution_allowed'=>false,'live'=>false];
    $qty=acts_demo_fill_units($lot['open_quantity']??null);$cost=acts_demo_fill_units($lot['open_cost']??null);
    $bid=acts_demo_fill_units($book['bid_price']??null);$depth=acts_demo_fill_units($book['bid_quantity']??null);
    $free=acts_demo_fill_units($balances[substr($symbol,0,-4)]??'0');
    if($qty===null||$cost===null||$bid===null||$depth===null||$free===null||acts_live_u($qty)==='0'||
        acts_live_u($cost)==='0'||acts_live_u($bid)==='0'){return $deny('EXIT_VALUATION_REVIEW_REQUIRED');}
    $pRemainder=acts_live_spot_mod($bid,$filters['price_step']);if($pRemainder===null){return $deny('EXIT_FILTER_REVIEW_REQUIRED');}
    $p=acts_live_sub($bid,$pRemainder);
    if($p===null||$p==='0'){return $deny('EXIT_PRICE_ROUNDING_REVIEW_REQUIRED');}
    $price=acts_demo_fill_decimal($p,8);
    if(acts_demo_band_match($bands,$price)!=='INSTRUMENT_AND_PRICE_BANDS_MATCH'){return $deny('SELL_PRICE_BAND_RANGE');}
    $available=acts_live_u($qty);
    foreach([$free,$depth,$filters['quantity_max']] as $bound){if(acts_live_cmp($bound,$available)<0){$available=acts_live_u($bound);}}
    if($filters['notional_max']!==null){
        // maxNotional (8dp)/price (8dp), convert to base 8dp without float.
        $maxQty=acts_demo_pnl_div(acts_live_q16($filters['notional_max']),$p);
        if($maxQty===null){return $deny('EXIT_FILTER_REVIEW_REQUIRED');}
        if(acts_live_cmp($maxQty,$available)<0){$available=$maxQty;}
    }
    $rem=acts_live_spot_mod($available,$filters['quantity_step']);if($rem===null){return $deny('EXIT_FILTER_REVIEW_REQUIRED');}
    $take=acts_live_sub($available,$rem);
    if($take===null||$take==='0'){return $deny('SELL_DUST_OR_DEPTH_REVIEW_REQUIRED');}
    $candidateQty=acts_demo_fill_decimal($take,8);
    $match=acts_demo_instrument_match($filters,$candidateQty,$price);
    if($match!=='INSTRUMENT_BASIC_FILTERS_MATCH'){return $deny('SELL_'.$match);}
    $partCost=acts_demo_pnl_div(acts_live_mul($cost,$take),$qty);
    if($partCost===null||$partCost==='0'){return $deny('EXIT_COST_ALLOCATION_REVIEW_REQUIRED');}
    $residual=acts_live_sub($qty,$take);$residualCost=acts_live_sub($cost,$partCost);
    if($residual===null||$residualCost===null){return $deny('EXIT_COST_ALLOCATION_REVIEW_REQUIRED');}
    $selected=array_replace($lot,['open_quantity'=>$candidateQty,'open_cost'=>acts_demo_fill_decimal($partCost,8)]);
    $valuation=acts_demo_exit_valuation($selected,array_replace($book,['bid_price'=>$price]),$fee,$balances,$symbol);
    if(!in_array($valuation['state'],['STOP_LOSS_THRESHOLD','TAKE_PROFIT_THRESHOLD','HOLD_THRESHOLD_NOT_REACHED'],true)){return $valuation;}
    $dust=false;
    if($residual!=='0'){
        $rr=acts_live_spot_mod($residual,$filters['quantity_step']);
        $tradable=$rr===null?null:acts_live_sub($residual,$rr);
        $dust=$tradable===null||$tradable==='0'||($filters['quantity_min']!==null&&acts_live_cmp($tradable,$filters['quantity_min'])<0)||
            acts_live_cmp(acts_live_mul($tradable,$p),acts_live_q16($filters['notional_min']))<0;
    }
    $valuation['bid_price']=$book['bid_price']; // raw bid separate from conservative limit used for net
    return $valuation+['limit_price'=>$price,'oldest_lot_quantity'=>$lot['open_quantity'],'allocated_cost'=>acts_demo_fill_decimal($partCost,8),
        'residual_quantity'=>acts_demo_fill_decimal($residual,8),'residual_cost'=>acts_demo_fill_decimal($residualCost,8),
        'residual_dust_at_observed_limit'=>$dust,'candidate_filters_verified'=>true];
}
function acts_demo_exit_observation_verify(?array $row,int $owner,string $provider,string $symbol,string $digest,int $nowMs,bool $requireV2=false):?array
{
    if($row===null||(int)$row['user']!==$owner||(int)$row['by']!==$owner||(int)$row['status']!==1||
        $row['provider']!==$provider||$row['symbol']!==$symbol||$row['key_digest']!==$digest||
        !is_string($row['evidence_body']??null)||strlen($row['evidence_body'])>524288||
        !hash_equals($row['evidence_sha256'],hash('sha256',$row['evidence_body']))){return null;}
    try{$x=json_decode($row['evidence_body'],true,32,JSON_THROW_ON_ERROR);}catch(Throwable $e){return null;}
    $v2=in_array($x['version']??null,['demo_exit_observation_v2','demo_exit_observation_v3'],true);
    if(($requireV2&&!$v2)||(!$v2&&($x['version']??null)!=='demo_exit_observation_v1')||($x['owner']??null)!==$owner||($x['provider']??null)!==$provider||
        ($x['symbol']??null)!==$symbol||($x['key_digest']??null)!==$digest||
        !is_string($x['opening_sha256']??null)||!is_string($x['history_sha256']??null)||
        !is_array($x['lot']??null)||!is_array($x['balances']??null)||!is_string($x['fee_body']??null)||!is_string($x['book_body']??null)||
        !is_int($x['account_ms']??null)||!is_int($x['fee_ms']??null)||!is_int($x['book_ms']??null)||
        $x['account_ms']>$x['fee_ms']||$x['fee_ms']>$x['book_ms']||$x['book_ms']!==(int)$row['observed_ms']||
        $x['book_ms']>$nowMs||$nowMs-$x['account_ms']>15000||$nowMs-$x['fee_ms']>10000||$nowMs-$x['book_ms']>10000){return null;}
    $bookReply=['status'=>200,'body'=>$x['book_body']];$feeReply=['status'=>200,'body'=>$x['fee_body']];
    if(acts_demo_exit_book($provider,$symbol,$bookReply,$x['book_ms'])===null||
        acts_demo_fee_rate($provider,$symbol,$feeReply,$x['fee_ms'],'sell')===null){return null;}
    $book=acts_demo_exit_book($provider,$symbol,$bookReply,$nowMs);$fee=acts_demo_fee_rate($provider,$symbol,$feeReply,$nowMs,'sell');
    if($book===null||$fee===null){return null;}
    if($v2){
        if(!is_string($x['metadata_body']??null)||!is_string($x['band_body']??null)||!is_int($x['metadata_ms']??null)||!is_int($x['band_ms']??null)||
            $x['account_ms']>$x['metadata_ms']||$x['metadata_ms']>$x['fee_ms']||$x['fee_ms']>$x['band_ms']||$x['band_ms']>$x['book_ms']||
            $nowMs-$x['metadata_ms']>15000||$nowMs-$x['band_ms']>10000){return null;}
        $metadata=['status'=>200,'body'=>$x['metadata_body']];$band=['status'=>200,'body'=>$x['band_body']];
        $filters=acts_demo_instrument_filters($provider,$symbol,$metadata);
        $bounds=acts_demo_band_bounds($provider,$symbol,$x['metadata_body'],$band,$nowMs,'sell');
        if($filters===null||$bounds===null||acts_demo_band_bounds($provider,$symbol,$x['metadata_body'],$band,$x['band_ms'],'sell')===null){return null;}
        $v=acts_demo_exit_candidate($x['lot'],$book,$fee,$x['balances'],$symbol,$filters,$bounds);
    }else{$v=acts_demo_exit_valuation($x['lot'],$book,$fee,$x['balances'],$symbol);}
    return $v===($x['valuation']??null)&&$v['state']===$row['decision']?$v:null;
}

// Read-only exchange observation + append-only DB evidence. No submit route.
// An authenticated local operator must call this; no scheduler or automatic execution.
function acts_demo_exit_observe($db,array $session,string $provider,string $symbol,?callable $fixture=null):array
{
    $deny=static fn(string $state):array=>['state'=>$state,'execution_allowed'=>false,'live'=>false];
    $env=getenv('ACTS_ENV');$owner=$session['acts_user_id']??0;
    if(PHP_SAPI!=='cli'||!is_int($owner)||$owner<1||!acts_demo_provider($provider)||!acts_demo_symbol($symbol)||
        !in_array($env,['local','test'],true)||($env==='test')!==($fixture!==null)||getenv('ACTS_ENABLE_DEMO_EXCHANGES')!=='1'||
        acts_api_source()!=='database'||!acts_can($db,$session,'admin.status.view')||!acts_can($db,$session,'risk.control')){return $deny('DISABLED_OR_DENIED');}
    $name=(string)mysqli_fetch_row(mysqli_query($db,'SELECT DATABASE()'))[0];
    $lock='acts_demo_'.substr(hash('sha256',$name.':'.$provider),0,40);
    if((int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT GET_LOCK(?,0)',[$lock]))[0]!==1){return $deny('BUSY');}
    try{
        $profile=ApiProfile($db,$provider);
        $keys=acts_api_credentials($provider);if($keys===null||$profile===null||(int)$profile['status']!==1){return $deny('DEMO_PROFILE_NOT_CONFIGURED');}
        $digest=hash('sha256',$provider.':'.$keys['key']);
        $position=acts_demo_protection_positions($db,$session,$provider,$symbol);
        if($position['state']!=='PROTECTION_LOTS_VERIFIED'){return $deny($position['state']);}
        $lot=$position['lots'][0];
        $b=DemoWalletBaseline($db,$owner,$provider,$digest);
        if($b===null||!acts_demo_wallet_scope_exclusive($db,$owner,$provider,$digest)){return $deny('ACCOUNT_SCOPE_REVIEW_REQUIRED');}
        $history=acts_demo_wallet_history($db,$owner,$provider,$digest,$b,true,$symbol);
        if($history['state']!=='EXPECTED_BALANCES_VERIFIED'||$history['history_sha256']!==$position['history_sha256']){return $deny('POSITION_EVIDENCE_REVIEW_REQUIRED');}
        $started=hrtime(true);$send=$fixture??'acts_demo_http';
        $account=$send($provider,'account',[],$keys);$accountAt=(int)floor(microtime(true)*1000);
        $bal=acts_demo_wallet_snapshot($provider,$account);
        if(!acts_demo_account_verified($provider,$account)||$bal===null||acts_demo_wallet_compare($history['expected'],$bal)!==[]){return $deny('ACCOUNT_BALANCE_REVIEW_REQUIRED');}
        $metadata=$fixture===null?acts_demo_instrument_read($provider,$symbol):$fixture($provider,'instrument',['symbol'=>$symbol],[]);
        $metaAt=(int)floor(microtime(true)*1000);$filters=acts_demo_instrument_filters($provider,$symbol,$metadata);
        if($filters===null){return $deny('SELL_METADATA_REVIEW_REQUIRED');}
        $fee=$send($provider,'fee',['symbol'=>$symbol],$keys);$feeAt=(int)floor(microtime(true)*1000);
        $rate=acts_demo_fee_rate($provider,$symbol,$fee,$feeAt,'sell');
        if($rate===null){return $deny('FEE_REVIEW_REQUIRED');}
        $band=$fixture===null?acts_demo_instrument_read($provider,$symbol,true):$fixture($provider,'price_band',['symbol'=>$symbol],[]);
        $bandAt=(int)floor(microtime(true)*1000);
        $bounds=acts_demo_band_bounds($provider,$symbol,$metadata['body'],$band,$bandAt,'sell');
        if($bounds===null){return $deny('SELL_BAND_REVIEW_REQUIRED');}
        $book=$fixture===null?acts_demo_instrument_read($provider,$symbol,false,true):$fixture($provider,'exit_book',['symbol'=>$symbol],[]);
        $bookAt=(int)floor(microtime(true)*1000);$best=acts_demo_exit_book($provider,$symbol,$book,$bookAt);
        if($best===null){return $deny('BOOK_REVIEW_REQUIRED');}
        $after=acts_api_credentials($provider);
        if($after===null||ApiProfile($db,$provider)!==$profile||!hash_equals($keys['key'],$after['key'])||!hash_equals($keys['secret'],$after['secret'])||
            !acts_demo_account_observation_fresh($started,hrtime(true))||$bookAt-$feeAt>10000||$bookAt-$bandAt>10000||
            acts_demo_protection_positions($db,$session,$provider,$symbol)!==$position||
            DemoWalletBaseline($db,$owner,$provider,$digest)!==$b){return $deny('EXIT_EVIDENCE_CHANGED_REVIEW_REQUIRED');}
        $v=acts_demo_exit_candidate($lot,$best,$rate,$bal,$symbol,$filters,$bounds);
        if(!in_array($v['state'],['STOP_LOSS_THRESHOLD','TAKE_PROFIT_THRESHOLD','HOLD_THRESHOLD_NOT_REACHED'],true)){return $v;}
        $body=json_encode(['version'=>'demo_exit_observation_v3','profile_id'=>(int)$profile['id'],'profile_revision'=>(int)$profile['profile_revision'],
            'profile_seal_sha256'=>hash('sha256',$profile['encrypted_credentials']),'owner'=>$owner,'provider'=>$provider,'symbol'=>$symbol,'key_digest'=>$digest,
            'opening_sha256'=>$position['opening_sha256'],'history_sha256'=>$position['history_sha256'],'lot'=>$lot,'balances'=>$bal,
            'account_ms'=>$accountAt,'metadata_ms'=>$metaAt,'fee_ms'=>$feeAt,'band_ms'=>$bandAt,'book_ms'=>$bookAt,
            'metadata_body'=>$metadata['body'],'band_body'=>$band['body'],'fee_body'=>$fee['body'],'book_body'=>$book['body'],'valuation'=>$v],JSON_THROW_ON_ERROR);
        $sha=hash('sha256',$body);$id=DemoExitObservationNew($db,$owner,$provider,$symbol,$digest,$bookAt,$v['state'],$body,$sha);
        $row=DemoExitObservation($db,$owner,$id);
        if($id<1||!acts_demo_account_observation_fresh($started,hrtime(true))||
            acts_demo_exit_observation_verify($row,$owner,$provider,$symbol,$digest,(int)floor(microtime(true)*1000),true)===null){return $deny('SAVED_EXIT_EVIDENCE_REVIEW_REQUIRED');}
        return $v+['observation_id'=>$id,'buy_order_id'=>$lot['buy_order_id']];
    }catch(Throwable $e){return $deny('EXIT_OBSERVATION_REVIEW_REQUIRED');}
    finally{mysqli_execute_query($db,'SELECT RELEASE_LOCK(?)',[$lock]);}
}
