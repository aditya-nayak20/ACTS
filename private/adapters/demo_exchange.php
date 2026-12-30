<?php
declare(strict_types=1);
require_once __DIR__.'/../services/live_order_contract.php';

function acts_demo_provider(string $provider): bool { return in_array($provider,['bybit_demo','binance_testnet'],true); }
function acts_demo_symbol(mixed $v): bool { return is_string($v)&&preg_match('/\A[A-Z0-9]{2,24}USDT\z/',$v)===1&&$v!=='USDTUSDT'; }
function acts_demo_client_id(mixed $v): bool { return is_string($v)&&preg_match('/\Aacts-demo-[a-f0-9]{24}\z/',$v)===1; }

function acts_demo_request(string $provider,string $action,array $identity,array $credentials,int $now): array
{
    if (!acts_demo_provider($provider)||!in_array($action,['account','submit','status','cancel','fills','fee'],true)||
        !is_string($credentials['key']??null)||preg_match('/\A[A-Za-z0-9_-]{8,256}\z/',$credentials['key'])!==1||
        !is_string($credentials['secret']??null)||preg_match('/\A[!-~]{8,512}\z/',$credentials['secret'])!==1||
        $now<1000000000000||$now>9999999999999) { throw new InvalidArgumentException('Invalid sandbox request.'); }
    if ($action==='fee'&&!acts_demo_symbol($identity['symbol']??null)) { throw new InvalidArgumentException('Invalid fee symbol.'); }
    if (!in_array($action,['account','fee'],true)&&(!acts_demo_symbol($identity['symbol']??null)||!acts_demo_client_id($identity['client_id']??null))) {
        throw new InvalidArgumentException('Invalid demo intent identity.');
    }
    if ($action==='fills'&&(!is_string($identity['exchange_id']??null)||preg_match('/\A[A-Za-z0-9_-]{1,64}\z/',$identity['exchange_id'])!==1||
        ($provider==='binance_testnet'&&preg_match('/\A[0-9]{1,20}\z/',$identity['exchange_id'])!==1))) { throw new InvalidArgumentException('Invalid demo order ID.'); }
    if ($action==='submit') {
        $q=acts_live_contract_quantity($identity['quantity']??null);$p=acts_live_contract_quantity($identity['limit_price']??null);
        if (!in_array($identity['side']??null,['buy','sell'],true)||$q===null||$p===null||$q===str_repeat('0',24)||$p===str_repeat('0',24)) {
            throw new InvalidArgumentException('Invalid spot limit order.');
        }
    }
    $key=$credentials['key'];$secret=$credentials['secret'];
    if ($provider==='binance_testnet') {
        $base='https://testnet.binance.vision';
        $method=match($action){'submit'=>'POST','cancel'=>'DELETE',default=>'GET'};
        $path=match($action){'account'=>'/api/v3/account','fee'=>'/api/v3/account/commission','fills'=>'/api/v3/myTrades',default=>'/api/v3/order'};
        $params=match($action) {
            'account'=>[],
            'fee'=>['symbol'=>$identity['symbol']],
            'fills'=>['symbol'=>$identity['symbol'],'orderId'=>$identity['exchange_id'],'limit'=>1000],
            'submit'=>['symbol'=>$identity['symbol'],'side'=>strtoupper($identity['side']),'type'=>'LIMIT','timeInForce'=>'GTC',
                'quantity'=>$identity['quantity'],'price'=>$identity['limit_price'],'newClientOrderId'=>$identity['client_id'],'newOrderRespType'=>'ACK'],
            default=>['symbol'=>$identity['symbol'],'origClientOrderId'=>$identity['client_id']],
        };
        $params+=['recvWindow'=>'5000','timestamp'=>(string)$now];
        $query=http_build_query($params,'','&',PHP_QUERY_RFC3986);
        // Keep signatures out of the URL for write actions. Fixed TLS demo host only.
        $signed=$query.'&signature='.hash_hmac('sha256',$query,$secret);
        return ['url'=>$base.$path.($method==='GET'?'?'.$signed:''),'method'=>$method,
            'body'=>$method==='GET'?'':$signed,'headers'=>['X-MBX-APIKEY: '.$key,'Content-Type: application/x-www-form-urlencoded','Accept: application/json']];
    }
    $base='https://api-demo.bybit.com';
    $method=in_array($action,['submit','cancel'],true)?'POST':'GET';
    $path=match($action){'account'=>'/v5/account/wallet-balance','fee'=>'/v5/account/fee-rate','submit'=>'/v5/order/create','cancel'=>'/v5/order/cancel','status'=>'/v5/order/realtime','fills'=>'/v5/execution/list'};
    $params=match($action){
        'account'=>['accountType'=>'UNIFIED'],
        'fee'=>['category'=>'spot','symbol'=>$identity['symbol']],
        'fills'=>['category'=>'spot','symbol'=>$identity['symbol'],'orderId'=>$identity['exchange_id'],'limit'=>100],
        'submit'=>['category'=>'spot','symbol'=>$identity['symbol'],'side'=>ucfirst($identity['side']),'orderType'=>'Limit',
            'qty'=>$identity['quantity'],'price'=>$identity['limit_price'],'timeInForce'=>'GTC','orderLinkId'=>$identity['client_id'],'isLeverage'=>0,'orderFilter'=>'Order'],
        default=>['category'=>'spot','symbol'=>$identity['symbol'],'orderLinkId'=>$identity['client_id']],
    };
    $payload=$method==='GET'?http_build_query($params,'','&',PHP_QUERY_RFC3986):json_encode($params,JSON_THROW_ON_ERROR);
    $sign=hash_hmac('sha256',(string)$now.$key.'5000'.$payload,$secret);
    return ['url'=>$base.$path.($method==='GET'?'?'.$payload:''),'method'=>$method,
        'body'=>$method==='POST'?$payload:'','headers'=>['X-BAPI-API-KEY: '.$key,'X-BAPI-TIMESTAMP: '.$now,
            'X-BAPI-RECV-WINDOW: 5000','X-BAPI-SIGN: '.$sign,'Content-Type: application/json','Accept: application/json']];
}

