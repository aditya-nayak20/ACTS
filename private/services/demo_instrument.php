<?php
declare(strict_types=1);
require_once __DIR__.'/../adapters/demo_instrument.php';
require_once __DIR__.'/live_spot_filter.php';
require_once __DIR__.'/demo_wallet_reconciliation.php';
require_once __DIR__.'/../models/demo_instrument_evidence.php';
require_once __DIR__.'/../models/demo_auto_plan.php';
require_once __DIR__.'/demo_fee.php';

// Exact fixed-scale strings; recognize trailing zeros, never truncate significant digits.
function acts_demo_instrument_decimal(mixed $v):?string
{
    if(!is_string($v)||!preg_match('/\A(?:0|[1-9][0-9]{0,15})(?:\.[0-9]{1,32})?\z/',$v)){return null;}
    if(str_contains($v,'.')){$v=rtrim(rtrim($v,'0'),'.');}
    return acts_live_contract_quantity($v);
}
function acts_demo_instrument_filters(string $provider,string $symbol,array $reply):?array
{
    if(!acts_demo_provider($provider)||!acts_demo_symbol($symbol)||($reply['status']??null)!==200||!is_string($reply['body']??null)){return null;}
    try{$r=acts_spot_lossless_json($reply['body'],65536,10000);}catch(Throwable $e){return null;}
    if(!$r instanceof stdClass){return null;}
    if($provider==='binance_testnet'){
        $rows=$r->symbols??null;
        if(isset($r->code)||!is_array($rows)||count($rows)!==1||!($s=$rows[0]) instanceof stdClass||
            ($s->symbol??null)!==$symbol||($s->status??null)!=='TRADING'||($s->isSpotTradingAllowed??null)!==true||
            ($s->baseAsset??null)!==substr($symbol,0,-4)||($s->quoteAsset??null)!=='USDT'||
            !is_array($s->orderTypes??null)||!in_array('LIMIT',$s->orderTypes,true)||!is_array($s->filters??null)){return null;}
        $filters=[];
        foreach($s->filters as $x){
            if(!$x instanceof stdClass||!is_string($x->filterType??null)||isset($filters[$x->filterType])){return null;}
            $filters[$x->filterType]=$x;
        }
        $p=$filters['PRICE_FILTER']??null;$q=$filters['LOT_SIZE']??null;
        if($p===null||$q===null||(!isset($filters['MIN_NOTIONAL'])&&!isset($filters['NOTIONAL']))){return null;}
        $mn=[];foreach(['MIN_NOTIONAL','NOTIONAL'] as $k){if(isset($filters[$k])){$mn[]=$filters[$k]->minNotional??null;}}
        $raw=['price_step'=>$p->tickSize??null,'price_min'=>$p->minPrice??null,'price_max'=>$p->maxPrice??null,
            'quantity_step'=>$q->stepSize??null,'quantity_min'=>$q->minQty??null,'quantity_max'=>$q->maxQty??null,
            'notional_min'=>$mn[0],'notional_max'=>$filters['NOTIONAL']->maxNotional??null];
        if(count($mn)===2){
            $a=acts_demo_instrument_decimal($mn[0]);$b=acts_demo_instrument_decimal($mn[1]);
            if($a===null||$b===null){return null;}$raw['notional_min']=acts_live_cmp($a,$b)>=0?$mn[0]:$mn[1];
        }
        if(isset($filters['NOTIONAL'])&&$raw['notional_max']===null){return null;}
    }else{
        if(($r->retCode??null)!=='0'||!($r->result??null) instanceof stdClass||($r->result->category??null)!=='spot'||
            !is_array($rows=$r->result->list??null)||count($rows)!==1||!($s=$rows[0]) instanceof stdClass||
            ($s->symbol??null)!==$symbol||($s->status??null)!=='Trading'||($s->baseCoin??null)!==substr($symbol,0,-4)||
            ($s->quoteCoin??null)!=='USDT'||!($s->lotSizeFilter??null) instanceof stdClass||!($s->priceFilter??null) instanceof stdClass){return null;}
        $q=$s->lotSizeFilter;$p=$s->priceFilter;
        // Current Bybit spec uses minOrderAmt and maxLimitOrderQty; never substitute market/post-only limit.
        $raw=['price_step'=>$p->tickSize??null,'price_min'=>null,'price_max'=>null,
            'quantity_step'=>$q->basePrecision??null,'quantity_min'=>$q->minOrderQty??null,'quantity_max'=>$q->maxLimitOrderQty??null,
            'notional_min'=>$q->minOrderAmt??null,'notional_max'=>$q->maxOrderAmt??null];
    }
    $out=[];
    foreach($raw as $k=>$v){
        // Unpublished Bybit price ranges / deprecated caps are not invented.
        if($v===null&&in_array($k,['price_min','price_max','notional_max','quantity_min'],true)&&
            ($provider==='bybit_demo'||$k==='notional_max')){$out[$k]=null;continue;}
        $n=acts_demo_instrument_decimal($v);
        if($n===null){return null;}
        if(acts_live_u($n)==='0'){
            if($provider==='binance_testnet'&&in_array($k,['price_min','price_max'],true)){$out[$k]=null;continue;}
            return null;
        }
        $out[$k]=$n;
    }
    foreach(['price','quantity','notional'] as $k){
        if($out[$k.'_min']!==null&&$out[$k.'_max']!==null&&acts_live_cmp($out[$k.'_min'],$out[$k.'_max'])>0){return null;}
    }
    return $out;
}
function acts_demo_instrument_match(array $f,mixed $qty,mixed $price):string
{
    $q=acts_live_contract_quantity($qty);$p=acts_live_contract_quantity($price);
    if($q===null||$p===null||acts_live_u($q)==='0'||acts_live_u($p)==='0'){return 'INVALID_INPUT';}
    foreach(['price'=>$p,'quantity'=>$q] as $k=>$v){
        if(($f[$k.'_min']!==null&&acts_live_cmp($v,$f[$k.'_min'])<0)||($f[$k.'_max']!==null&&acts_live_cmp($v,$f[$k.'_max'])>0)){return strtoupper($k).'_RANGE';}
        if(acts_live_spot_mod($v,$f[$k.'_step'])!=='0'){return strtoupper($k).'_INCREMENT';}
    }
    $n=acts_live_mul($q,$p);
    if(acts_live_cmp($n,acts_live_q16($f['notional_min']))<0||($f['notional_max']!==null&&acts_live_cmp($n,acts_live_q16($f['notional_max']))>0)){return 'NOTIONAL_RANGE';}
    return 'INSTRUMENT_BASIC_FILTERS_MATCH';
}
// Exchange-provided current BUY limits: Binance intersects all advertised
// percent filters against its non-null reference price, Bybit supplies buyLmt.
// Do not substitute a candle close, latest price, SELL limit or guessed average.
function acts_demo_band_bounds(string $provider,string $symbol,string $metadata,array $reply,int $nowMs,string $side='buy'):?array
{
    if(!in_array($side,['buy','sell'],true)||!acts_demo_provider($provider)||!acts_demo_symbol($symbol)||($reply['status']??null)!==200||
        !is_string($reply['body']??null)||$nowMs<1000000000000){return null;}
    try{$r=acts_spot_lossless_json($reply['body'],65536,10000);}catch(Throwable $e){return null;}
    if(!$r instanceof stdClass){return null;}
    if($provider==='binance_testnet'){
        if(($r->symbol??null)!==$symbol||isset($r->code)){return null;}
        $reference=acts_demo_instrument_decimal($r->referencePrice??null);
        $ts=$r->timestamp??null;
        if($reference===null||acts_live_u($reference)==='0'){return null;}
        // Revalidate identity and every basic filter before using the percent filters.
        if(acts_demo_instrument_filters($provider,$symbol,['status'=>200,'body'=>$metadata])===null){return null;}
        try{$m=acts_spot_lossless_json($metadata,65536,10000);}catch(Throwable $e){return null;}
        $low=null;$high=null;
        foreach($m->symbols[0]->filters as $row){
            if(!in_array($row->filterType,['PERCENT_PRICE','PERCENT_PRICE_BY_SIDE'],true)){continue;}
            $a=acts_demo_instrument_decimal($row->filterType==='PERCENT_PRICE'?($row->multiplierDown??null):($side==='buy'?($row->bidMultiplierDown??null):($row->askMultiplierDown??null)));
            $b=acts_demo_instrument_decimal($row->filterType==='PERCENT_PRICE'?($row->multiplierUp??null):($side==='buy'?($row->bidMultiplierUp??null):($row->askMultiplierUp??null)));
            if($a===null||$b===null||acts_live_u($a)==='0'||acts_live_cmp($a,$b)>0){return null;}
            $lo=acts_live_mul($reference,$a);$hi=acts_live_mul($reference,$b);
            if($low===null||acts_live_cmp($lo,$low)>0){$low=$lo;}
            if($high===null||acts_live_cmp($hi,$high)<0){$high=$hi;}
        }
        if($low===null||$high===null||acts_live_cmp($low,$high)>0){return null;}
    }else{
        if(($r->retCode??null)!=='0'||!($r->result??null) instanceof stdClass||($r->result->symbol??null)!==$symbol){return null;}
        $ts=$r->result->ts??null;$limit=acts_demo_instrument_decimal($r->result->buyLmt??null);
        $sell=acts_demo_instrument_decimal($r->result->sellLmt??null);
        if($limit===null||$sell===null||acts_live_u($limit)==='0'||acts_live_u($sell)==='0'){return null;}
        // Bybit publishes a BUY ceiling and SELL floor, not symmetric bands.
        $low=$side==='sell'?acts_live_q16($sell):null;$high=$side==='buy'?acts_live_q16($limit):null;
    }
    if(!is_string($ts)||!preg_match('/\A[1-9][0-9]{12}\z/',$ts)||(int)$ts>$nowMs||$nowMs-(int)$ts>10000){return null;}
    return ['source_ms'=>(int)$ts,'low'=>$low,'high'=>$high];
}
function acts_demo_band_match(array $bounds,mixed $price):string
{
    $p=acts_live_contract_quantity($price);
    if($p===null||acts_live_u($p)==='0'){return 'INVALID_INPUT';}
    $u=acts_live_q16($p);
    return ($bounds['low']!==null&&acts_live_cmp($u,$bounds['low'])<0)||($bounds['high']!==null&&acts_live_cmp($u,$bounds['high'])>0)?
        'PRICE_BAND_RANGE':'INSTRUMENT_AND_PRICE_BANDS_MATCH';
}
function acts_demo_instrument_band_hash(int $owner,string $provider,string $symbol,string $digest,int $observed,string $body,int $bandObserved,string $bandBody):string
{
    return hash('sha256',json_encode(['demo_instrument_v2',$owner,$provider,$symbol,$digest,$observed,hash('sha256',$body),$bandObserved,hash('sha256',$bandBody)],JSON_THROW_ON_ERROR));
}
function acts_demo_instrument_band_verified(array $row,int $nowMs):?array
{
    $body=$row['band_response_body']??null;$at=$row['band_observed_ms']??null;
    if(!is_string($body)||$at===null||(int)$at<1000000000000||(int)$at>$nowMs||$nowMs-(int)$at>10000||
        (int)$at<(int)$row['observed_at']*1000){return null;}
    // Gateway time window and source time are independently bounded.
    $f=acts_demo_band_bounds($row['provider'],$row['symbol'],$row['response_body'],['status'=>200,'body'=>$body],$nowMs);
    return $f===null||$f['source_ms']>(int)$at?null:$f;
}
function acts_demo_instrument_fee_hash(int $owner,string $provider,string $symbol,string $digest,int $observed,string $body,int $bandObserved,string $bandBody,int $feeObserved,string $feeBody,string $free):string
{
    return hash('sha256',json_encode(['demo_instrument_v3',acts_demo_instrument_band_hash($owner,$provider,$symbol,$digest,$observed,$body,$bandObserved,$bandBody),
        $feeObserved,hash('sha256',$feeBody),$free],JSON_THROW_ON_ERROR));
}
function acts_demo_instrument_fee_verified(array $row,int $nowMs):?array
{
    $fee=$row['fee_response_body']??null;$at=$row['fee_observed_ms']??null;$free=$row['verified_free_quote_units']??null;
    if(!is_string($fee)||$at===null||!is_string($free)||!preg_match('/\A[0-9]{1,24}\z/',$free)||
        (int)$at<(int)$row['observed_at']*1000||(int)$at>$nowMs||$nowMs-(int)$at>10000){return null;}
    // Fee request is made before price-band read, so require the fee response to precede that observation.
    if((int)$at>(int)$row['band_observed_ms']){return null;}
    $reply=['status'=>200,'body'=>$fee];
    return acts_demo_fee_rate($row['provider'],$row['symbol'],$reply,(int)$at)===null?null:acts_demo_fee_rate($row['provider'],$row['symbol'],$reply,$nowMs);
}
function acts_demo_instrument_hash(int $owner,string $provider,string $symbol,string $digest,int $observed,string $body):string
{
    return hash('sha256',json_encode(['demo_instrument_v1',$owner,$provider,$symbol,$digest,$observed,hash('sha256',$body)],JSON_THROW_ON_ERROR));
}
function acts_demo_instrument_verified(?array $row,int $owner,string $provider,string $symbol,string $digest,int $now):?array
{
    if($row===null||(int)$row['user']!==$owner||(int)$row['by']!==$owner||(int)$row['status']!==1||
        $row['provider']!==$provider||$row['symbol']!==$symbol||$row['key_digest']!==$digest){return null;}
    $t=(int)$row['observed_at'];$body=$row['response_body'];
    if($t>$now||$now-$t>60||$t<1000000000||!is_string($body)){return null;}
    $band=$row['band_response_body']??null;$at=$row['band_observed_ms']??null;
    if(($band===null)!==($at===null)||($band!==null&&!is_string($band))){return null;}
    $sha=$band===null?acts_demo_instrument_hash($owner,$provider,$symbol,$digest,$t,$body):
        acts_demo_instrument_band_hash($owner,$provider,$symbol,$digest,$t,$body,(int)$at,$band);
    $fee=$row['fee_response_body']??null;$feeAt=$row['fee_observed_ms']??null;$free=$row['verified_free_quote_units']??null;
    if($fee!==null||$feeAt!==null||$free!==null){
        if($band===null||!is_string($fee)||$feeAt===null||!is_string($free)||!preg_match('/\A[0-9]{1,24}\z/',$free)){return null;}
        $sha=acts_demo_instrument_fee_hash($owner,$provider,$symbol,$digest,$t,$body,(int)$at,$band,(int)$feeAt,$fee,$free);
    }
    if(!hash_equals($row['evidence_sha256'],$sha)){return null;}
    return acts_demo_instrument_filters($provider,$symbol,['status'=>200,'body'=>$body]);
}
// Explicit read-only preview/capture for enabled owner plan. No order admission or trade.
function acts_demo_instrument_capture($db,array $session,int $planId,?callable $fixture=null):array
{
    $owner=$session['acts_user_id']??0;$env=getenv('ACTS_ENV');
    $result=static fn(string $state,array $extra=[]):array=>['state'=>$state,'execution_allowed'=>false,'live'=>false]+$extra;
    if(PHP_SAPI!=='cli'||!is_int($owner)||$owner<=0||!acts_can($db,$session,'admin.status.view')||!acts_can($db,$session,'risk.control')||
        !in_array($env,['local','test'],true)||($env==='test')!==($fixture!==null)||getenv('ACTS_ENABLE_DEMO_EXCHANGES')!=='1'||acts_api_source()!=='database'){return $result('DISABLED_OR_DENIED');}
    $plan=DemoAutoPlan($db,$planId);
    if($plan===null||(int)$plan['user']!==$owner||(int)$plan['status']!==1){return $result('PLAN_UNAVAILABLE');}
    $provider=$plan['provider'];$symbol=$plan['symbol'];
    if(acts_demo_instrument_url($provider,$symbol)===null){return $result('PLAN_UNAVAILABLE');}
    $name=(string)mysqli_fetch_row(mysqli_query($db,'SELECT DATABASE()'))[0];
    $lock='acts_demo_'.substr(hash('sha256',$name.':'.$provider),0,40);
    if((int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT GET_LOCK(?,0)',[$lock]))[0]!==1){return $result('BUSY');}
    try{
        $keys=acts_api_credentials($provider);if($keys===null){return $result('PROFILE_UNAVAILABLE');}
        $digest=hash('sha256',$provider.':'.$keys['key']);
        if(!acts_demo_wallet_scope_exclusive($db,$owner,$provider,$digest)){return $result('ACCOUNT_SCOPE_REVIEW_REQUIRED');}
        $baseline=DemoWalletBaseline($db,$owner,$provider,$digest);
        if($baseline===null||acts_demo_wallet_baseline_data($baseline,true)===null){return $result('OPENING_BASELINE_REQUIRED');}
        $start=time();$reply=($fixture??'acts_demo_instrument_read')($provider,$symbol);
        $f=acts_demo_instrument_filters($provider,$symbol,$reply);$end=time();
        $p=DemoAutoPlan($db,$planId);$current=acts_api_credentials($provider);
        if($f===null||$end<$start||$end-$start>10||$p!==$plan||$current===null||
            !hash_equals($keys['key'],$current['key'])||!hash_equals($keys['secret'],$current['secret'])){return $result('INSTRUMENT_REVIEW_REQUIRED');}
        // Record start time conservatively; response is re-parsed and hash-checked on every read.
        $body=$reply['body'];$sha=acts_demo_instrument_hash($owner,$provider,$symbol,$digest,$start,$body);
        if(!DemoInstrumentEvidenceNew($db,$owner,$provider,$symbol,$digest,$start,$body,$sha)){return $result('SAVED_EVIDENCE_UNAVAILABLE');}
        $row=DemoInstrumentEvidence($db,$owner,$provider,$symbol,$digest);
        $saved=acts_demo_instrument_verified($row,$owner,$provider,$symbol,$digest,time());
        return $saved===null?$result('SAVED_EVIDENCE_UNAVAILABLE'):$result('INSTRUMENT_EVIDENCE_SAVED',['id'=>(int)$row['id'],'filters'=>$saved]);
    }catch(Throwable $e){return $result('INSTRUMENT_REVIEW_REQUIRED');}
    finally{mysqli_execute_query($db,'SELECT RELEASE_LOCK(?)',[$lock]);}
}

// Common BUY path. Caller must hold the named provider lock. Refresh always;
// a previously valid receipt is never used as fallback after a failed read.
function acts_demo_instrument_refresh_locked($db,int $owner,string $provider,string $symbol,array $keys,string $free,?callable $fixture=null,?string &$failure=null):?array
{
    $failure='INSTRUMENT_REVIEW_REQUIRED';
    $env=getenv('ACTS_ENV');
    if(!preg_match('/\A[0-9]{1,24}\z/',$free)||$owner<=0||acts_demo_instrument_url($provider,$symbol)===null||!in_array($env,['local','test'],true)||
        ($env==='test')!==($fixture!==null)||getenv('ACTS_ENABLE_DEMO_EXCHANGES')!=='1'){return null;}
    $name=(string)mysqli_fetch_row(mysqli_query($db,'SELECT DATABASE()'))[0];
    $lock='acts_demo_'.substr(hash('sha256',$name.':'.$provider),0,40);
    $owned=mysqli_fetch_row(mysqli_execute_query($db,'SELECT IS_USED_LOCK(?)=CONNECTION_ID()',[$lock]))[0];
    if((int)$owned!==1){return null;}
    $digest=hash('sha256',$provider.':'.$keys['key']);
    $baseline=DemoWalletBaseline($db,$owner,$provider,$digest);
    if($baseline===null||acts_demo_wallet_baseline_data($baseline,true)===null||!acts_demo_wallet_scope_exclusive($db,$owner,$provider,$digest)){return null;}
    $started=hrtime(true);$observed=time();
    // No credentials pass to the public transport, including synthetic fixtures.
    $reply=$fixture===null?acts_demo_instrument_read($provider,$symbol):$fixture($provider,'instrument',['symbol'=>$symbol],[]);
    $f=acts_demo_instrument_filters($provider,$symbol,$reply);
    $current=acts_api_credentials($provider);
    if($f===null||time()<$observed||time()-$observed>10||hrtime(true)-$started>10000000000||
        $current===null||!hash_equals($keys['key'],$current['key'])||!hash_equals($keys['secret'],$current['secret'])){return null;}
    $body=$reply['body'];
    // Signed read only. Account-specific rates cannot be substituted from public tiers.
    $fee=$fixture===null?acts_demo_http($provider,'fee',['symbol'=>$symbol],$keys):$fixture($provider,'fee',['symbol'=>$symbol],$keys);
    $feeAt=(int)floor(microtime(true)*1000);
    $feeRate=acts_demo_fee_rate($provider,$symbol,$fee,$feeAt);
    if($feeRate===null||hrtime(true)-$started>15000000000){$failure='FEE_REVIEW_REQUIRED';return null;}
    $band=$fixture===null?acts_demo_instrument_read($provider,$symbol,true):$fixture($provider,'price_band',['symbol'=>$symbol],[]);
    $bandAt=(int)floor(microtime(true)*1000);
    $bounds=acts_demo_band_bounds($provider,$symbol,$body,$band,$bandAt);
    $after=acts_api_credentials($provider);
    if($bounds===null||hrtime(true)-$started>15000000000||$after===null||
        !hash_equals($keys['key'],$after['key'])||!hash_equals($keys['secret'],$after['secret'])){return null;}
    $before=DemoInstrumentEvidence($db,$owner,$provider,$symbol,$digest);
    $sha=acts_demo_instrument_fee_hash($owner,$provider,$symbol,$digest,$observed,$body,$bandAt,$band['body'],$feeAt,$fee['body'],$free);
    if(!DemoInstrumentEvidenceNew($db,$owner,$provider,$symbol,$digest,$observed,$body,$sha,$bandAt,$band['body'],$feeAt,$fee['body'],$free)){return null;}
    $id=(int)mysqli_insert_id($db);
    $row=DemoInstrumentEvidence($db,$owner,$provider,$symbol,$digest);
    if($row===null||(int)$row['id']!==$id||$id<=(int)($before['id']??0)||!hash_equals($sha,$row['evidence_sha256'])||
        acts_demo_instrument_verified($row,$owner,$provider,$symbol,$digest,time())===null||
        acts_demo_instrument_band_verified($row,(int)floor(microtime(true)*1000))===null||
        acts_demo_instrument_fee_verified($row,(int)floor(microtime(true)*1000))===null){return null;}
    return $row;
}
function acts_demo_instrument_admission($db,array $expected,int $owner,string $provider,string $symbol,string $digest,array $intent):string
{
    $latest=DemoInstrumentEvidence($db,$owner,$provider,$symbol,$digest);
    if($latest===null||(int)$latest['id']!==(int)$expected['id']||
        !hash_equals($expected['evidence_sha256'],$latest['evidence_sha256'])){return 'INSTRUMENT_REVIEW_REQUIRED';}
    $f=acts_demo_instrument_verified($latest,$owner,$provider,$symbol,$digest,time());
    if($f===null){return 'INSTRUMENT_REVIEW_REQUIRED';}
    $bounds=acts_demo_instrument_band_verified($latest,(int)floor(microtime(true)*1000));
    if($bounds===null){return 'PRICE_BAND_REVIEW_REQUIRED';}
    $basic=acts_demo_instrument_match($f,$intent['quantity']??null,$intent['limit_price']??null);
    if($basic!=='INSTRUMENT_BASIC_FILTERS_MATCH'){return $basic;}
    $match=acts_demo_band_match($bounds,$intent['limit_price']??null);
    if($match!=='INSTRUMENT_AND_PRICE_BANDS_MATCH'){return $match;}
    $fee=acts_demo_instrument_fee_verified($latest,(int)floor(microtime(true)*1000));
    if($fee===null){return 'FEE_REVIEW_REQUIRED';}
    $reserve=acts_demo_fee_reserve($fee,$intent['quantity']??null,$intent['limit_price']??null,$latest['verified_free_quote_units']);
    return $reserve===null?'FEE_REVIEW_REQUIRED':($reserve['within_free']?'INSTRUMENT_PRICE_FEE_MATCH':'INSUFFICIENT_FEE_ADJUSTED_QUOTE');
}
