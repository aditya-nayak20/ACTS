<?php
declare(strict_types=1);
require_once __DIR__.'/demo_exchange.php';
require_once __DIR__.'/../adapters/coindcx_spot_fixture.php';
require_once __DIR__.'/../models/demo_fill_reconciliation.php';

function acts_demo_fill_units(mixed $v):?string
{
    $s=acts_spot_decimal($v);
    return $s===null?null:acts_live_contract_quantity($s);
}
function acts_demo_fill_decimal(string $n,int $scale):string
{
    $v=str_pad(acts_live_u($n),$scale+1,'0',STR_PAD_LEFT);
    return substr($v,0,-$scale).'.'.substr($v,-$scale);
}
function acts_demo_fill_evidence(string $provider,array $order,array $reply):?array
{
    if(!acts_demo_provider($provider)||($order['provider']??null)!==$provider||
        ($order['state']??null)!=='TERMINAL'||!acts_demo_symbol($order['symbol']??null)||
        !acts_demo_client_id($order['client_id']??null)||!is_string($order['exchange_id']??null)||
        !in_array($order['side']??null,['buy','sell'],true)||($reply['status']??null)!==200||!is_string($reply['body']??null)){return null;}
    $expected=acts_demo_fill_units($order['filled_quantity']??null);$limit=acts_demo_fill_units($order['limit_price']??null);
    $total=acts_demo_fill_units($order['quantity']??null);
    if($expected===null||$limit===null||$total===null||acts_live_cmp($expected,$total)>0){return null;}
    try{$data=acts_spot_lossless_json($reply['body'],1048576,100000);}catch(Throwable $e){return null;}
    if($provider==='bybit_demo'){
        if(!($data instanceof stdClass)||($data->retCode??null)!=='0'||!(($data->result??null) instanceof stdClass)||
            ($data->result->category??null)!=='spot'||($data->result->nextPageCursor??null)!==''){return null;}
        $data=$data->result->list??null;
    }
    if(!is_array($data)||count($data)>=($provider==='binance_testnet'?1000:100)){return null;} // Bounded complete page only.
    $fills=[];$fees=[];$qty='0';$quote='0';
    foreach($data as $r){
        if(!($r instanceof stdClass)||($r->symbol??null)!==$order['symbol']||($r->orderId??null)!==$order['exchange_id']){return null;}
        if($provider==='bybit_demo'){
            if(($r->orderLinkId??null)!==$order['client_id']||($r->side??null)!==ucfirst($order['side'])||
                ($r->execType??null)!=='Trade'||($r->orderType??null)!=='Limit'||
                !in_array($r->extraFees??'',['',null],true)){return null;}
            [$id,$rawQ,$rawP,$rawV,$rawFee,$asset]=[$r->execId??null,$r->execQty??null,$r->execPrice??null,$r->execValue??null,$r->execFee??null,$r->feeCurrency??null];
        }else{
            if(($r->isBuyer??null)!==($order['side']==='buy')){return null;}
            [$id,$rawQ,$rawP,$rawV,$rawFee,$asset]=[$r->id??null,$r->qty??null,$r->price??null,$r->quoteQty??null,$r->commission??null,$r->commissionAsset??null];
        }
        if(!is_string($id)||preg_match('/\A[A-Za-z0-9_-]{1,64}\z/',$id)!==1||isset($fills['f:'.$id])||
            !is_string($asset)||preg_match('/\A[A-Z0-9]{2,24}\z/',$asset)!==1){return null;}
        $q=acts_demo_fill_units($rawQ);$p=acts_demo_fill_units($rawP);$v=acts_demo_fill_units($rawV);$fee=acts_demo_fill_units($rawFee);
        if($q===null||$p===null||$v===null||$fee===null||acts_live_u($q)==='0'||acts_live_u($p)==='0'||acts_live_u($v)==='0'||
            ($order['side']==='buy'?acts_live_cmp($p,$limit)>0:acts_live_cmp($p,$limit)<0)){return null;}
        if(($asset===substr($order['symbol'],0,-4)&&acts_live_cmp($fee,$q)>0)||($asset==='USDT'&&acts_live_cmp($fee,$v)>0)){return null;}
        $exact=acts_live_mul($q,$p);$reported=acts_live_q16($v);
        // Allow at most one 8-decimal quote rounding unit, never use floating point.
        $diff=acts_live_cmp($exact,$reported)>=0?acts_live_sub($exact,$reported):acts_live_sub($reported,$exact);
        if(acts_live_cmp($diff,'100000000')>=0){return null;}
        $qty=acts_live_add($qty,$q);$quote=acts_live_add($quote,$v);
        if(acts_live_cmp($qty,$expected)>0){return null;}
        $fees[$asset]=acts_live_add($fees[$asset]??'0',$fee);
        $fills['f:'.$id]=['execution_id'=>$id,'quantity'=>acts_demo_fill_decimal($q,8),'price'=>acts_demo_fill_decimal($p,8),
            'quote_value'=>acts_demo_fill_decimal($v,8),'fee'=>acts_demo_fill_decimal($fee,8),'fee_asset'=>$asset];
    }
    if(acts_live_cmp($qty,$expected)!==0){return null;}
    ksort($fills,SORT_STRING);ksort($fees,SORT_STRING);
    $fees=array_map(static fn($v)=>acts_demo_fill_decimal($v,8),$fees);
    $canonical=['fills'=>array_values($fills),'fees'=>$fees,'filled_quantity'=>acts_demo_fill_decimal($qty,8),
        'quote_total'=>acts_demo_fill_decimal($quote,8)];
    return $canonical+['evidence_sha256'=>hash('sha256',json_encode($canonical,JSON_THROW_ON_ERROR))];
}

