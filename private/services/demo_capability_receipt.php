<?php
declare(strict_types=1);
require_once __DIR__.'/demo_exit_observation.php';
require_once __DIR__.'/demo_auto.php';
require_once __DIR__.'/demo_protection_control.php';
require_once __DIR__.'/../models/demo_capability_receipt.php';

function acts_demo_capability_safe_posture($db):bool
{
    return getenv('ACTS_ENABLE_DEMO_EXCHANGES')==='1'&&getenv('ACTS_ENABLE_DEMO_ORDERS')!=='1'&&
        getenv('ACTS_ENABLE_DEMO_AUTOMATION')!=='1'&&(int)(RiskControl($db,'paper_entries')['status']??-1)===0;
}
// Only these fixed sandbox GET routes. No generic action/URL supplied by
// caller, no order adapter path, and no HTTP fallback in test mode.
function acts_demo_capability_local_read(string $provider,string $action,string $symbol,array $keys):array
{
    if(PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='local'||!acts_demo_provider($provider)||!acts_demo_symbol($symbol)){
        return ['status'=>0,'body'=>''];}
    return match($action){
        'account'=>acts_demo_http($provider,'account',[],$keys),
        'fee'=>acts_demo_http($provider,'fee',['symbol'=>$symbol],$keys),
        'instrument'=>acts_demo_instrument_read($provider,$symbol),
        'price_band'=>acts_demo_instrument_read($provider,$symbol,true),
        'exit_book'=>acts_demo_instrument_read($provider,$symbol,false,true),
        default=>['status'=>0,'body'=>''],
    };
}
function acts_demo_capability_hash_balances(array $balances):?string
{
    if(count($balances)>500){return null;}
    foreach($balances as $asset=>$value){
        $u=acts_demo_fill_units($value);
        if(!acts_demo_wallet_asset($asset)||$u===null||acts_live_u($u)==='0'||acts_demo_fill_decimal($u,8)!==$value){return null;}
    }
    ksort($balances,SORT_STRING);
    return hash('sha256',json_encode((object)$balances,JSON_THROW_ON_ERROR));
}
// Stable exact DB row, including the saved plan's modification and strategy.
function acts_demo_capability_plan_hash(array $plan):string
{
    ksort($plan,SORT_STRING);
    return hash('sha256',json_encode($plan,JSON_THROW_ON_ERROR));
}
function acts_demo_capability_receipt_verify(?array $row,int $owner,string $provider,string $symbol):?array
{
    if($row===null||(int)$row['user']!==$owner||(int)$row['by']!==$owner||(int)$row['status']!==1||$row['provider']!==$provider||$row['symbol']!==$symbol||
        !is_string($row['evidence_body'])||strlen($row['evidence_body'])>524288||!hash_equals($row['evidence_sha256'],hash('sha256',$row['evidence_body']))){return null;}
    try{$x=json_decode($row['evidence_body'],true,32,JSON_THROW_ON_ERROR);}catch(Throwable $e){return null;}
    $mode=$row['mode'];$state=$row['result_state'];$scope=$x['scope']??null;
    if(!in_array($x['version']??null,['demo_capability_receipt_v1','demo_capability_receipt_v2'],true)||
        (($x['version']??null)==='demo_capability_receipt_v2'&&!preg_match('/\A[a-f0-9]{64}\z/',$x['plan_sha256']??''))||($x['owner']??null)!==$owner||($x['provider']??null)!==$provider||
        ($x['symbol']??null)!==$symbol||($x['plan_id']??null)!==(int)$row['plan_id']||($x['mode']??null)!==$mode||
        !in_array($mode,['LOCAL_READ_ONLY','TEST_FIXTURE_ONLY'],true)||($x['state']??null)!==$state||
        !in_array($state,['READ_ONLY_CAPABILITIES_OBSERVED','ACCOUNT_REVIEW_REQUIRED','BALANCE_MISMATCH_REVIEW_REQUIRED','METADATA_REVIEW_REQUIRED',
            'FEE_REVIEW_REQUIRED','PRICE_BAND_REVIEW_REQUIRED','BOOK_REVIEW_REQUIRED','SOURCE_WINDOW_EXPIRED','PROFILE_OR_STATE_CHANGED','READ_TRANSPORT_REVIEW_REQUIRED'],true)||
        !is_array($scope)||($scope['key_digest']??null)!==$row['key_digest']||($scope['profile_id']??null)!==(int)$row['profile_id']||
        ($scope['profile_revision']??null)!==(int)$row['profile_revision']||!preg_match('/\A[a-f0-9]{64}\z/',$scope['profile_seal_sha256']??'')||
        !preg_match('/\A[a-f0-9]{64}\z/',$x['opening_sha256']??'')||!preg_match('/\A[a-f0-9]{64}\z/',$x['history_sha256']??'')||
        !is_int($x['started_ms']??null)||!is_int($x['finished_ms']??null)||$x['finished_ms']!==(int)$row['observed_ms']||
        $x['started_ms']>$x['finished_ms']||$x['finished_ms']>(int)floor(microtime(true)*1000)||
        ($x['authorization']??null)!=='CHECK READ-ONLY DEMO CAPABILITIES'||($x['execution_allowed']??null)!==false||
        !is_array($x['sources']??null)){return null;}
    $order=['account','instrument','fee','price_band','exit_book'];$seen=[];$last=$x['started_ms'];
    foreach($x['sources'] as $i=>$source){
        if(!isset($order[$i])||($source['action']??null)!==$order[$i]||!is_int($source['status']??null)||$source['status']<0||$source['status']>599||
            !is_int($source['observed_ms']??null)||$source['observed_ms']<$last||$source['observed_ms']>$x['finished_ms']||
            !is_string($source['response_sha256']??null)||!preg_match('/\A[a-f0-9]{64}\z/',$source['response_sha256'])){return null;}
        if(isset($source['body'])&&($source['action']==='account'||$source['status']!==200||!is_string($source['body'])||
            strlen($source['body'])>65536||!hash_equals($source['response_sha256'],hash('sha256',$source['body'])))){return null;}
        $seen[$source['action']]=$source;$last=$source['observed_ms'];
    }
    if($state==='READ_ONLY_CAPABILITIES_OBSERVED'){
        if(count($seen)!==5||$x['finished_ms']-$x['started_ms']>15000||$x['finished_ms']-$seen['fee']['observed_ms']>10000||
            $x['finished_ms']-$seen['price_band']['observed_ms']>10000||($x['account_matched']??null)!==true||
            !is_array($x['matched_balances']??null)||acts_demo_capability_hash_balances($x['matched_balances'])!==($x['expected_balances_sha256']??null)||
            !is_string($x['expected_balances_sha256']??null)||$seen['account']['status']!==200){return null;}
        foreach(['instrument','fee','price_band','exit_book'] as $a){if(!isset($seen[$a]['body'])){return null;}}
        $meta=['status'=>200,'body'=>$seen['instrument']['body']];$fee=['status'=>200,'body'=>$seen['fee']['body']];
        $band=['status'=>200,'body'=>$seen['price_band']['body']];$book=['status'=>200,'body'=>$seen['exit_book']['body']];
        $parsed=['filters'=>acts_demo_instrument_filters($provider,$symbol,$meta),
            'buy_fee'=>acts_demo_fee_rate($provider,$symbol,$fee,$seen['fee']['observed_ms'],'buy'),
            'sell_fee'=>acts_demo_fee_rate($provider,$symbol,$fee,$seen['fee']['observed_ms'],'sell'),
            'buy_band'=>acts_demo_band_bounds($provider,$symbol,$meta['body'],$band,$seen['price_band']['observed_ms'],'buy'),
            'sell_band'=>acts_demo_band_bounds($provider,$symbol,$meta['body'],$band,$seen['price_band']['observed_ms'],'sell'),
            'book'=>acts_demo_exit_book($provider,$symbol,$book,$seen['exit_book']['observed_ms'])];
        if(in_array(null,$parsed,true)||$parsed!==($x['parsed']??null)){return null;}
        // Re-evaluate exchange timestamps at finishing time too (for
        // providers that actually supply them), not merely each fetch time.
        if(acts_demo_fee_rate($provider,$symbol,$fee,$x['finished_ms'],'buy')===null||
            acts_demo_fee_rate($provider,$symbol,$fee,$x['finished_ms'],'sell')===null||
            acts_demo_band_bounds($provider,$symbol,$meta['body'],$band,$x['finished_ms'],'buy')===null||
            acts_demo_band_bounds($provider,$symbol,$meta['body'],$band,$x['finished_ms'],'sell')===null||
            acts_demo_exit_book($provider,$symbol,$book,$x['finished_ms'])===null){return null;}
    }
    return $x;
}

