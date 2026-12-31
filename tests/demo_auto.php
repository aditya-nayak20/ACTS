<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='test'||getenv('ACTS_DB_NAME')!=='acts_test') { exit(1); }
require __DIR__.'/../private/services/demo_readiness.php';
require_once __DIR__.'/../private/models/user.php';
require_once __DIR__.'/../private/services/demo_chart.php';
require_once __DIR__.'/../private/services/strategy.php';
require_once __DIR__.'/../private/services/demo_instrument.php';
require_once __DIR__.'/demo_instrument_fixture.php';
require_once __DIR__.'/../private/services/demo_local_preflight.php';
require_once __DIR__.'/../private/services/demo_capability_receipt.php';
function auto_demo_expect(bool $ok,string $m):void { if(!$ok){throw new RuntimeException($m);} }
$db=acts_app_db();
$owner=UserNew($db,['email'=>'demo-auto-fixture@example.invalid','display_name'=>'Demo auto fixture','role'=>'admin',
    'password_hash'=>password_hash(bin2hex(random_bytes(20)),PASSWORD_BCRYPT)]);
$session=['acts_user_id'=>$owner];
$prior=(int)mysqli_fetch_row(mysqli_query($db,"SELECT status FROM app_role_permission WHERE user=0 AND role='admin' AND permission_key='admin.status.view'"))[0];
mysqli_execute_query($db,"UPDATE app_role_permission SET status=1 WHERE user=0 AND role='admin' AND permission_key='admin.status.view'");
putenv('ACTS_API_SETTINGS_SOURCE=database');putenv('ACTS_API_MASTER_KEY='.str_repeat('12',32));putenv('ACTS_ENABLE_DEMO_EXCHANGES=1');
putenv('ACTS_ENABLE_DEMO_ORDERS=1');putenv('ACTS_ENABLE_DEMO_AUTOMATION=1');
$now=1800000000000;
try {
    $strategy=acts_strategy_create_version($db,$session,'USDT','Demo auto momentum fixture','100.00',true,'momentum','0.00');
    auto_demo_expect($strategy>0&&acts_strategy_action($db,$session,'approve',$strategy)&&acts_strategy_action($db,$session,'enable',$strategy,'100.00'),'Demo strategy approval failed.');
    $creds=['key'=>'fixture-key-demo-auto','secret'=>'fixture-secret-demo-auto'];
    foreach (['bybit_demo','binance_testnet'] as $provider) {
        auto_demo_expect(acts_api_profile_change($db,$session,$provider,'save',$creds)&&acts_api_profile_change($db,$session,$provider,'enable'),'Profile failed.');
        $f=['provider'=>$provider,'symbol'=>'BTCUSDT','strategy_id'=>$strategy,'quantity'=>'0.001','max_daily_attempts'=>1];
        auto_demo_expect(!acts_demo_auto_enable($db,$session,$f,'YES')&&acts_demo_auto_enable($db,$session,$f,'ENABLE DEMO AUTO'),'Explicit plan approval failed.');
    }
    $plans=array_column(DemoAutoPlans($db,$owner),null,'provider');
    // Five extra pairs are configurable without touching the existing BTC plans.
    $extra=['ETHUSDT','BNBUSDT','SOLUSDT','XRPUSDT','DOGEUSDT'];
    foreach($extra as $symbol) {
        $f=['provider'=>'binance_testnet','symbol'=>$symbol,'strategy_id'=>$strategy,'quantity'=>'0.001','max_daily_attempts'=>2];
        auto_demo_expect(acts_demo_auto_control($db,$session,'save',$f),'Dynamic pair not saved.');
    }
    $binance=array_column(array_filter(DemoAutoPlans($db,$owner),static fn($p)=>$p['provider']==='binance_testnet'),null,'symbol');
    auto_demo_expect(count($binance)===6&&count(DemoAutoPlans($db,$owner,true))===2,'New pairs were not OFF.');
    foreach($extra as $symbol) {
        $id=(int)$binance[$symbol]['id'];
        auto_demo_expect(!acts_demo_auto_control($db,$session,'on',[],$id,'YES')&&
            acts_demo_auto_control($db,$session,'on',[],$id,'ENABLE DEMO AUTO')&&
            (int)DemoAutoPlan($db,$id)['status']===1,'Dynamic ON failed.');
        auto_demo_expect(acts_demo_auto_control($db,$session,'off',[],$id)&&
            (int)DemoAutoPlan($db,$id)['status']===0,'Dynamic OFF failed.');
    }
    $id=(int)$binance['ETHUSDT']['id'];
    auto_demo_expect(acts_demo_chart_plan($db,$session,$id)!==null&&acts_demo_chart_plan($db,['acts_user_id'=>$owner+1],$id)===null,'Chart ownership or OFF viewing failed.');
    auto_demo_expect(!acts_demo_auto_control($db,['acts_user_id'=>$owner+1],'on',[],$id,'ENABLE DEMO AUTO'),'Unauthorized ON.');
    $f=['provider'=>'binance_testnet','symbol'=>'ETHUSDT','strategy_id'=>$strategy,'quantity'=>'0.002','max_daily_attempts'=>3];
    auto_demo_expect(acts_demo_auto_control($db,$session,'on',[],$id,'ENABLE DEMO AUTO')&&acts_demo_auto_control($db,$session,'save',$f)&&
        (int)DemoAutoPlan($db,$id)['status']===0&&DemoAutoPlan($db,$id)['quantity']==='0.002'&&count(DemoAutoPlans($db,$owner,true))===2,
        'Updating pair did not save OFF or changed active list.');

    putenv('ACTS_API_MASTER_KEY');
    try{
        $pf=acts_demo_local_preflight($db,$session);$count=0;
        auto_demo_expect($pf!==null&&!$pf['safe_read_only_posture']&&!$pf['actual_account_verified']&&$pf['external_requests']===0&&!$pf['credentials_decrypted'],
            'Order-on posture or credentials misreported.');
        foreach($pf['providers'] as $p){
            foreach($p['plans'] as $plan){
                if($plan['enabled']){
                    $count++;auto_demo_expect($plan['approved_configuration_valid']&&$plan['instrument_command']==='php scripts/demo-instrument.php '.$owner.' '.$plan['id'],
                        'Enabled plan not dynamic owner-scoped command.');
                }else{auto_demo_expect($plan['instrument_command']===null,'Disabled pair received capture command.');}
            }
        }
        auto_demo_expect($count===2,'Enabled dynamic plan count mismatch.');
    }finally{putenv('ACTS_API_MASTER_KEY='.str_repeat('12',32));}
    echo "PASS: local preflight actual enabled owner/plan commands, disabled dynamic pairs excluded, order-on unsafe posture, no key needed.\n";
    $ready=acts_demo_readiness($db,$session);
    auto_demo_expect($ready!==null&&$ready['enabled_plan_count']===2&&$ready['external_requests']===0&&
        !$ready['actual_account_connection_verified']&&!$ready['actual_scheduler_verified']&&!$ready['live'],'Local readiness claimed actual connection.');
    foreach($ready['provider_reports'] as $r){
        auto_demo_expect($r['state']==='LOCAL_CHECKS_PENDING'&&$r['profile']==='PROFILE_DECRYPTED_LOCAL_ONLY'&&
            !$r['opening_baseline_valid']&&$r['enabled_plans']===1&&$r['plans'][0]['configuration_valid']&&
            in_array('CURRENT_ACCOUNT_OPENING_BASELINE_REQUIRED',$r['blockers'],true),'Local readiness missed baseline or enabled plan.');
    }
    auto_demo_expect(!str_contains(json_encode($ready),$creds['key'])&&!str_contains(json_encode($ready),$creds['secret'])&&
        !str_contains(json_encode($ready),hash('sha256','binance_testnet:'.$creds['key'])),'Readiness leaked private profile evidence.');
    auto_demo_expect(acts_demo_readiness($db,['acts_user_id'=>$owner+1000000])===null,'Unauthorized readiness access accepted.');
    // Distinct fictional credential generation from manual gateway fixtures;
    // capture actual fixture account baseline explicitly before auto submit.
    $accountFixture=static function(string $provider):array {
        $data=$provider==='binance_testnet'?['accountType'=>'SPOT','canTrade'=>true,'balances'=>[['asset'=>'USDT','free'=>'100','locked'=>'0']]]:
            ['retCode'=>0,'result'=>['list'=>[['accountType'=>'UNIFIED','coin'=>[['coin'=>'USDT','walletBalance'=>'100','equity'=>'100','locked'=>'0',
                'spotBorrow'=>'0','borrowAmount'=>'0','accruedInterest'=>'0','totalOrderIM'=>'0','totalPositionIM'=>'0','totalPositionMM'=>'0','unrealisedPnl'=>'0','bonus'=>'0','spotHedgingQty'=>'0']]]]]];
        return ['status'=>200,'body'=>json_encode($data,JSON_THROW_ON_ERROR)];
    };
    foreach(['binance_testnet','bybit_demo'] as $provider){
        auto_demo_expect(acts_demo_wallet_reconcile($db,$session,$provider,'baseline','CAPTURE DEMO OPENING',$accountFixture)['state']==='OPENING_BASELINE_CAPTURED','Auto owner baseline fixture failed.');
    }
    // Explicit capability probe is strictly read-only transport and requires
    // paused entries + orders/automation OFF even in disposable fixtures.
    $capCalls=[];$capMode='good';$capConfirm='CHECK READ-ONLY DEMO CAPABILITIES';
    $capFixture=static function(string $provider,string $action,array $intent,array $keys)use(&$capCalls,&$capMode,$accountFixture,$db,$session):array{
        $capCalls[]=$action;
        auto_demo_expect(in_array($action,['account','instrument','fee','price_band','exit_book'],true),'Capability probe reached non-read transport.');
        if($action==='account'){
            auto_demo_expect($keys!==[],'Signed account missing fixture credentials.');
            if($capMode==='rotate'){auto_demo_expect(acts_api_profile_change($db,$session,$provider,'disable'),'Same-key fixture rotation failed.');}
            $r=$accountFixture($provider);$n=json_decode($r['body'],true,32,JSON_THROW_ON_ERROR);
            $n['privateFixtureMarker']='PRIVATE_FIXTURE_ACCOUNT_ID';
            if($capMode==='balance_mismatch'){
                if($provider==='binance_testnet'){$n['balances'][0]['free']='90';}
                else{$n['result']['list'][0]['coin'][0]['walletBalance']='90';$n['result']['list'][0]['coin'][0]['equity']='90';}
            }
            return ['status'=>200,'body'=>json_encode($n,JSON_THROW_ON_ERROR)];
        }
        if($action==='fee'){
            auto_demo_expect($keys!==[],'Signed fee missing fixture credentials.');
            return demo_fee_fixture($provider,$intent['symbol'],$capMode==='fee_fail'?'fee_unavailable':'good');
        }
        auto_demo_expect($keys===[],'Public capability source received fixture key.');
        if($action==='instrument'){return demo_instrument_fixture($provider,$intent['symbol'],$capMode==='metadata_bad'?'wrong_symbol':'good');}
        if($action==='price_band'){return demo_price_band_fixture($provider,$intent['symbol'],$capMode==='band_bad'?'band_wrong_symbol':'good');}
        return demo_exit_book_fixture($provider,$intent['symbol'],$capMode==='book_bad'?'wrong_symbol':'hold');
    };
    $id=(int)$plans['binance_testnet']['id'];
    auto_demo_expect(acts_demo_capability_probe($db,$session,$id,$capConfirm,$capFixture)['state']==='PAUSE_AND_DEMO_ORDERS_AUTOMATION_OFF_REQUIRED'&&
        $capCalls===[],'Orders ON allowed capability transport.');
    putenv('ACTS_ENABLE_DEMO_ORDERS=0');putenv('ACTS_ENABLE_DEMO_AUTOMATION=0');
    try{
        foreach($plans as $provider=>$plan){
            $id=(int)$plan['id'];$before=count($capCalls);
            auto_demo_expect(acts_demo_capability_probe($db,$session,$id,'',$capFixture)['state']==='CONFIRMATION_REQUIRED'&&
                acts_demo_capability_probe($db,['acts_user_id'=>$owner+1000000],$id,$capConfirm,$capFixture)['state']==='DISABLED_OR_DENIED'&&
                acts_demo_capability_probe($db,$session,(int)$binance['ETHUSDT']['id'],$capConfirm,$capFixture)['state']==='ENABLED_APPROVED_PLAN_REQUIRED'&&
                acts_demo_capability_local_read($provider,'account','BTCUSDT',[])['status']===0&&count($capCalls)===$before,'Unauthorized/default/local fixture probe used transport.');
            $r=acts_demo_capability_probe($db,$session,$id,$capConfirm,$capFixture);
            auto_demo_expect($r['state']==='READ_ONLY_CAPABILITIES_OBSERVED'&&$r['mode']==='TEST_FIXTURE_ONLY'&&$r['read_requests']===5&&$r['account_matched']&&
                !$r['actual_probe_recorded']&&!$r['actual_order_permission_verified']&&!$r['execution_allowed']&&!$r['live']&&
                array_slice($capCalls,$before)===['account','instrument','fee','price_band','exit_book'],'Capability fixture failed: '.$r['state']);
            $row=DemoCapabilityReceipt($db,$owner,$provider,'BTCUSDT');$value=acts_demo_capability_receipt_verify($row,$owner,$provider,'BTCUSDT');
            auto_demo_expect($value!==null&&!isset($value['sources'][0]['body'])&&
                !str_contains($row['evidence_body'],'PRIVATE_FIXTURE_ACCOUNT_ID')&&!str_contains($row['evidence_body'],$creds['key'])&&
                !str_contains($row['evidence_body'],$creds['secret'])&&!DemoCapabilityReceiptUpdate($db,(int)$row['id'],[])&&
                !DemoCapabilityReceiptStat($db,(int)$row['id'],0),'Receipt exposed raw account/credential or was mutable.');
            $capNow=$value['finished_ms'];
            $gate=acts_demo_local_protection_requirement($db,$session,$id,$capNow);
            auto_demo_expect($gate['state']==='FIXTURE_NOT_LOCAL_CAPABILITY'&&$gate['fixture_integrity_matched']&&!$gate['execution_allowed']&&$gate['external_requests']===0,
                'Exact fixture readiness failed or authorized: '.$gate['state']);
            auto_demo_expect(acts_demo_local_protection_requirement($db,$session,$id,$capNow+16000)['state']==='CAPABILITY_STALE'&&
                acts_demo_local_protection_requirement($db,['acts_user_id'=>$owner+1000000],$id,$capNow)['state']==='DENIED','Stale/foreign readiness accepted.');
            $original=DemoAutoPlan($db,$id);
            mysqli_execute_query($db,'UPDATE app_demo_auto_plan SET quantity=? WHERE id=?',['0.00012345',$id]);
            try{auto_demo_expect(acts_demo_local_protection_requirement($db,$session,$id,$capNow)['state']==='PLAN_CHANGED','Changed exact plan accepted.');}
            finally{mysqli_execute_query($db,'UPDATE app_demo_auto_plan SET quantity=? WHERE id=?',[$original['quantity'],$id]);}
            // Historical v1 receipts remain readable but cannot satisfy exact plan binding.
            $legacy=$value;$legacy['version']='demo_capability_receipt_v1';unset($legacy['plan_sha256']);
            $legacyBody=json_encode($legacy,JSON_THROW_ON_ERROR);
            mysqli_execute_query($db,'UPDATE app_demo_capability_receipt SET evidence_body=?,evidence_sha256=? WHERE id=?',
                [$legacyBody,hash('sha256',$legacyBody),$row['id']]);
            try{auto_demo_expect(acts_demo_local_protection_requirement($db,$session,$id,$capNow)['state']==='EXACT_PLAN_RECEIPT_REQUIRED','Legacy receipt accepted.');}
            finally{mysqli_execute_query($db,'UPDATE app_demo_capability_receipt SET evidence_body=?,evidence_sha256=? WHERE id=?',
                [$row['evidence_body'],$row['evidence_sha256'],$row['id']]);}
            foreach(['balance_mismatch'=>'BALANCE_MISMATCH_REVIEW_REQUIRED','metadata_bad'=>'METADATA_REVIEW_REQUIRED','fee_fail'=>'FEE_REVIEW_REQUIRED',
                'band_bad'=>'PRICE_BAND_REVIEW_REQUIRED','book_bad'=>'BOOK_REVIEW_REQUIRED'] as $capMode=>$expect){
                $bad=acts_demo_capability_probe($db,$session,$id,$capConfirm,$capFixture);
                $latest=DemoCapabilityReceipt($db,$owner,$provider,'BTCUSDT');
                $meta=mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT id,status,profile_revision FROM app_api_profile WHERE user=0 AND provider=?',[$provider]));
                $pre=acts_demo_preflight_capability($db,$owner,$provider,'BTCUSDT',$meta,(int)floor(microtime(true)*1000));
                auto_demo_expect($bad['state']===$expect&&$latest['result_state']===$expect&&$pre['state']==='LATEST_'.$expect&&
                    acts_demo_capability_receipt_verify($latest,$owner,$provider,'BTCUSDT')!==null&&
                    acts_demo_local_protection_requirement($db,$session,$id)['state']==='LATEST_CAPABILITY_FAILED','Failed latest capability fell back or lacked evidence: '.$bad['state']);
            }
            $capMode='rotate';$r=acts_demo_capability_probe($db,$session,$id,$capConfirm,$capFixture);
            auto_demo_expect($r['state']==='PROFILE_OR_STATE_CHANGED'&&$r['read_requests']===1&&
                acts_api_profile_change($db,$session,$provider,'enable'),'Profile changed during probe but extra reads occurred.');
            $meta=mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT id,status,profile_revision FROM app_api_profile WHERE user=0 AND provider=?',[$provider]));
            auto_demo_expect(acts_demo_preflight_capability($db,$owner,$provider,'BTCUSDT',$meta,(int)floor(microtime(true)*1000))['profile_binding']==='EARLIER_OR_DISABLED_PROFILE',
                'Same-key rotated receipt treated as current.');
            $capMode='good';$r=acts_demo_capability_probe($db,$session,$id,$capConfirm,$capFixture);
            auto_demo_expect($r['state']==='READ_ONLY_CAPABILITIES_OBSERVED','Fresh generation capability fixture failed.');
            auto_demo_expect(acts_api_profile_change($db,$session,$provider,'disable')&&
                acts_api_profile_change($db,$session,$provider,'enable')&&acts_demo_local_protection_requirement($db,$session,$id)['state']==='PROFILE_CHANGED',
                'Successful capability accepted after same-key revision change.');
            $r=acts_demo_capability_probe($db,$session,$id,$capConfirm,$capFixture);
            auto_demo_expect($r['state']==='READ_ONLY_CAPABILITIES_OBSERVED','Recheck after profile rotation failed.');
            $latest=DemoCapabilityReceipt($db,$owner,$provider,'BTCUSDT');
            mysqli_execute_query($db,'UPDATE app_demo_capability_receipt SET evidence_body=? WHERE id=?',['{}',$latest['id']]);
            try{auto_demo_expect(acts_demo_preflight_capability($db,$owner,$provider,'BTCUSDT',$meta,(int)floor(microtime(true)*1000))['state']==='CAPABILITY_RECEIPT_REVIEW_REQUIRED'&&
                acts_demo_local_protection_requirement($db,$session,$id)['state']==='CAPABILITY_INTEGRITY_REVIEW_REQUIRED','Tampered latest receipt fallback.');}
            finally{mysqli_execute_query($db,'UPDATE app_demo_capability_receipt SET evidence_body=? WHERE id=?',[$latest['evidence_body'],$latest['id']]);}
            putenv('ACTS_API_MASTER_KEY');
            try{auto_demo_expect(acts_demo_preflight_capability($db,$owner,$provider,'BTCUSDT',$meta,(int)floor(microtime(true)*1000))['state']==='TEST_FIXTURE_ONLY_NOT_ACTUAL_CAPABILITY'&&
                acts_demo_local_protection_requirement($db,$session,$id,(int)$latest['observed_ms'])['state']==='FIXTURE_NOT_LOCAL_CAPABILITY'&&
                DemoCapabilityReceipt($db,$owner+1000000,$provider,'BTCUSDT')===null&&count(DemoExchangeOrders($db,$owner,$provider))===0,
                'Metadata reader decrypted keys, leaked data or treated fixture as actual order capability.');}
            finally{putenv('ACTS_API_MASTER_KEY='.str_repeat('12',32));}
        }
    }finally{putenv('ACTS_ENABLE_DEMO_ORDERS=1');putenv('ACTS_ENABLE_DEMO_AUTOMATION=1');}
    echo "PASS: explicit safe-posture capability fixture account/metadata/signed BUY+SELL fee/bands/book, no order transport, latest failure no fallback, profile rotation and tamper, no key/raw account leak or fixture actual claim.\n";
    echo "PASS: prospective local protective evidence exact plan, owner, fresh latest receipt, historical v1 denied, fixture never local, no credentials or orders.\n";
    // Fixture-only public metadata evidence, never a real exchange call.
    $instrumentCalls=0;
    $instrument=static function(string $provider,string $symbol)use(&$instrumentCalls):array{
        $instrumentCalls++;return demo_instrument_fixture($provider,$symbol,'good');
    };
    foreach($plans as $provider=>$plan){
        $id=(int)$plan['id'];$before=$instrumentCalls;
        auto_demo_expect(acts_demo_instrument_capture($db,['acts_user_id'=>$owner+1000000],$id,$instrument)['state']==='DISABLED_OR_DENIED'&&$instrumentCalls===$before,'Foreign access made instrument request.');
        $r=acts_demo_instrument_capture($db,$session,$id,$instrument);
        auto_demo_expect($r['state']==='INSTRUMENT_EVIDENCE_SAVED'&&!$r['execution_allowed']&&!$r['live']&&$instrumentCalls===$before+1,'Instrument evidence capture failed.');
        $digest=hash('sha256',$provider.':'.$creds['key']);$row=DemoInstrumentEvidence($db,$owner,$provider,'BTCUSDT',$digest);
        $filters=acts_demo_instrument_verified($row,$owner,$provider,'BTCUSDT',$digest,time());
        auto_demo_expect($filters!==null&&DemoInstrumentEvidence($db,$owner+1000000,$provider,'BTCUSDT',$digest)===null&&
            acts_demo_instrument_verified($row,$owner+1000000,$provider,'BTCUSDT',$digest,time())===null&&
            acts_demo_instrument_verified($row,$owner,$provider,'BTCUSDT',$digest,(int)$row['observed_at']+61)===null&&
            acts_demo_instrument_verified($row,$owner,$provider,'BTCUSDT',$digest,(int)$row['observed_at']-1)===null&&
            acts_demo_instrument_verified(array_replace($row,['response_body'=>'{}']),$owner,$provider,'BTCUSDT',$digest,time())===null,
            'Owner/freshness/hash check failed.');
        foreach([['0.001','50000','INSTRUMENT_BASIC_FILTERS_MATCH'],['0.00015','50000','QUANTITY_INCREMENT'],
            ['0.001','50000.001','PRICE_INCREMENT'],['0.0001','50000','NOTIONAL_RANGE'],['0.02','50000','NOTIONAL_RANGE'],
            ['11','1','QUANTITY_RANGE']] as [$q,$p,$state]){
            auto_demo_expect(acts_demo_instrument_match($filters,$q,$p)===$state,'Unexpected exact instrument preview: '.$state);
        }
        auto_demo_expect(acts_demo_instrument_filters($provider,'ETHUSDT',['status'=>200,'body'=>$row['response_body']])===null&&
            acts_demo_instrument_filters($provider,'BTCUSDT',['status'=>503,'body'=>$row['response_body']])===null&&
            acts_demo_instrument_filters($provider,'BTCUSDT',['status'=>200,'body'=>str_replace('"0.01','"0.000000001',$row['response_body'])])===null,
            'Invalid provider response admitted.');
        auto_demo_expect(!DemoInstrumentEvidenceUpdate($db,(int)$row['id'],[])&&!DemoInstrumentEvidenceStat($db,(int)$row['id'],0),'Evidence mutation allowed.');
    }
    auto_demo_expect(acts_demo_instrument_capture($db,$session,(int)$binance['ETHUSDT']['id'],$instrument)['state']==='PLAN_UNAVAILABLE','Disabled plan captured metadata.');
    echo "PASS: both sandbox instrument receipts, exact filter boundaries, owner isolation, freshness, tamper and disabled-plan checks (read-only preview).\n";
    $calls=[];$price=['49800.00','49900.00','50000.00'];
    $market=static function(string $provider,string $symbol)use(&$now,&$price):array {
        $bars=[];
        foreach ($price as $i=>$p) {
            $time=$now-(3-$i)*60000;
            $bars[]=[$provider==='bybit_demo'?(string)$time:$time,$p,$p,$p,$p,'1',$provider==='bybit_demo'?'100':$time+59999];
        }
        $data=$provider==='bybit_demo'?['retCode'=>0,'result'=>['category'=>'spot','symbol'=>$symbol,'list'=>array_reverse($bars)]]:$bars;
        return ['status'=>200,'body'=>json_encode($data,JSON_THROW_ON_ERROR)];
    };
    $order=static function(string $provider,string $action,array $intent,array $keys)use(&$calls,$accountFixture,$instrument):array {
        $calls[]=[$provider,$action];
        if ($action==='account') { return $accountFixture($provider); }
        elseif ($action==='instrument') { auto_demo_expect($keys===[],'Public auto metadata got credentials.');return $instrument($provider,$intent['symbol']); }
        elseif ($action==='fee') { auto_demo_expect($keys!==[],'Signed fee missing credentials.');return demo_fee_fixture($provider,$intent['symbol']); }
        elseif ($action==='price_band') { auto_demo_expect($keys===[],'Public auto price band got credentials.');return demo_price_band_fixture($provider,$intent['symbol']); }
        elseif ($action==='submit') { $d=$provider==='binance_testnet'?['symbol'=>$intent['symbol'],'orderId'=>42,'clientOrderId'=>$intent['client_id']]:
            ['retCode'=>0,'result'=>['orderId'=>'demo-auto-42','orderLinkId'=>$intent['client_id']]]; }
        else { $d=$provider==='binance_testnet'?['symbol'=>$intent['symbol'],'orderId'=>42,'clientOrderId'=>$intent['client_id'],'origQty'=>$intent['quantity'],'price'=>$intent['limit_price'],
            'executedQty'=>$intent['quantity'],'type'=>'LIMIT','side'=>'BUY','status'=>'FILLED']:
            ['retCode'=>0,'result'=>['category'=>'spot','list'=>[['symbol'=>$intent['symbol'],'orderId'=>'demo-auto-42','orderLinkId'=>$intent['client_id'],
                'qty'=>$intent['quantity'],'price'=>$intent['limit_price'],'cumExecQty'=>$intent['quantity'],'orderType'=>'Limit','side'=>'Buy','orderStatus'=>'Filled']]]]; }
        return ['status'=>200,'body'=>json_encode($d,JSON_THROW_ON_ERROR)];
    };
    auto_demo_expect(acts_demo_auto_tick_logged($db,$session,(int)$plans['bybit_demo']['id'],$market,$order,$now)['state']==='EMERGENCY_STOP'&&$calls===[],'Stopped demo auto sent request.');
    auto_demo_expect(RiskControlStat($db,1,$owner,0),'Resume fixture failed.');
    foreach($plans as $provider=>$plan){
        $id=(int)$plan['id'];
        $invalid=static fn():array=>['status'=>200,'body'=>'[]'];
        auto_demo_expect(acts_demo_auto_tick_logged($db,$session,$id,$invalid,$order,$now)['state']==='MARKET_UNVERIFIED','Invalid feed accepted.');
        $failInstrument=static fn(string $p,string $a,array $i,array $k):array=>$a==='fee'?['status'=>503,'body'=>'']:$order($p,$a,$i,$k);
        $now-=60000;
        $denied=acts_demo_auto_tick_logged($db,$session,$id,$market,$failInstrument,$now);
        $now+=60000;
        auto_demo_expect($denied['state']==='FEE_REVIEW_REQUIRED'&&!$denied['submit_attempted']&&
            DemoExchangeOrder($db,$owner,$provider,$denied['client_id'])===null,'Auto BUY bypassed failed metadata refresh.');
        $r=acts_demo_auto_tick_logged($db,$session,$id,$market,$order,$now);
        auto_demo_expect($r['state']==='ACKNOWLEDGED_CHECK_STATUS' &&!$r['live'],'Automatic demo submit failed.');
        $j=DemoExchangeOrder($db,$owner,$provider,$r['client_id']);
        $e=DemoInstrumentEvidence($db,$owner,$provider,$plan['symbol'],hash('sha256',$provider.':'.$creds['key']));
        auto_demo_expect((int)$j['instrument_evidence_id']===(int)$e['id']&&$j['instrument_evidence_sha256']===$e['evidence_sha256']&&$e['band_response_body']!==null&&$e['fee_response_body']!==null,'Auto order not bound to exact instrument, band and fee evidence.');
        auto_demo_expect(acts_demo_protection_rule($j)!==null,'Automatic BUY missing frozen protection rule.');
        $creation=acts_demo_order_creation_scope_verify($j);
        auto_demo_expect($creation!==null&&$creation['origin']==='DEMO_GATEWAY'&&$creation['mode']==='TEST_FIXTURE_ONLY'&&
            !$creation['execution_authority'],'Automatic BUY missing creation provenance.');
        auto_demo_expect(RiskControlStat($db,0,$owner,1),'Pause with an unresolved auto order.');
        $r=acts_demo_auto_tick_logged($db,$session,$id,$market,$order,$now);
        auto_demo_expect($r['state']==='TERMINAL'&&$r['auto_recovery'],'Automatic status-only recovery failed while entries paused.');
        auto_demo_expect(RiskControlStat($db,1,$owner,0),'Resume isolated fixture.');
        $before=count($calls);
        auto_demo_expect(acts_demo_auto_tick_logged($db,$session,$id,$market,$order,$now)['state']==='DUPLICATE_CANDLE'&&count($calls)===$before,'Same candle re-submitted.');
    }
    $now+=60000;
    foreach($plans as $provider=>$plan) {
        auto_demo_expect(acts_demo_auto_tick_logged($db,$session,(int)$plan['id'],$market,$order,$now)['state']==='DAILY_ATTEMPT_LIMIT','Daily attempt limit failed.');
    }
    $id=(int)$plans['bybit_demo']['id'];
    auto_demo_expect(DemoAutoPlanStat($db,$id,$owner,0)&&acts_demo_auto_tick_logged($db,$session,$id,$market,$order,$now)['state']==='PLAN_DISABLED','Disabled plan ran.');
    auto_demo_expect(acts_demo_market_candles('binance_testnet','BTCUSDT',$market('binance_testnet','BTCUSDT'),$now+300000)===null,'Stale candle accepted.');
    auto_demo_expect(RiskControlStat($db,0,$owner,1),'Stop fixture failed.');
    auto_demo_expect(acts_demo_auto_tick_logged($db,$session,(int)$plans['binance_testnet']['id'],$market,$order,$now)['state']==='EMERGENCY_STOP','Emergency stop not enforced.');
    putenv('ACTS_ENABLE_DEMO_AUTOMATION');auto_demo_expect(acts_demo_auto_tick_logged($db,$session,$id,$market,$order,$now)['state']==='AUTO_DISABLED','Flag off not enforced.');
    // Move only this disposable fixture's run timestamps to a previous UTC minute.
    $planId=(int)$plans['binance_testnet']['id'];$day=intdiv(time(),86400)*86400-86400;$minute=$day+60;
    $count=(int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT COUNT(*) FROM app_demo_pilot_run WHERE user=? AND plan_id=? AND status=4',[$owner,$planId]))[0];
    auto_demo_expect($count>=5,'Scheduler did not persist run evidence.');
    mysqli_execute_query($db,'UPDATE app_demo_pilot_run SET created_at=?,created=FROM_UNIXTIME(?) WHERE user=? AND plan_id=?',[$minute,$minute,$owner,$planId]);
    $interrupted=DemoPilotRunNew($db,$owner,DemoAutoPlan($db,$planId));
    auto_demo_expect($interrupted>0,'Interrupted run fixture failed.');
    mysqli_execute_query($db,'UPDATE app_demo_pilot_run SET created_at=?,created=FROM_UNIXTIME(?) WHERE id=? AND user=?',[$minute+60,$minute+60,$interrupted,$owner]);
    $r=acts_demo_pilot_report($db,$session,$planId,2);
    auto_demo_expect($r!==null&&count($r['daily'])===2&&!$r['live']&&!$r['proves_uptime']&&
        $r['daily'][0]['finished_minutes']===0&&$r['daily'][0]['missing_finished_minutes']===1440&&
        $r['daily'][1]['started_minutes']===2&&$r['daily'][1]['finished_minutes']===1&&
        $r['daily'][1]['missing_finished_minutes']===1439&&$r['daily'][1]['incomplete_runs']===1&&
        $r['daily'][1]['acknowledged_runs']===1&&$r['daily'][1]['recovery_runs']===1&&$r['daily'][1]['review_runs']>=2,
        'Pilot coverage inflated by duplicate/incomplete minutes or lost outcomes.');
    auto_demo_expect(acts_demo_pilot_report($db,['acts_user_id'=>$owner+1000000],$planId)===null,'Cross-owner pilot evidence exposed.');
    auto_demo_expect($r['current_scope_mode']==='TEST_FIXTURE_ONLY'&&$r['daily'][1]['current_started_minutes']===1&&
        $r['daily'][1]['current_finished_minutes']===1&&$r['daily'][1]['other_or_unattested_runs']===1,
        'Actual fixture scope coverage not distinguished from legacy: '.json_encode($r['daily'][1]));
    $scope=acts_demo_pilot_scope($db,$session,DemoAutoPlan($db,$planId));
    $matched=mysqli_fetch_assoc(mysqli_execute_query($db,"SELECT * FROM app_demo_pilot_run WHERE user=? AND plan_id=? AND scope_state='MATCHED' ORDER BY id LIMIT 1",[$owner,$planId]));
    auto_demo_expect($scope!==null&&$matched!==null&&!str_contains($matched['scope_body'],$creds['key'])&&
        !str_contains($matched['scope_body'],$creds['secret']),'Scope leaked credentials or not persisted.');
    // Missing or tampered scope cannot acquire current coverage by similarity.
    mysqli_execute_query($db,'UPDATE app_demo_pilot_run SET scope_sha256=? WHERE user=? AND plan_id=? AND scope_state=?',[str_repeat('0',64),$owner,$planId,'MATCHED']);
    $tampered=acts_demo_pilot_report($db,$session,$planId,2);
    auto_demo_expect($tampered['daily'][1]['current_finished_minutes']===0&&$tampered['daily'][1]['finished_minutes']===1,'Tampered scope counted or historical record removed.');
    mysqli_execute_query($db,'UPDATE app_demo_pilot_run SET scope_sha256=SHA2(scope_body,256) WHERE user=? AND plan_id=? AND scope_state=?',[$owner,$planId,'MATCHED']);
    $revision=(int)DemoAutoPlan($db,$planId)['plan_revision'];
    auto_demo_expect(acts_api_profile_change($db,$session,'binance_testnet','disable')&&acts_api_profile_change($db,$session,'binance_testnet','enable'),
        'Fixture same-key profile revision change failed.');
    auto_demo_expect(acts_demo_pilot_report($db,$session,$planId,2)['daily'][1]['current_finished_minutes']===0,'Prior key generation counted in current scope.');
    $changed=DemoPilotRunNew($db,$owner,DemoAutoPlan($db,$planId),$scope);
    $newScope=acts_demo_pilot_scope($db,$session,DemoAutoPlan($db,$planId));
    auto_demo_expect($newScope!==null&&$newScope!==$scope&&DemoPilotRunUpdate($db,$owner,$changed,'NO_SIGNAL',false,false,$newScope)&&
        DemoPilotRun($db,$owner,$changed)['scope_state']==='CHANGED','Changed generation incorrectly matched a run.');
    auto_demo_expect(DemoAutoPlanStat($db,$planId,$owner,0)&&DemoAutoPlanStat($db,$planId,$owner,1)&&
        (int)DemoAutoPlan($db,$planId)['plan_revision']===$revision+2&&
        acts_demo_pilot_scope($db,$session,DemoAutoPlan($db,$planId))!==$newScope,'Same configuration re-enable silently reused pilot generation.');
    require_once __DIR__.'/../private/services/live_demo_evidence.php';
    $liveEvidence=acts_live_demo_evidence($db,$session);
    foreach($liveEvidence['providers'] as $pr){foreach($pr['plans'] as $livePlan){
        auto_demo_expect($livePlan['scope_mode']==='TEST_FIXTURE_ONLY'&&$livePlan['complete_days']===0&&!$livePlan['execution_allowed'],
            'Fixture run counted as local live readiness.');
    }}
    echo "PASS: future demo pilot current plan/profile generation and mode-bound scope, legacy/tamper/rotation/changed-run excluded, fixture never local coverage.\n";

    auto_demo_expect(!DemoPilotRunUpdate($db,$owner+1,$interrupted,'NO_SIGNAL',false,false),'Cross-owner pilot completion accepted.');
    echo "PASS: approved provider auto signals, one order per candle, status-only recovery, daily caps, opt-out and Emergency Stop.\n";
} finally {
    if ((int)RiskControl($db,'paper_entries')['status']===1) { RiskControlStat($db,0,$owner,1); }
    mysqli_execute_query($db,"UPDATE app_role_permission SET status=? WHERE user=0 AND role='admin' AND permission_key='admin.status.view'",[$prior]);
    mysqli_close($db);
}