function acts_demo_http(string $provider,string $action,array $identity,array $credentials): array
{
    if (PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='local'||getenv('ACTS_ENABLE_DEMO_EXCHANGES')!=='1'||
        ($action==='submit'&&getenv('ACTS_ENABLE_DEMO_ORDERS')!=='1')||!extension_loaded('curl')) {
        return ['status'=>0,'body'=>''];
    }
    $request=acts_demo_request($provider,$action,$identity,$credentials,(int)floor(microtime(true)*1000));
    $h=curl_init($request['url']);$body='';
    if ($h===false) { return ['status'=>0,'body'=>'']; }
    try {
        $opts=[CURLOPT_CUSTOMREQUEST=>$request['method'],CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_NOPROXY=>'*',CURLOPT_CONNECTTIMEOUT_MS=>3000,
            CURLOPT_TIMEOUT_MS=>10000,CURLOPT_HTTPHEADER=>$request['headers'],
            CURLOPT_WRITEFUNCTION=>static function($h,string $chunk)use(&$body):int {
                if (strlen($body)+strlen($chunk)>1048576) { return 0; }
                $body.=$chunk;return strlen($chunk);
            }];
        if ($request['method']!=='GET') { $opts[CURLOPT_POSTFIELDS]=$request['body']; }
        if (!curl_setopt_array($h,$opts)||curl_exec($h)===false) { return ['status'=>0,'body'=>'']; }
        return ['status'=>(int)curl_getinfo($h,CURLINFO_RESPONSE_CODE),'body'=>$body];
    } catch (Throwable $e) { return ['status'=>0,'body'=>'']; }
    finally { curl_close($h); }
}
function acts_demo_response(string $provider,array $reply): ?array
{
    if (($reply['status']??null)!==200||!is_string($reply['body']??null)||strlen($reply['body'])>1048576) { return null; }
    try { $json=json_decode($reply['body'],true,32,JSON_THROW_ON_ERROR|JSON_BIGINT_AS_STRING); }
    catch (Throwable $e) { return null; }
    if (!is_array($json)||array_is_list($json)) { return null; }
    if ($provider==='bybit_demo') {
        return ($json['retCode']??null)===0&&is_array($json['result']??null)?$json['result']:null;
    }
    return $provider==='binance_testnet'&&!isset($json['code'])?$json:null;
}
function acts_demo_ack(string $provider,array $reply,array $intent): ?string
{
    $r=acts_demo_response($provider,$reply);
    $client=$provider==='bybit_demo'?($r['orderLinkId']??null):($r['clientOrderId']??null);
    if ($client!==$intent['client_id']||($provider==='binance_testnet'&&($r['symbol']??null)!==$intent['symbol'])) { return null; }
    $id=$r['orderId']??null;
    if (is_int($id)) { $id=(string)$id; }
    return is_string($id)&&preg_match('/\A[A-Za-z0-9_-]{1,64}\z/',$id)===1?$id:null;
}
function acts_demo_status(string $provider,array $reply,array $intent): ?array
{
    $r=acts_demo_response($provider,$reply);
    if ($r===null) { return null; }
    if ($provider==='bybit_demo') {
        if (($r['category']??null)!=='spot'||!is_array($r['list']??null)||count($r['list'])!==1||!is_array($r['list'][0])) { return null; }
        $r=$r['list'][0];
        $state=$r['orderStatus']??null;$qty=$r['qty']??null;$filled=$r['cumExecQty']??null;
        if (($r['orderType']??null)!=='Limit'||($r['side']??null)!==ucfirst($intent['side'])) { return null; }
        $client=$r['orderLinkId']??null;
        $terminal=['Filled','Cancelled','Rejected','PartiallyFilledCanceled','Deactivated'];
        $open=['New','PartiallyFilled','Created'];
    } else {
        $state=$r['status']??null;$qty=$r['origQty']??null;$filled=$r['executedQty']??null;
        if (($r['type']??null)!=='LIMIT'||($r['side']??null)!==strtoupper($intent['side'])) { return null; }
        $client=$r['clientOrderId']??null;
        $terminal=['FILLED','CANCELED','REJECTED','EXPIRED','EXPIRED_IN_MATCH'];
        $open=['NEW','PARTIALLY_FILLED','PENDING_NEW','PENDING_CANCEL'];
    }
    $id=$r['orderId']??null;if (is_int($id)) { $id=(string)$id; }
    $total=acts_live_contract_quantity($qty);$done=acts_live_contract_quantity($filled);
    $price=acts_live_contract_quantity($r['price']??null);
    if ($client!==$intent['client_id']||($r['symbol']??null)!==$intent['symbol']||
        !is_string($id)||preg_match('/\A[A-Za-z0-9_-]{1,64}\z/',$id)!==1||
        (($intent['exchange_id']??null)!==null&&$intent['exchange_id']!==$id)||
        $total===null||$total!==acts_live_contract_quantity($intent['quantity'])||
        $price===null||$price!==acts_live_contract_quantity($intent['limit_price'])||$done===null||
        strcmp($done,$total)>0||strcmp($done,acts_live_contract_quantity($intent['filled_quantity']??'0')??str_repeat('9',24))<0||
        (!in_array($state,$terminal,true)&&!in_array($state,$open,true))) { return null; }
    if (in_array($state,['FILLED','Filled'],true)&&$done!==$total) { return null; }
    return ['exchange_id'=>$id,'state'=>in_array($state,$terminal,true)?'TERMINAL':'OPEN','exchange_state'=>$state,'filled_quantity'=>$filled];
}