// Future local operator-only probe; actual test calls are injected fixtures
// in the exact disposable test database. No submit, cancel, scheduler or
// profile modification. Credentials remain local and never leave CLI output.
function acts_demo_capability_probe($db,array $session,int $planId,string $confirm,?callable $fixture=null):array
{
    $env=getenv('ACTS_ENV');$owner=$session['acts_user_id']??0;
    $deny=static fn(string $s,int $requests=0):array=>['state'=>$s,'read_requests'=>$requests,'execution_allowed'=>false,'live'=>false];
    $name=(string)mysqli_fetch_row(mysqli_query($db,'SELECT DATABASE()'))[0];
    if(PHP_SAPI!=='cli'||!is_int($owner)||$owner<1||$planId<1||!acts_can($db,$session,'admin.status.view')||
        !acts_can($db,$session,'risk.control')||acts_api_source()!=='database'||!in_array($env,['local','test'],true)||
        ($env==='test'&&($fixture===null||$name!=='acts_test'||getenv('ACTS_DB_NAME')!=='acts_test'))||($env==='local'&&$fixture!==null)){
        return $deny('DISABLED_OR_DENIED');}
    if($confirm!=='CHECK READ-ONLY DEMO CAPABILITIES'){return $deny('CONFIRMATION_REQUIRED');}
    if(!acts_demo_capability_safe_posture($db)){return $deny('PAUSE_AND_DEMO_ORDERS_AUTOMATION_OFF_REQUIRED');}
    $plan=DemoAutoPlan($db,$planId);
    if($plan===null||(int)$plan['user']!==$owner||(int)$plan['status']!==1||acts_demo_auto_version($db,$session,(int)$plan['strategy_id'])===null||
        !acts_demo_provider($plan['provider'])||!acts_demo_symbol($plan['symbol'])){return $deny('ENABLED_APPROVED_PLAN_REQUIRED');}
    $provider=$plan['provider'];$symbol=$plan['symbol'];$lock='acts_demo_'.substr(hash('sha256',$name.':'.$provider),0,40);
    if((int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT GET_LOCK(?,0)',[$lock]))[0]!==1){return $deny('BUSY');}
    $requests=0;
    try{
        // This is reached only after explicit one-run consent, safe posture
        // and owner plan checks. Report page/CLI preflight never calls it.
        $profile=ApiProfile($db,$provider);
        $scope=acts_demo_protection_scope($db,$provider);
        if($scope===null||$profile===null){return $deny('PROFILE_REVIEW_REQUIRED');}
        $digest=$scope['key_digest'];
        if(!acts_demo_wallet_scope_exclusive($db,$owner,$provider,$digest)){return $deny('ACCOUNT_SCOPE_REVIEW_REQUIRED');}
        $base=DemoWalletBaseline($db,$owner,$provider,$digest);
        if($base===null||acts_demo_wallet_baseline_data($base,true)===null){return $deny('OPENING_BASELINE_REQUIRED');}
        $history=acts_demo_wallet_history($db,$owner,$provider,$digest,$base,true,$symbol);
        if($history['state']!=='EXPECTED_BALANCES_VERIFIED'){return $deny('TERMINAL_HISTORY_REVIEW_REQUIRED');}
        $expected=acts_demo_capability_hash_balances($history['expected']);
        if($expected===null){return $deny('ACCOUNT_BALANCE_REVIEW_REQUIRED');}
        $keys=acts_api_unseal($provider,$profile['encrypted_credentials']);
        if(hash('sha256',$provider.':'.$keys['key'])!==$digest){return $deny('PROFILE_REVIEW_REQUIRED');}
        $current=static fn():bool=>acts_demo_capability_safe_posture($db)&&ApiProfile($db,$provider)===$profile&&DemoAutoPlan($db,$planId)===$plan&&
            acts_demo_wallet_scope_exclusive($db,$owner,$provider,$digest)&&DemoWalletBaseline($db,$owner,$provider,$digest)===$base&&
            acts_demo_wallet_history($db,$owner,$provider,$digest,$base,true,$symbol)===$history;
        $started=hrtime(true);$start=(int)floor(microtime(true)*1000);$sources=[];$parsed=[];$matched=false;$balances=null;$state='READ_ONLY_CAPABILITIES_OBSERVED';$meta=null;
        foreach(['account','instrument','fee','price_band','exit_book'] as $action){
            if(!$current()){$state='PROFILE_OR_STATE_CHANGED';break;}
            if(!acts_demo_account_observation_fresh($started,hrtime(true))){$state='SOURCE_WINDOW_EXPIRED';break;}
            $requests++;
            try{
                $signed=in_array($action,['account','fee'],true);
                $reply=$fixture===null?acts_demo_capability_local_read($provider,$action,$symbol,$signed?$keys:[]):
                    $fixture($provider,$action,$action==='account'?[]:['symbol'=>$symbol],$signed?$keys:[]);
            }catch(Throwable $e){$reply=['status'=>0,'body'=>''];}
            $at=(int)floor(microtime(true)*1000);$status=is_int($reply['status']??null)&&$reply['status']>=0&&$reply['status']<=599?$reply['status']:0;
            $raw=is_string($reply['body']??null)?$reply['body']:'';
            $s=['action'=>$action,'status'=>$status,'observed_ms'=>$at,'response_sha256'=>hash('sha256',$raw)];
            $sources[]=$s;$i=count($sources)-1;
            if(!$current()){$state='PROFILE_OR_STATE_CHANGED';break;}
            if(!acts_demo_account_observation_fresh($started,hrtime(true))){$state='SOURCE_WINDOW_EXPIRED';break;}
            if($action==='account'){
                $balances=acts_demo_wallet_snapshot($provider,$reply);
                if(!acts_demo_account_verified($provider,$reply)||$balances===null){$state='ACCOUNT_REVIEW_REQUIRED';break;}
                if(acts_demo_wallet_compare($history['expected'],$balances)!==[]){$state='BALANCE_MISMATCH_REVIEW_REQUIRED';break;}
                $matched=true; // store normalized matched projection only, never raw account body/UID
            }elseif($action==='instrument'){
                $parsed['filters']=acts_demo_instrument_filters($provider,$symbol,$reply);
                if($parsed['filters']===null){$state='METADATA_REVIEW_REQUIRED';break;}$meta=$raw;$sources[$i]['body']=$raw;
            }elseif($action==='fee'){
                $parsed['buy_fee']=acts_demo_fee_rate($provider,$symbol,$reply,$at,'buy');$parsed['sell_fee']=acts_demo_fee_rate($provider,$symbol,$reply,$at,'sell');
                if($parsed['buy_fee']===null||$parsed['sell_fee']===null){$state='FEE_REVIEW_REQUIRED';break;}$sources[$i]['body']=$raw;
            }elseif($action==='price_band'){
                $parsed['buy_band']=acts_demo_band_bounds($provider,$symbol,$meta,$reply,$at,'buy');$parsed['sell_band']=acts_demo_band_bounds($provider,$symbol,$meta,$reply,$at,'sell');
                if($parsed['buy_band']===null||$parsed['sell_band']===null){$state='PRICE_BAND_REVIEW_REQUIRED';break;}$sources[$i]['body']=$raw;
            }else{
                $parsed['book']=acts_demo_exit_book($provider,$symbol,$reply,$at);
                if($parsed['book']===null){$state='BOOK_REVIEW_REQUIRED';break;}$sources[$i]['body']=$raw;
            }
        }
        $finish=(int)floor(microtime(true)*1000);
        if($state==='READ_ONLY_CAPABILITIES_OBSERVED'){
            if(!$current()){$state='PROFILE_OR_STATE_CHANGED';}
            elseif(!acts_demo_account_observation_fresh($started,hrtime(true))||$finish-$start>15000||count($sources)!==5||$finish-$sources[2]['observed_ms']>10000||$finish-$sources[3]['observed_ms']>10000||
                acts_demo_fee_rate($provider,$symbol,['status'=>200,'body'=>$sources[2]['body']],$finish,'buy')===null||
                acts_demo_fee_rate($provider,$symbol,['status'=>200,'body'=>$sources[2]['body']],$finish,'sell')===null||
                acts_demo_band_bounds($provider,$symbol,$meta,['status'=>200,'body'=>$sources[3]['body']],$finish,'buy')===null||
                acts_demo_band_bounds($provider,$symbol,$meta,['status'=>200,'body'=>$sources[3]['body']],$finish,'sell')===null||
                acts_demo_exit_book($provider,$symbol,['status'=>200,'body'=>$sources[4]['body']],$finish)===null){$state='SOURCE_WINDOW_EXPIRED';}
        }
        $mode=$env==='test'?'TEST_FIXTURE_ONLY':'LOCAL_READ_ONLY';
        $data=['version'=>'demo_capability_receipt_v2','plan_sha256'=>acts_demo_capability_plan_hash($plan),'owner'=>$owner,'provider'=>$provider,'symbol'=>$symbol,'plan_id'=>$planId,'scope'=>$scope,
            'mode'=>$mode,'state'=>$state,'opening_sha256'=>$base['evidence_sha256'],'history_sha256'=>$history['history_sha256'],
            'expected_balances_sha256'=>$expected,'account_matched'=>$matched,'matched_balances'=>$matched?$balances:null,
            'sources'=>$sources,'parsed'=>$parsed,'started_ms'=>$start,'finished_ms'=>$finish,'authorization'=>$confirm,'execution_allowed'=>false];
        $body=json_encode($data,JSON_THROW_ON_ERROR);
        $id=DemoCapabilityReceiptNew($db,$owner,$provider,$symbol,$planId,$scope,$mode,$state,$finish,$body,hash('sha256',$body));
        $row=DemoCapabilityReceipt($db,$owner,$provider,$symbol);
        if($id<1||$row===null||(int)$row['id']!==$id||acts_demo_capability_receipt_verify($row,$owner,$provider,$symbol)!==$data){
            return $deny('RECEIPT_REVIEW_REQUIRED',$requests);}
        return $deny($state,$requests)+['receipt_id'=>$id,'mode'=>$mode,'account_matched'=>$matched,
            'actual_probe_recorded'=>$mode==='LOCAL_READ_ONLY','capability_success'=>$state==='READ_ONLY_CAPABILITIES_OBSERVED',
            'actual_order_permission_verified'=>false];
    }catch(Throwable $e){return $deny('CAPABILITY_REVIEW_REQUIRED',$requests);}
    finally{mysqli_execute_query($db,'SELECT RELEASE_LOCK(?)',[$lock]);}
}