// Local CLI only; same stored account/key scope and provider lock as the gateway.
function acts_demo_reconcile_fills($db,array $session,string $provider,string $client,?callable $fixture=null):array
{
    $deny=static fn(string $state):array=>acts_demo_result($state,false,$client);
    $env=getenv('ACTS_ENV');
    if(PHP_SAPI!=='cli'||!acts_demo_provider($provider)||!acts_demo_client_id($client)||
        !in_array($env,['local','test'],true)||($env==='test'&&$fixture===null)||($env==='local'&&$fixture!==null)||
        getenv('ACTS_ENABLE_DEMO_EXCHANGES')!=='1'||!acts_can($db,$session,'admin.status.view')||!acts_can($db,$session,'risk.control')||
        acts_api_source()!=='database'){return $deny('DISABLED_OR_DENIED');}
    $owner=$session['acts_user_id'];
    $candidate=DemoExchangeOrder($db,$owner,$provider,$client);
    if($candidate!==null&&!acts_demo_fixture_journal_transport_allowed($db,$candidate,$fixture)){return $deny('FIXTURE_JOURNAL_ISOLATED');}
    $keys=acts_api_credentials($provider);if($keys===null){return $deny('DEMO_PROFILE_NOT_CONFIGURED');}
    $owner=$session['acts_user_id'];$name=(string)mysqli_fetch_row(mysqli_query($db,'SELECT DATABASE()'))[0];
    $lock='acts_demo_'.substr(hash('sha256',$name.':'.$provider),0,40);
    if((int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT GET_LOCK(?,0)',[$lock]))[0]!==1){return $deny('BUSY');}
    try{
        $order=DemoExchangeOrder($db,$owner,$provider,$client);
        if($order===null||!hash_equals($order['key_digest'],hash('sha256',$provider.':'.$keys['key']))||
            $order['state']!=='TERMINAL'||$order['exchange_id']===null){return $deny('TERMINAL_ORDER_REQUIRED');}
        if(!acts_demo_fixture_journal_transport_allowed($db,$order,$fixture)){return $deny('FIXTURE_JOURNAL_ISOLATED');}
        $e=acts_demo_fill_evidence($provider,$order,($fixture??'acts_demo_http')($provider,'fills',$order,$keys));
        if($e===null){return acts_demo_result('FILL_REVIEW_REQUIRED',true,$client);}
        $prior=DemoFillReconciliation($db,$owner,(int)$order['id']);
        if($prior!==null&&!hash_equals($prior['evidence_sha256'],$e['evidence_sha256'])){return acts_demo_result('FILL_CONFLICT_REVIEW_REQUIRED',true,$client);}
        if($prior===null&&!DemoFillReconciliationNew($db,$owner,$order,$e)){return acts_demo_result('FILL_REVIEW_REQUIRED',true,$client);}
        return acts_demo_result('FILL_EVIDENCE_MATCHED',true,$client)+['filled_quantity'=>$e['filled_quantity'],
            'quote_total'=>$e['quote_total'],'fees'=>$e['fees'],'fill_count'=>count($e['fills']),'profit_loss_verified'=>false];
    }catch(Throwable $e){return $deny('FILL_REVIEW_REQUIRED');}
    finally{try{mysqli_execute_query($db,'SELECT RELEASE_LOCK(?)',[$lock]);}catch(Throwable $ignored){}}
}
