<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='test'||getenv('ACTS_DB_NAME')!=='acts_test') { exit(1); }
require __DIR__.'/../private/services/demo_reconciliation_queue.php';
require __DIR__.'/../private/services/demo_wallet_reconciliation.php';
require_once __DIR__.'/../private/models/user.php';
require_once __DIR__.'/../private/services/demo_instrument.php';
require_once __DIR__.'/demo_instrument_fixture.php';
require_once __DIR__.'/../private/services/demo_protection.php';
require_once __DIR__.'/../private/services/demo_exit_observation.php';
require_once __DIR__.'/../private/services/demo_protection_control.php';
require_once __DIR__.'/../private/services/demo_protection_consumption.php';
require_once __DIR__.'/../private/services/demo_protection_fixture_execute.php';
require_once __DIR__.'/../private/services/demo_protection_fixture_scheduler.php';
require_once __DIR__.'/../private/services/demo_protection_fixture_monitor.php';
require_once __DIR__.'/../private/services/demo_protection_audit.php';
require_once __DIR__.'/../private/services/demo_local_preflight.php';
require_once __DIR__.'/../private/services/demo_local_protection_preview.php';
require_once __DIR__.'/../private/services/live_demo_account_evidence.php';
require_once __DIR__.'/../private/services/strategy.php';
require_once __DIR__.'/../private/services/demo_trailing_preview.php';
function demo_expect(bool $ok,string $m): void { if (!$ok) { throw new RuntimeException($m); } }
$db=acts_app_db();
$ids=array_column(mysqli_fetch_all(mysqli_query($db,"SELECT id,email FROM app_user WHERE email IN ('a@example.invalid','c@example.invalid')"),MYSQLI_ASSOC),'id','email');
$admin=['acts_user_id'=>(int)$ids['c@example.invalid']];$user=['acts_user_id'=>(int)$ids['a@example.invalid']];
$otherAdmin=['acts_user_id'=>UserNew($db,['email'=>'demo-other-admin@example.invalid','display_name'=>'Other demo fixture','role'=>'admin','password_hash'=>password_hash(bin2hex(random_bytes(20)),PASSWORD_BCRYPT)])];
$prior=(int)mysqli_fetch_row(mysqli_query($db,"SELECT status FROM app_role_permission WHERE user=0 AND role='admin' AND permission_key='admin.status.view'"))[0];
mysqli_execute_query($db,"UPDATE app_role_permission SET status=1 WHERE user=0 AND role='admin' AND permission_key='admin.status.view'");
putenv('ACTS_API_SETTINGS_SOURCE=database');putenv('ACTS_API_MASTER_KEY='.str_repeat('12',32));putenv('ACTS_ENABLE_DEMO_EXCHANGES=1');
putenv('ACTS_ENABLE_DEMO_ORDERS=1');
try {
    $credentials=['key'=>'fixture-key-demo','secret'=>'fixture-secret-demo'];
    $base=['symbol'=>'BTCUSDT','side'=>'buy','quantity'=>'0.001','limit_price'=>'50000.00'];
    $bin=$base+['client_id'=>'acts-demo-'.str_repeat('1',24)];$byb=$base+['client_id'=>'acts-demo-'.str_repeat('2',24)];
    $r=acts_demo_request('binance_testnet','submit',$bin,$credentials,1800000000000);
    demo_expect($r['url']==='https://testnet.binance.vision/api/v3/order'&&$r['method']==='POST'&&
        str_contains($r['body'],'type=LIMIT')&&str_contains($r['body'],'newClientOrderId='.$bin['client_id']),'Binance sandbox route incorrect.');
    $payload=explode('&signature=',$r['body']);demo_expect(hash_hmac('sha256',$payload[0],$credentials['secret'])===$payload[1],'Binance signature incorrect.');
    $r=acts_demo_request('bybit_demo','submit',$byb,$credentials,1800000000000);
    $p=json_decode($r['body'],true,16,JSON_THROW_ON_ERROR);
    demo_expect($r['url']==='https://api-demo.bybit.com/v5/order/create'&&$p['category']==='spot'&&$p['isLeverage']===0&&$p['orderType']==='Limit'&&
        in_array('X-BAPI-SIGN: '.hash_hmac('sha256','1800000000000'.$credentials['key'].'5000'.$r['body'],$credentials['secret']),$r['headers'],true),'Bybit demo request incorrect.');
    $r=acts_demo_request('binance_testnet','fee',['symbol'=>'BTCUSDT'],$credentials,1800000000000);
    demo_expect(str_starts_with($r['url'],'https://testnet.binance.vision/api/v3/account/commission?symbol=BTCUSDT&')&&$r['method']==='GET'&&$r['body']==='','Binance signed fee route incorrect.');
    $r=acts_demo_request('bybit_demo','fee',['symbol'=>'BTCUSDT'],$credentials,1800000000000);
    demo_expect($r['url']==='https://api-demo.bybit.com/v5/account/fee-rate?category=spot&symbol=BTCUSDT'&&$r['method']==='GET'&&$r['body']==='','Bybit signed fee route incorrect.');
    foreach (['binance_testnet','bybit_demo'] as $provider) {
        demo_expect(acts_api_profile_change($db,$admin,$provider,'save',$credentials)&&acts_api_profile_change($db,$admin,$provider,'enable'),'Demo profile failed.');
        demo_expect(acts_demo_trailing_rule_chain($db,$admin['acts_user_id'],$provider,'BTCUSDT')['latest']===null&&
            acts_demo_trailing_rule_save($db,$admin,$provider,'BTCUSDT',500,'')['state']==='CONFIRMATION_REQUIRED'&&
            acts_demo_trailing_rule_save($db,$admin,$provider,'BTCUSDT',500,'SET FUTURE DEMO TRAILING RULE')['state']==='FUTURE_RULE_SAVED',
            'Default OFF or explicit dynamic trailing rule failed.');
    }
    $walletMode='opening';$walletCalls=0;
    $walletFixture=static function(string $provider,string $action,array $intent,array $keys)use(&$walletMode,&$walletCalls):array{
        demo_expect($action==='account','Wallet check attempted non-read request.');
        $walletCalls++;
        $balances=$walletMode==='opening'?['USDT'=>'100']:($walletMode==='mismatch'?['USDT'=>'50.38','BTC'=>'0.000999']:($walletMode==='partial_trailing'?['USDT'=>'54.989','BTC'=>'0.000899']:($walletMode==='partial_trailing_high'?['USDT'=>'55.389','BTC'=>'0.000899']:['USDT'=>'50.39','BTC'=>'0.000999'])));
        $coins=[];
        foreach($balances as $asset=>$v){
            $coins[]=$provider==='binance_testnet'?['asset'=>$asset,'free'=>$v,'locked'=>'0']:
                ['coin'=>$asset,'walletBalance'=>$v,'equity'=>$v,'locked'=>'0','spotBorrow'=>'0','borrowAmount'=>'0','accruedInterest'=>'0',
                'totalOrderIM'=>'0','totalPositionIM'=>'0','totalPositionMM'=>'0','unrealisedPnl'=>'0','bonus'=>'0','spotHedgingQty'=>'0'];
        }
        if($walletMode==='locked'){$coins[0]['locked']='0.1';}
        $data=$provider==='binance_testnet'?['accountType'=>'SPOT','canTrade'=>true,'balances'=>$coins]:
            ['retCode'=>0,'result'=>['list'=>[['accountType'=>'UNIFIED','coin'=>$coins]]]];
        return ['status'=>200,'body'=>json_encode($data,JSON_THROW_ON_ERROR)];
    };
    demo_expect(acts_demo_account_observation_fresh(100,15000000100)&&
        !acts_demo_account_observation_fresh(100,15000000101)&&!acts_demo_account_observation_fresh(100,99),'Bounded fresh account observation boundary.');
    demo_expect(RiskControlStat($db,1,$admin['acts_user_id'],0),'Resume isolated missing-baseline test.');
    foreach(['binance_testnet'=>$bin,'bybit_demo'=>$byb] as $provider=>$intent){
        $before=$walletCalls;$r=acts_demo_gateway($db,$admin,$provider,'submit',$intent,$walletFixture);
        demo_expect($r['state']==='OPENING_BASELINE_REQUIRED'&&!$r['requested']&&!$r['submit_attempted']&&$walletCalls===$before&&
            DemoExchangeOrder($db,$admin['acts_user_id'],$provider,$intent['client_id'])===null,'Missing baseline allowed a sandbox submit.');
    }
    demo_expect(RiskControlStat($db,0,$admin['acts_user_id'],1),'Restore isolated paper pause.');
    foreach(['binance_testnet','bybit_demo'] as $provider){
        demo_expect(acts_demo_wallet_reconcile($db,$user,$provider,'baseline','CAPTURE DEMO OPENING',$walletFixture)['state']==='DISABLED_OR_DENIED'&&
            acts_demo_wallet_reconcile($db,$admin,$provider,'baseline','',$walletFixture)['state']==='CONFIRMATION_REQUIRED','Unsafe wallet baseline access.');
        $walletMode='locked';
        demo_expect(acts_demo_wallet_reconcile($db,$admin,$provider,'baseline','CAPTURE DEMO OPENING',$walletFixture)['state']==='ACCOUNT_SNAPSHOT_REVIEW_REQUIRED','Encumbered balance accepted.');
        $walletMode='opening';
        demo_expect(acts_demo_wallet_reconcile($db,$admin,$provider,'baseline','CAPTURE DEMO OPENING',$walletFixture)['state']==='OPENING_BASELINE_CAPTURED','Opening balance rejected.');
        $digest=hash('sha256',$provider.':'.$credentials['key']);
        $b=DemoWalletBaseline($db,$admin['acts_user_id'],$provider,$digest);
        demo_expect($b!==null&&acts_demo_wallet_baseline_data($b,true)!==null&&
            acts_demo_wallet_baseline_data(array_replace($b,['user'=>$otherAdmin['acts_user_id'],'by'=>$otherAdmin['acts_user_id']]),true)===null,
            'Missing owner binding in new immutable baseline.');
        $before=$walletCalls;
        demo_expect(acts_demo_wallet_reconcile($db,$otherAdmin,$provider,'baseline','CAPTURE DEMO OPENING',$walletFixture)['state']==='ACCOUNT_SCOPE_REVIEW_REQUIRED'&&
            $walletCalls===$before&&DemoWalletBaseline($db,$otherAdmin['acts_user_id'],$provider,$digest)===null,'Another owner captured the same credential scope.');
        demo_expect(acts_demo_wallet_reconcile($db,$admin,$provider,'baseline','CAPTURE DEMO OPENING',$walletFixture)['state']==='BASELINE_ALREADY_EXISTS'&&
            $walletCalls===$before,'Immutable baseline overwritten.');
        demo_expect(acts_demo_wallet_reconcile($db,$admin,$provider,'check','',$walletFixture)['state']==='MATCHED_OBSERVED_BALANCES','Opening balance did not match.');
    }
    $calls=[];$timeout=false;$current='open';$instrumentMode='good';
    $fixture=static function(string $provider,string $action,array $intent,array $keys)use(&$calls,&$timeout,&$current,$walletFixture,&$instrumentMode):array {
        $calls[]=[$provider,$action];
        if ($action==='account') { return $walletFixture($provider,$action,$intent,$keys); }
        elseif ($action==='instrument') {
            demo_expect($keys===[],'Public metadata request contained credentials.');
            return demo_instrument_fixture($provider,$intent['symbol'],$instrumentMode);
        } elseif ($action==='fee') {
            demo_expect($keys!==[],'Signed fee request missing credentials.');
            return demo_fee_fixture($provider,$intent['symbol'],$instrumentMode);
        } elseif ($action==='price_band') {
            demo_expect($keys===[],'Public price band request contained credentials.');
            return demo_price_band_fixture($provider,$intent['symbol'],$instrumentMode);
        } elseif ($action==='submit') {
            if ($timeout) { return ['status'=>0,'body'=>'']; }
            $data=$provider==='binance_testnet'?['symbol'=>$intent['symbol'],'orderId'=>123,'clientOrderId'=>$intent['client_id']]:
                ['retCode'=>0,'result'=>['orderId'=>'bybit-demo-123','orderLinkId'=>$intent['client_id']]];
        } elseif ($action==='cancel') { $data=['retCode'=>0]; }
        else {
            $data=$provider==='binance_testnet'?
                ['symbol'=>$intent['symbol'],'orderId'=>123,'clientOrderId'=>$intent['client_id'],'origQty'=>$intent['quantity'],'price'=>$intent['limit_price'],
                    'executedQty'=>$current==='filled'?$intent['quantity']:'0','type'=>'LIMIT','side'=>'BUY','status'=>$current==='filled'?'FILLED':'NEW']:
                ['retCode'=>0,'result'=>['category'=>'spot','list'=>[['symbol'=>$intent['symbol'],'orderId'=>'bybit-demo-123','orderLinkId'=>$intent['client_id'],
                    'qty'=>$intent['quantity'],'price'=>$intent['limit_price'],'cumExecQty'=>$current==='filled'?$intent['quantity']:'0','orderType'=>'Limit','side'=>'Buy','orderStatus'=>$current==='filled'?'Filled':'New']]]];
        }
        return ['status'=>200,'body'=>json_encode($data,JSON_THROW_ON_ERROR)];
    };
    demo_expect(acts_demo_gateway($db,$user,'bybit_demo','account',[],$fixture)['state']==='DISABLED_OR_DENIED'&&$calls===[],'Non-admin demo request.');
    demo_expect(acts_demo_gateway($db,$admin,'binance_testnet','account',[],$fixture)['state']==='DEMO_ACCOUNT_VERIFIED','Binance account failed.');
    demo_expect(acts_demo_gateway($db,$admin,'bybit_demo','account',[],$fixture)['state']==='DEMO_ACCOUNT_VERIFIED','Bybit account failed.');
    $before=count($calls);
    demo_expect(acts_demo_gateway($db,$admin,'binance_testnet','submit',$bin,$fixture)['state']==='DEMO_STOPPED'&&count($calls)===$before,'Emergency stop bypass.');
    demo_expect(RiskControlStat($db,1,$admin['acts_user_id'],0),'Could not resume isolated paper fixture.');
    foreach(['binance_testnet'=>$bin,'bybit_demo'=>$byb] as $provider=>$intent){
        $before=count($calls);
        $r=acts_demo_gateway($db,$otherAdmin,$provider,'submit',$intent,$fixture);
        demo_expect($r['state']==='ACCOUNT_SCOPE_REVIEW_REQUIRED'&&!$r['requested']&&count($calls)===$before,'Foreign owner reached sandbox transport.');
        $walletMode='locked';$r=acts_demo_gateway($db,$admin,$provider,'submit',$intent,$fixture);
        demo_expect($r['state']==='ACCOUNT_SNAPSHOT_REVIEW_REQUIRED'&&!$r['submit_attempted']&&count($calls)===$before+1,'Locked balance reached submit.');
        $walletMode='mismatch';$r=acts_demo_gateway($db,$admin,$provider,'submit',$intent,$fixture);
        demo_expect($r['state']==='BALANCE_MISMATCH_REVIEW_REQUIRED'&&!$r['submit_attempted']&&count($calls)===$before+2,'Wallet mismatch reached submit.');
        $walletMode='opening';$equal=array_replace($intent,['quantity'=>'0.002']);
        $r=acts_demo_gateway($db,$admin,$provider,'submit',$equal,$fixture);
        demo_expect($r['state']==='INSUFFICIENT_VERIFIED_DEMO_QUOTE'&&!$r['submit_attempted']&&count($calls)===$before+3,'Exact available quote consumed without remainder.');
        $digest=hash('sha256',$provider.':'.$credentials['key']);$baseline=DemoWalletBaseline($db,$admin['acts_user_id'],$provider,$digest);
        $v1=acts_demo_wallet_hash($provider,$digest,0,['USDT'=>'100.00000000']);
        // Disposable fixture only: legacy v1 remains readable but may not admit a BUY.
        mysqli_execute_query($db,'UPDATE app_demo_wallet_baseline SET evidence_sha256=? WHERE id=?',[$v1,$baseline['id']]);
        try {
            $r=acts_demo_gateway($db,$admin,$provider,'submit',$intent,$fixture);
            demo_expect($r['state']==='BASELINE_REVIEW_REQUIRED'&&!$r['requested']&&count($calls)===$before+3&&
                acts_demo_wallet_baseline_data(DemoWalletBaseline($db,$admin['acts_user_id'],$provider,$digest))!==null,'Legacy baseline admitted BUY or lost diagnostic.');
        }finally{mysqli_execute_query($db,'UPDATE app_demo_wallet_baseline SET evidence_sha256=? WHERE id=?',[$baseline['evidence_sha256'],$baseline['id']]);}
        demo_expect(DemoExchangeOrder($db,$admin['acts_user_id'],$provider,$intent['client_id'])===null,'Denied intent created a journal.');
        // Separate connection cannot rotate the provider while its admission
        // lock is held. No encryption or credential data appears in output.
        $lock='acts_demo_'.substr(hash('sha256',(string)mysqli_fetch_row(mysqli_query($db,'SELECT DATABASE()'))[0].':'.$provider),0,40);
        demo_expect((int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT GET_LOCK(?,0)',[$lock]))[0]===1,'Provider lock fixture failed.');
        $db2=acts_app_db();try{demo_expect(!acts_api_profile_change($db2,$admin,$provider,'disable'),'Profile changed while provider lock held.');}
        finally{mysqli_close($db2);mysqli_execute_query($db,'SELECT RELEASE_LOCK(?)',[$lock]);}
        // A same-connection fixture deliberately disables the profile after
        // a valid account response; the final credential recheck must deny.
        $changeDuringRead=static function(string $p,string $action,array $f,array $k)use($db,$admin,$walletFixture):array{
            demo_expect($action==='account'&&acts_api_profile_change($db,$admin,$p,'disable'),'Profile-change fixture attempted submission.');
            return $walletFixture($p,$action,$f,$k);
        };
        $r=acts_demo_gateway($db,$admin,$provider,'submit',$intent,$changeDuringRead);
        demo_expect($r['state']==='PROFILE_CHANGED_REVIEW_REQUIRED'&&!$r['submit_attempted']&&
            DemoExchangeOrder($db,$admin['acts_user_id'],$provider,$intent['client_id'])===null,'Changed profile after read permitted journal.');
        demo_expect(acts_api_profile_change($db,$admin,$provider,'enable'),'Restore isolated demo profile.');
    }
    echo "PASS: missing or foreign owner baseline, legacy digest, encumbered/mismatched funds, exact zero-remainder quote and concurrent profile changes cannot admit demo BUY.\n";
    // A verified old receipt exists, but failure to refresh must not reuse it.
    foreach(['binance_testnet'=>$bin,'bybit_demo'=>$byb] as $provider=>$intent){
        $owner=$admin['acts_user_id'];$digest=hash('sha256',$provider.':'.$credentials['key']);
        $saved=demo_instrument_fixture($provider,$intent['symbol'],'good');$at=time();
        demo_expect(DemoInstrumentEvidenceNew($db,$owner,$provider,$intent['symbol'],$digest,$at,$saved['body'],
            acts_demo_instrument_hash($owner,$provider,$intent['symbol'],$digest,$at,$saved['body'])),'Prior instrument evidence fixture failed.');
        $old=DemoInstrumentEvidence($db,$owner,$provider,$intent['symbol'],$digest);
        $before=count($calls);
        $instrumentMode='unavailable';$r=acts_demo_gateway($db,$admin,$provider,'submit',$intent,$fixture);
        demo_expect($r['state']==='INSTRUMENT_REVIEW_REQUIRED'&&!$r['submit_attempted']&&count($calls)===$before+2&&
            DemoExchangeOrder($db,$owner,$provider,$intent['client_id'])===null&&DemoInstrumentEvidence($db,$owner,$provider,$intent['symbol'],$digest)===$old,
            'Prior good evidence reused on failed refresh.');
        $instrumentMode='wrong_symbol';$r=acts_demo_gateway($db,$admin,$provider,'submit',$intent,$fixture);
        demo_expect($r['state']==='INSTRUMENT_REVIEW_REQUIRED'&&!$r['submit_attempted']&&DemoExchangeOrder($db,$owner,$provider,$intent['client_id'])===null,'Wrong instrument admitted.');
        $instrumentMode='good';$off=array_replace($intent,['quantity'=>'0.00101']);
        $r=acts_demo_gateway($db,$admin,$provider,'submit',$off,$fixture);
        demo_expect($r['state']==='QUANTITY_INCREMENT'&&!$r['submit_attempted']&&DemoExchangeOrder($db,$owner,$provider,$intent['client_id'])===null,'Off-step quantity submitted.');
        $off=array_replace($intent,['limit_price'=>'50000.001']);
        $r=acts_demo_gateway($db,$admin,$provider,'submit',$off,$fixture);
        demo_expect($r['state']==='PRICE_INCREMENT'&&!$r['submit_attempted']&&DemoExchangeOrder($db,$owner,$provider,$intent['client_id'])===null,'Off-tick price submitted.');
        $off=array_replace($intent,['quantity'=>'0.0001']);
        $r=acts_demo_gateway($db,$admin,$provider,'submit',$off,$fixture);
        demo_expect($r['state']==='NOTIONAL_RANGE'&&!$r['submit_attempted']&&DemoExchangeOrder($db,$owner,$provider,$intent['client_id'])===null,'Below min notional submitted.');
        $instrumentMode='tight_max';$r=acts_demo_gateway($db,$admin,$provider,'submit',$intent,$fixture);
        demo_expect($r['state']==='NOTIONAL_RANGE'&&!$r['submit_attempted']&&DemoExchangeOrder($db,$owner,$provider,$intent['client_id'])===null,'Changed max notional ignored.');
        $instrumentMode='good';
        $stop=static function(string $p,string $a,array $i,array $k)use($fixture,$db,$owner):array{
            $response=$fixture($p,$a,$i,$k);
            if($a==='instrument'){demo_expect(RiskControlStat($db,0,$owner,1),'Fixture could not set stop.');}
            return $response;
        };
        $r=acts_demo_gateway($db,$admin,$provider,'submit',$intent,$stop);
        demo_expect($r['state']==='PROFILE_CHANGED_OR_STOPPED'&&!$r['submit_attempted']&&DemoExchangeOrder($db,$owner,$provider,$intent['client_id'])===null,'Stop during metadata read allowed BUY.');
        demo_expect(RiskControlStat($db,1,$owner,0),'Restore fixture stop.');
        // A fresh v2 row was stored on an earlier bounded candidate. Never
        // reuse its bands on transport error, stale/future, wrong or null source.
        $previous=DemoInstrumentEvidence($db,$owner,$provider,$intent['symbol'],$digest);
        demo_expect($previous['band_response_body']!==null,'Prior v2 band missing.');
        foreach(['band_unavailable','band_stale','band_future','band_wrong_symbol','band_null'] as $bad){
            $instrumentMode=$bad;$r=acts_demo_gateway($db,$admin,$provider,'submit',$intent,$fixture);
            demo_expect($r['state']==='INSTRUMENT_REVIEW_REQUIRED'&&!$r['submit_attempted']&&DemoExchangeOrder($db,$owner,$provider,$intent['client_id'])===null&&
                DemoInstrumentEvidence($db,$owner,$provider,$intent['symbol'],$digest)===$previous,'Invalid fresh price source allowed v2 fallback: '.$bad);
        }
        $modes=['fee_unavailable','fee_wrong_symbol','fee_negative','fee_missing'];
        $modes[]=$provider==='binance_testnet'?'fee_discount':'fee_stale';
        foreach($modes as $bad){
            $instrumentMode=$bad;$r=acts_demo_gateway($db,$admin,$provider,'submit',$intent,$fixture);
            demo_expect($r['state']==='FEE_REVIEW_REQUIRED'&&!$r['submit_attempted']&&DemoExchangeOrder($db,$owner,$provider,$intent['client_id'])===null&&
                DemoInstrumentEvidence($db,$owner,$provider,$intent['symbol'],$digest)===$previous,'Bad signed fee response permitted BUY or old fallback: '.$bad);
        }
        // Notional alone fits 100 USDT; dynamic whole-fee reserve does not.
        $instrumentMode='fee_high';$r=acts_demo_gateway($db,$admin,$provider,'submit',array_replace($intent,['quantity'=>'0.0019']),$fixture);
        demo_expect($r['state']==='INSUFFICIENT_FEE_ADJUSTED_QUOTE'&&!$r['submit_attempted']&&DemoExchangeOrder($db,$owner,$provider,$intent['client_id'])===null,'Fee-adjusted budget overrun admitted.');
        $instrumentMode='band_low';$r=acts_demo_gateway($db,$admin,$provider,'submit',$intent,$fixture);
        demo_expect($r['state']==='PRICE_BAND_RANGE'&&!$r['submit_attempted']&&DemoExchangeOrder($db,$owner,$provider,$intent['client_id'])===null,'Dynamic BUY ceiling exceeded.');
        $instrumentMode='good';
        if($provider==='binance_testnet'){
            $r=acts_demo_gateway($db,$admin,$provider,'submit',array_replace($intent,['limit_price'=>'44000']),$fixture);
            demo_expect($r['state']==='PRICE_BAND_RANGE'&&!$r['submit_attempted']&&DemoExchangeOrder($db,$owner,$provider,$intent['client_id'])===null,'Binance intersected BUY lower bound ignored.');
        }


    }
    demo_expect(acts_demo_gateway($db,$admin,'binance_testnet','submit',$bin,$fixture)['state']==='ACKNOWLEDGED_CHECK_STATUS','Binance demo submit fixture failed.');
    $before=count($calls);demo_expect(acts_demo_gateway($db,$admin,'binance_testnet','submit',$bin,$fixture)['state']==='DUPLICATE_CLIENT_ID'&&count($calls)===$before,'Duplicate submission.');
    demo_expect(acts_demo_gateway($db,$admin,'binance_testnet','status',$bin,$fixture)['state']==='OPEN','Binance demo status failed.');
    $timeout=true;demo_expect(acts_demo_gateway($db,$admin,'bybit_demo','submit',$byb,$fixture)['state']==='REVIEW_REQUIRED','Timeout was assumed accepted.');
    foreach(['binance_testnet'=>$bin,'bybit_demo'=>$byb] as $provider=>$intent){
        $owner=$admin['acts_user_id'];$digest=hash('sha256',$provider.':'.$credentials['key']);
        $row=DemoExchangeOrder($db,$owner,$provider,$intent['client_id']);$e=DemoInstrumentEvidence($db,$owner,$provider,$intent['symbol'],$digest);
        $scope=acts_demo_order_creation_scope_verify($row);
        $profile=mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT id,profile_revision,SHA2(encrypted_credentials,256) AS seal FROM app_api_profile WHERE user=0 AND provider=?',[$provider]));
        $base=DemoWalletBaseline($db,$owner,$provider,$digest);
        demo_expect($scope!==null&&$scope['mode']==='TEST_FIXTURE_ONLY'&&$scope['origin']==='DEMO_GATEWAY'&&
            !$scope['execution_authority']&&$scope['opening_sha256']===$base['evidence_sha256']&&
            acts_demo_order_creation_scope_classify($row,$profile,$base['evidence_sha256'],'TEST_FIXTURE_ONLY')==='CURRENT_FIXTURE_ONLY'&&
            acts_demo_order_creation_scope_classify($row,$profile,$base['evidence_sha256'],'LOCAL_READ_ONLY')==='MODE_REVIEW_REQUIRED'&&
            acts_demo_order_creation_scope_verify(array_replace($row,['user'=>$owner+1]))===null&&
            acts_demo_order_creation_scope_verify(array_replace($row,['quantity'=>'0.002']))===null&&
            acts_demo_order_creation_scope_verify(array_replace($row,['creation_scope_body'=>'{}']))===null&&
            !str_contains($row['creation_scope_body'],$credentials['key'])&&!str_contains($row['creation_scope_body'],$credentials['secret']),
            'Immutable creation provenance missing, leaked key or accepted foreign/tampered intent.');
        demo_expect($row['creation_transport_mode']==='TEST_FIXTURE_ONLY'&&acts_demo_fixture_journal_transport_allowed($db,$row,$fixture),
            'Regular fixture source tag or exact test guard missing.');
        $beforeCalls=count($calls);
        mysqli_execute_query($db,'UPDATE app_demo_exchange_order SET creation_scope_body=? WHERE id=?',['{}',$row['id']]);
        try{
            demo_expect(acts_demo_gateway($db,$admin,$provider,'status',$intent,$fixture)['state']==='FIXTURE_JOURNAL_ISOLATED'&&
                acts_demo_gateway($db,$admin,$provider,'cancel',$intent,$fixture)['state']==='FIXTURE_JOURNAL_ISOLATED'&&count($calls)===$beforeCalls,
                'Tampered regular journal reached fixture transport.');
        }finally{mysqli_execute_query($db,'UPDATE app_demo_exchange_order SET creation_scope_body=? WHERE id=?',[$row['creation_scope_body'],$row['id']]);}
        demo_expect((int)$row['instrument_evidence_id']===(int)$e['id']&&$row['instrument_evidence_sha256']===$e['evidence_sha256']&&
            acts_demo_instrument_admission($db,$e,$owner,$provider,$intent['symbol'],$digest,$intent)==='INSTRUMENT_PRICE_FEE_MATCH','Journal lost exact instrument evidence.');
        demo_expect(acts_demo_instrument_band_verified($e,(int)$e['band_observed_ms'])!==null&&
            acts_demo_instrument_band_verified($e,(int)$e['band_observed_ms']+10001)===null&&
            acts_demo_instrument_verified(array_replace($e,['band_response_body'=>'{}']),$owner,$provider,$intent['symbol'],$digest,time())===null&&
            acts_demo_instrument_verified(array_replace($e,['band_observed_ms'=>(int)$e['band_observed_ms']-1]),$owner,$provider,$intent['symbol'],$digest,time())===null,
            'Band source time or tamper check failed.');
        $fee=acts_demo_instrument_fee_verified($e,(int)$e['fee_observed_ms']);
        demo_expect($fee!==null&&$fee['expected_fee_asset']==='BTC'&&$fee['reserve_asset']==='USDT'&&
            $fee['rate_units']===($provider==='binance_testnet'?'160000':'100000')&&
            acts_demo_instrument_fee_verified($e,(int)$e['fee_observed_ms']+10001)===null&&
            acts_demo_instrument_verified(array_replace($e,['fee_response_body'=>'{}']),$owner,$provider,$intent['symbol'],$digest,time())===null&&
            acts_demo_instrument_verified(array_replace($e,['verified_free_quote_units'=>'1']),$owner,$provider,$intent['symbol'],$digest,time())===null,
            'Signed fee source, amount, currency or quote evidence binding failed.');
        $pr=acts_demo_protection_rule($row);
        demo_expect($pr['trailing']['trailing_bps']===500,'Explicit future rule not frozen in new BUY.');
        $v1=json_decode($row['protection_rule_body'],true,16,JSON_THROW_ON_ERROR);$v1['version']='demo_buy_protection_v1';unset($v1['trailing']);
        $old=json_encode($v1,JSON_THROW_ON_ERROR);
        $legacy=acts_demo_protection_rule(array_replace($row,['protection_rule_body'=>$old,'protection_rule_sha256'=>hash('sha256',$old)]));
        demo_expect($legacy!==null&&!isset($legacy['trailing']),'Historical v1 rule silently retrofitted.');
        demo_expect($pr!==null&&$pr['stop_loss_bps']===acts_paper_rule_current($db,$owner,'USDT')['stop_loss_bps']&&
            $pr['take_profit_bps']===acts_paper_rule_current($db,$owner,'USDT')['take_profit_bps'],'BUY journal missing frozen dynamic protective rule.');

    }
    echo "PASS: both signed dynamic fee sources, undiscounted full rate, exact reserve, missing/negative/discount/stale response denial, receipt binding.
";
    echo "PASS: dynamic Binance reference/Bybit BUY bounds, invalid source rejection, v2 binding and no fallback.
";
    echo "PASS: manual BUY requires new exact sandbox instrument evidence; failed refresh, wrong symbol, off-step, off-tick, min notional denied, admitted journal bound.\n";
    $before=count($calls);$other=array_replace($byb,['client_id'=>'acts-demo-'.str_repeat('3',24)]);
    demo_expect(acts_demo_gateway($db,$admin,'bybit_demo','submit',$other,$fixture)['state']==='UNRESOLVED_DEMO_ORDER'&&count($calls)===$before,'Ambiguous order permitted another submit.');
    $timeout=false;demo_expect(acts_demo_gateway($db,$admin,'bybit_demo','status',$byb,$fixture)['state']==='OPEN','Bybit status recovery failed.');
    demo_expect(RiskControlStat($db,0,$admin['acts_user_id'],1)&&acts_demo_gateway($db,$admin,'bybit_demo','cancel',$byb,$fixture)['state']==='CANCEL_REQUESTED_CHECK_STATUS','Emergency stop prevented explicit demo cancellation.');
    $before=$walletCalls;demo_expect(acts_demo_wallet_reconcile($db,$admin,'binance_testnet','check','',$walletFixture)['state']==='UNRESOLVED_ORDER_REVIEW_REQUIRED'&&$walletCalls===$before,'Open demo order skipped by wallet check.');
    $current='filled';demo_expect(acts_demo_gateway($db,$admin,'bybit_demo','status',$byb,$fixture)['state']==='TERMINAL','Bybit terminal state failed.');
    demo_expect(acts_demo_gateway($db,$admin,'binance_testnet','status',$bin,$fixture)['state']==='TERMINAL','Binance terminal state failed.');
    $before=$walletCalls;demo_expect(acts_demo_wallet_reconcile($db,$admin,'binance_testnet','check','',$walletFixture)['state']==='FILL_OR_BALANCE_EVIDENCE_REVIEW_REQUIRED'&&$walletCalls===$before,'Unmatched terminal order accepted.');
    // Terminal state without fills must deny any subsequent BUY before an account call.
    demo_expect(RiskControlStat($db,1,$admin['acts_user_id'],0),'Resume isolated unverified-fill test.');
    $next=array_replace($bin,['client_id'=>'acts-demo-'.str_repeat('4',24)]);$before=count($calls);
    $r=acts_demo_gateway($db,$admin,'binance_testnet','submit',$next,$fixture);
    demo_expect($r['state']==='FILL_OR_BALANCE_EVIDENCE_REVIEW_REQUIRED'&&!$r['requested']&&count($calls)===$before&&
        DemoExchangeOrder($db,$admin['acts_user_id'],'binance_testnet',$next['client_id'])===null,'Unverified terminal fills allowed next demo BUY.');
    $s=array_replace($next,['side'=>'sell','quantity'=>'0.0004']);$before=count($calls);
    $r=acts_demo_gateway($db,$admin,'binance_testnet','submit',$s,$fixture);
    demo_expect($r['state']==='FILL_OR_BALANCE_EVIDENCE_REVIEW_REQUIRED'&&!$r['requested']&&count($calls)===$before,
        'Unreconciled terminal history permitted SELL.');
    demo_expect(RiskControlStat($db,0,$admin['acts_user_id'],1),'Restore isolated pause.');
    // Fixture executions are read via the same terminal owner/key binding.
    $fillCalls=0;$mode='normal';
    $fillFixture=static function(string $provider,string $action,array $intent,array $keys)use(&$fillCalls,&$mode):array{
        $fillCalls++;
        demo_expect($action==='fills','Unexpected request in reconciliation.');
        $ids=['1','2'];$qty=['0.0004','0.0006'];$price=['49000','50000'];$value=['19.6','30'];
        $fees=['0.000001','0.01'];$assets=['BTC','USDT'];$rows=[];
        if($mode==='conflict'){$fees[1]='0.02';}
        for($i=0;$i<2;$i++){
            $rows[]=$provider==='binance_testnet'?['symbol'=>$intent['symbol'],'orderId'=>123,'id'=>(int)$ids[$i],
                'qty'=>$qty[$i],'price'=>$price[$i],'quoteQty'=>$value[$i],'commission'=>$fees[$i],'commissionAsset'=>$assets[$i],'isBuyer'=>true]:
                ['symbol'=>$intent['symbol'],'orderId'=>$intent['exchange_id'],'orderLinkId'=>$intent['client_id'],'side'=>'Buy','orderType'=>'Limit',
                'execType'=>'Trade','execId'=>$ids[$i],'execQty'=>$qty[$i],'execPrice'=>$price[$i],'execValue'=>$value[$i],'execFee'=>$fees[$i],'feeCurrency'=>$assets[$i]];
        }
        if($mode==='missing'){array_pop($rows);}
        if($mode==='duplicate'){$rows[]=$rows[0];}
        $d=$provider==='binance_testnet'?$rows:['retCode'=>0,'result'=>['category'=>'spot','nextPageCursor'=>$mode==='paged'?'next':'','list'=>array_reverse($rows)]];
        return ['status'=>200,'body'=>json_encode($d,JSON_THROW_ON_ERROR)];
    };
    // The queue selects only pending terminal orders of the current owner/key generation.
    $mode='missing';$before=$fillCalls;
    demo_expect(acts_demo_reconciliation_backlog($db,$admin['acts_user_id'],'binance_testnet')['pending']===1&&
        acts_demo_reconciliation_backlog($db,$user['acts_user_id'],'binance_testnet')['pending']===0,'Queue scope failed.');
    demo_expect(acts_demo_reconciliation_queue($db,$user,'binance_testnet',$fillFixture)['state']==='DISABLED_OR_DENIED'&&
        $fillCalls===$before,'Non-admin queue called exchange.');
    $q=acts_demo_reconciliation_queue($db,$admin,'binance_testnet',$fillFixture);
    demo_expect($q['state']==='REVIEW_REQUIRED'&&$q['attempted']===1&&$q['matched']===0&&$q['remaining']['pending']===1&&
        $q['submitted_orders']===0&&$fillCalls===$before+1,'Missing fills were dropped by queue.');
    $mode='normal';$q=acts_demo_reconciliation_queue($db,$admin,'binance_testnet',$fillFixture);
    demo_expect($q['state']==='UP_TO_DATE'&&$q['matched']===1&&$q['remaining']['pending']===0&&!$q['live'],'Queue failed to match fills.');
    $before=$fillCalls;$q=acts_demo_reconciliation_queue($db,$admin,'binance_testnet',$fillFixture);
    demo_expect($q['state']==='UP_TO_DATE'&&$q['attempted']===0&&$fillCalls===$before,'Matched order was requested again.');
    foreach(['binance_testnet'=>$bin,'bybit_demo'=>$byb] as $provider=>$intent){
        $row=DemoExchangeOrder($db,$admin['acts_user_id'],$provider,$intent['client_id']);
        $request=acts_demo_request($provider,'fills',$row,$credentials,1800000000000);
        demo_expect($request['method']==='GET'&&str_starts_with($request['url'],$provider==='binance_testnet'?'https://testnet.binance.vision/api/v3/myTrades?':'https://api-demo.bybit.com/v5/execution/list?'),'Fill request sandbox route incorrect.');
        demo_expect(acts_demo_reconcile_fills($db,$user,$provider,$intent['client_id'],$fillFixture)['state']==='DISABLED_OR_DENIED','Unauthorized fill access.');
        foreach(['missing','duplicate'] as $mode){demo_expect(acts_demo_reconcile_fills($db,$admin,$provider,$intent['client_id'],$fillFixture)['state']==='FILL_REVIEW_REQUIRED','Incomplete/duplicate fills accepted.');}
        if($provider==='bybit_demo'){$mode='paged';demo_expect(acts_demo_reconcile_fills($db,$admin,$provider,$intent['client_id'],$fillFixture)['state']==='FILL_REVIEW_REQUIRED','Unconsumed cursor accepted.');}
        $mode='normal';$r=acts_demo_reconcile_fills($db,$admin,$provider,$intent['client_id'],$fillFixture);
        demo_expect($r['state']==='FILL_EVIDENCE_MATCHED'&&$r['filled_quantity']==='0.00100000'&&$r['quote_total']==='49.60000000'&&
            $r['fees']['BTC']==='0.00000100'&&$r['fees']['USDT']==='0.01000000'&&!$r['profit_loss_verified']&&!$r['live'],'Fill total or fees mismatched.');
        demo_expect(acts_demo_reconcile_fills($db,$admin,$provider,$intent['client_id'],$fillFixture)['state']==='FILL_EVIDENCE_MATCHED'&&
            count(DemoFillReconciliations($db,$admin['acts_user_id'],$provider))===1,'Replay duplicated evidence.');
        $mode='conflict';demo_expect(acts_demo_reconcile_fills($db,$admin,$provider,$intent['client_id'],$fillFixture)['state']==='FILL_CONFLICT_REVIEW_REQUIRED','Conflicting evidence overwritten.');
        demo_expect(DemoFillReconciliation($db,$user['acts_user_id'],(int)$row['id'])===null,'Cross-owner evidence leak.');
    }
    $sell=array_replace(DemoExchangeOrder($db,$admin['acts_user_id'],'binance_testnet',$bin['client_id']),['side'=>'sell']);
    $sellTrades=[['symbol'=>'BTCUSDT','orderId'=>123,'id'=>77,'qty'=>'0.001','price'=>'51000','quoteQty'=>'51','commission'=>'0.005','commissionAsset'=>'BNB','isBuyer'=>false]];
    $sellReply=['status'=>200,'body'=>json_encode($sellTrades,JSON_THROW_ON_ERROR)];
    $e=acts_demo_fill_evidence('binance_testnet',$sell,$sellReply);
    demo_expect($e!==null&&$e['quote_total']==='51.00000000'&&$e['fees']['BNB']==='0.00500000','Sell fill or independent fee asset mismatch.');
    $sellRow=array_replace($sell,['id'=>1,'matched_quantity'=>$e['filled_quantity'],'quote_total'=>$e['quote_total'],
        'fill_count'=>count($e['fills']),'fee_totals'=>json_encode((object)$e['fees']),'fill_evidence'=>json_encode($e['fills']),'evidence_sha256'=>$e['evidence_sha256']]);
    demo_expect(acts_demo_wallet_expected(['BTC'=>'1','BNB'=>'0.01'],[$sellRow])===['BNB'=>'0.00500000','BTC'=>'0.99900000','USDT'=>'51.00000000'],'Third-asset fee balance delta failed.');
    demo_expect(acts_demo_wallet_expected(['BTC'=>'1'],[$sellRow])===null,'Missing opening third-asset fee balance accepted.');
    $sellTrades[0]['isBuyer']=true;demo_expect(acts_demo_fill_evidence('binance_testnet',$sell,['status'=>200,'body'=>json_encode($sellTrades)])===null,'Wrong side accepted.');
    foreach(['binance_testnet','bybit_demo'] as $provider){
        $report=acts_demo_pnl_report($db,$admin,$provider);
        demo_expect($report!==null&&count($report['groups'])===1&&$report['groups'][0]['state']==='MATCHED_ACTS_FILLS_ONLY'&&
            $report['groups'][0]['open_quantity']==='0.00099900'&&$report['groups'][0]['open_cost']==='49.61000000'&&
            $report['groups'][0]['realized_pnl']==='0.00000000','Database matched fill report mismatch.');
    }
    demo_expect(acts_demo_pnl_report($db,$user,'binance_testnet')===null,'Unauthorized financial report.');
    $h=acts_demo_gateway($db,$admin,'binance_testnet','history',[],$fixture);
    demo_expect(count($h['orders'])===1&&!$h['live']&&!str_contains(json_encode($h),$credentials['key']),'Demo history leak or live mode.');
    foreach(['binance_testnet','bybit_demo'] as $provider){
        $walletMode='normal';$r=acts_demo_wallet_reconcile($db,$admin,$provider,'check','',$walletFixture);
        demo_expect($r['state']==='MATCHED_OBSERVED_BALANCES'&&$r['checked_orders']===1&&$r['differences']===[]&&!$r['account_activity_fully_verified']&&!$r['live'],
            'Fee-adjusted opening/acquired wallet balances failed.');
        $walletMode='mismatch';$r=acts_demo_wallet_reconcile($db,$admin,$provider,'check','',$walletFixture);
        demo_expect($r['state']==='BALANCE_MISMATCH_REVIEW_REQUIRED'&&$r['differences']===[['asset'=>'USDT','expected'=>'50.39000000','observed'=>'50.38000000']],
            'Wallet mismatch was hidden.');
    }

    foreach(['binance_testnet'=>$bin,'bybit_demo'=>$byb] as $provider=>$intent){
        $owner=$admin['acts_user_id'];$row=DemoExchangeOrder($db,$owner,$provider,$intent['client_id']);
        $r=acts_demo_protection_positions($db,$admin,$provider,'BTCUSDT');$rule=acts_demo_protection_rule($row);
        demo_expect($r['state']==='PROTECTION_LOTS_VERIFIED'&&$r['open_quantity']==='0.00099900'&&$r['open_cost']==='49.61000000'&&
            count($r['lots'])===1&&$r['lots'][0]['frozen_rule']===$rule&&!$r['execution_allowed']&&!$r['live']&&
            $r['lots'][0]['stop_value']===acts_demo_fill_decimal(acts_live_mul('4961000000',(string)(10000-$rule['stop_loss_bps'])),12)&&
            $r['lots'][0]['target_value']===acts_demo_fill_decimal(acts_live_mul('4961000000',(string)(10000+$rule['take_profit_bps'])),12),
            'Matched protective lot quantity/cost/threshold failed.');
        demo_expect(acts_demo_protection_positions($db,$otherAdmin,$provider,'BTCUSDT')['state']==='ACCOUNT_SCOPE_REVIEW_REQUIRED','Foreign protection data exposed.');
        mysqli_begin_transaction($db);
        try{
            $rules=acts_paper_rule_current($db,$owner,'USDT');
            $rules['stop_loss_bps']=$rule['stop_loss_bps']===300?400:300;$rules['take_profit_bps']=$rule['take_profit_bps']===600?700:600;
            demo_expect(PaperRiskRule($db,$owner,'USDT')===null?PaperRiskRuleNew($db,$owner,'USDT',$rules):PaperRiskRuleUpdate($db,$owner,'USDT',$rules),'Fixture current rule change failed.');
            $changed=acts_demo_protection_positions($db,$admin,$provider,'BTCUSDT');
            demo_expect($changed===$r,'Current risk edit altered frozen protective lot.');
            // Historical v1 orders have no protection snapshot, never retrofit.
            mysqli_execute_query($db,'UPDATE app_demo_exchange_order SET protection_rule_body=NULL,protection_rule_sha256=NULL WHERE id=?',[$row['id']]);
            $old=acts_demo_protection_positions($db,$admin,$provider,'BTCUSDT');
            demo_expect($old['state']==='LEGACY_POSITION_REVIEW_REQUIRED'&&$old['open_cost']==='49.61000000'&&
                $old['lots'][0]['stop_value']===null&&$old['lots'][0]['target_value']===null,'Legacy protection fabricated.');
            mysqli_execute_query($db,'UPDATE app_demo_exchange_order SET protection_rule_body=?,protection_rule_sha256=? WHERE id=?',['{}',$row['protection_rule_sha256'],$row['id']]);
            demo_expect(acts_demo_protection_positions($db,$admin,$provider,'BTCUSDT')['state']==='PROTECTION_SNAPSHOT_REVIEW_REQUIRED','Tampered protection snapshot accepted.');
            mysqli_execute_query($db,'UPDATE app_demo_exchange_order SET protection_rule_body=? WHERE id=?',[$row['protection_rule_body'],$row['id']]);
            mysqli_execute_query($db,'UPDATE app_demo_instrument_evidence SET fee_response_body=? WHERE id=?',['{}',$row['instrument_evidence_id']]);
            demo_expect(acts_demo_protection_positions($db,$admin,$provider,'BTCUSDT')['state']==='PROTECTION_SOURCE_REVIEW_REQUIRED','Tampered historical instrument source accepted.');
        }finally{mysqli_rollback($db);}
    }
    echo "PASS: actual reconciled BUY fee-adjusted protective lots, frozen dynamic rule vs later edit, owner isolation, legacy and source tamper refusal.\n";

    // Read-only exit observations from actual saved terminal fixtures, both
    // sandbox protocols. Never a submit, status or cancel route.
    $previewStrategy=acts_strategy_create_version($db,$admin,'USDT','Read-only demo protection fixture','100.00',true,'momentum','0.00');
    demo_expect($previewStrategy>0&&acts_strategy_action($db,$admin,'approve',$previewStrategy)&&
        acts_strategy_action($db,$admin,'enable',$previewStrategy,'100.00'),'Protective preview fixture strategy unavailable.');
    foreach(['binance_testnet'=>$bin,'bybit_demo'=>$byb] as $provider=>$intent){
        $owner=$admin['acts_user_id'];$digest=hash('sha256',$provider.':'.$credentials['key']);$walletMode='normal';
        $exitCalls=[];$exitMode='hold';
        $exitFixture=static function(string $p,string $action,array $i,array $k)use(&$exitCalls,&$exitMode,$walletFixture):array{
            $exitCalls[]=$action;
            if($action==='account'){demo_expect($k!==[],'Unsigned wallet read.');return $walletFixture($p,$action,$i,$k);}
            if($action==='instrument'){
                demo_expect($k===[],'Credentialed public metadata request.');
                return demo_instrument_fixture($p,$i['symbol'],match($exitMode){'metadata_unavailable'=>'unavailable','metadata_wrong'=>'wrong_symbol','tight_max'=>'tight_max',default=>'good'});
            }
            if($action==='fee'){demo_expect($k!==[],'Unsigned fee read.');return demo_fee_fixture($p,$i['symbol'],$exitMode==='fee_unavailable'?'fee_unavailable':'good');}
            if($action==='price_band'){demo_expect($k===[],'Credentialed public sell-band request.');return demo_price_band_fixture($p,$i['symbol'],$exitMode);}
            demo_expect($action==='exit_book'&&$k===[],'Exit observation reached non-read or credentialed public route.');
            return demo_exit_book_fixture($p,$i['symbol'],$exitMode);
        };
        $planData=['provider'=>$provider,'symbol'=>'BTCUSDT','strategy_id'=>$previewStrategy,'quantity'=>'0.001','max_daily_attempts'=>1];
        demo_expect(acts_demo_auto_enable($db,$admin,$planData,'ENABLE DEMO AUTO'),'Fixture preview plan unavailable.');
        $planId=(int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT id FROM app_demo_auto_plan WHERE user=? AND provider=? AND symbol=?',[$owner,$provider,'BTCUSDT']))[0];
        $previewConfirm='PREVIEW ONE READ-ONLY DEMO PROTECTION';
        demo_expect(acts_demo_local_protection_preview($db,$admin,$planId,$previewConfirm,$exitFixture)['state']==='SAFE_READ_ONLY_POSTURE_REQUIRED'&&
            $exitCalls===[],'Unsafe preview reached transport.');
        $priorAutomation=getenv('ACTS_ENABLE_DEMO_AUTOMATION');
        putenv('ACTS_ENABLE_DEMO_ORDERS=0');putenv('ACTS_ENABLE_DEMO_AUTOMATION=0');
        try{
            demo_expect(acts_demo_local_protection_preview($db,$otherAdmin,$planId,$previewConfirm,$exitFixture)['state']==='ENABLED_APPROVED_PLAN_REQUIRED'&&
                acts_demo_local_protection_preview($db,$admin,$planId,'',$exitFixture)['state']==='CONFIRMATION_REQUIRED'&&$exitCalls===[],
                'Foreign or unconfirmed preview accessed provider.');
            $beforeOrders=count(DemoExchangeOrders($db,$owner,$provider));
            $beforeObservations=count(DemoExitObservations($db,$owner,$provider,'BTCUSDT'));
            foreach(['sl'=>'STOP_LOSS_THRESHOLD','tp'=>'TAKE_PROFIT_THRESHOLD','hold'=>'HOLD_THRESHOLD_NOT_REACHED'] as $exitMode=>$expect){
                $before=count($exitCalls);
                $p=acts_demo_local_protection_preview($db,$admin,$planId,$previewConfirm,$exitFixture);
                demo_expect($p['state']==='FIXED_PROTECTION_PREVIEW_ONLY'&&$p['mode']==='TEST_FIXTURE_ONLY'&&$p['fixed_trigger']===$expect&&
                    $p['candidate_quantity']==='0.00090000'&&$p['residual_quantity']==='0.00009900'&&$p['trailing_rule_present']&&
                    !$p['order_submitted']&&!$p['execution_allowed']&&!$p['live']&&!$p['trailing_execution_verified']&&$p['read_requests']===5&&
                    array_slice($exitCalls,$before)===['account','instrument','fee','price_band','exit_book'],'One-shot exact protection preview failed: '.json_encode($p));
            }
            $exitMode='fee_unavailable';$p=acts_demo_local_protection_preview($db,$admin,$planId,$previewConfirm,$exitFixture);
            demo_expect($p['state']==='FEE_REVIEW_REQUIRED'&&$p['read_requests']===3&&!isset($p['fixed_trigger'])&&
                count(DemoExchangeOrders($db,$owner,$provider))===$beforeOrders&&count(DemoExitObservations($db,$owner,$provider,'BTCUSDT'))===$beforeObservations,
                'Failure reused older receipt or created journal/observation.');
        }finally{
            putenv('ACTS_ENABLE_DEMO_ORDERS=1');
            if($priorAutomation===false){putenv('ACTS_ENABLE_DEMO_AUTOMATION');}else{putenv('ACTS_ENABLE_DEMO_AUTOMATION='.$priorAutomation);}
            acts_demo_auto_control($db,$admin,'off',[],$planId);
        }
        $exitCalls=[];$exitMode='hold';
        $r=acts_demo_exit_observe($db,$otherAdmin,$provider,'BTCUSDT',$exitFixture);
        demo_expect($r['state']==='ACCOUNT_SCOPE_REVIEW_REQUIRED'&&$exitCalls===[],'Foreign exit observation accessed account.');
        $r=acts_demo_exit_observe($db,$admin,$provider,'ETHUSDT',$exitFixture);
        demo_expect($r['state']==='NO_POSITION'&&$exitCalls===[],'No-position observation called transport.');
        $prior=count(DemoExitObservations($db,$owner,$provider,'BTCUSDT'));
        $walletMode='mismatch';$r=acts_demo_exit_observe($db,$admin,$provider,'BTCUSDT',$exitFixture);
        demo_expect($r['state']==='ACCOUNT_BALANCE_REVIEW_REQUIRED','Unmatched account used for exit value.');
        $walletMode='normal';
        $modes=['fee_unavailable'=>'FEE_REVIEW_REQUIRED','book_unavailable'=>'BOOK_REVIEW_REQUIRED','wrong_symbol'=>'BOOK_REVIEW_REQUIRED',
            'crossed'=>'BOOK_REVIEW_REQUIRED','thin'=>'SELL_NOTIONAL_RANGE','metadata_unavailable'=>'SELL_METADATA_REVIEW_REQUIRED',
            'metadata_wrong'=>'SELL_METADATA_REVIEW_REQUIRED','band_unavailable'=>'SELL_BAND_REVIEW_REQUIRED','band_stale'=>'SELL_BAND_REVIEW_REQUIRED',
            'band_future'=>'SELL_BAND_REVIEW_REQUIRED','band_wrong_symbol'=>'SELL_BAND_REVIEW_REQUIRED','sell_band_block'=>'SELL_PRICE_BAND_RANGE'];
        if($provider==='bybit_demo'){$modes+=['book_stale'=>'BOOK_REVIEW_REQUIRED','book_future'=>'BOOK_REVIEW_REQUIRED'];}
        foreach($modes as $mode=>$state){
            $exitMode=$mode;$r=acts_demo_exit_observe($db,$admin,$provider,'BTCUSDT',$exitFixture);
            demo_expect($r['state']===$state&&!isset($r['observation_id'])&&!$r['execution_allowed']&&
                count(DemoExitObservations($db,$owner,$provider,'BTCUSDT'))===$prior,'Invalid exit source saved trigger: '.$mode);
        }
        $orders=count(DemoExchangeOrders($db,$owner,$provider));
        foreach(['sl'=>'STOP_LOSS_THRESHOLD','tp'=>'TAKE_PROFIT_THRESHOLD','hold'=>'HOLD_THRESHOLD_NOT_REACHED'] as $mode=>$state){
            $exitMode=$mode;$before=count($exitCalls);
            $r=acts_demo_exit_observe($db,$admin,$provider,'BTCUSDT',$exitFixture);
            demo_expect($r['state']===$state&&!$r['execution_allowed']&&!$r['live']&&$r['quantity']==='0.00090000'&&$r['oldest_lot_quantity']==='0.00099900'&&$r['residual_quantity']==='0.00009900'&&
                $r['residual_dust_at_observed_limit']===true&&$r['candidate_filters_verified']===true&&
                array_slice($exitCalls,$before)===['account','instrument','fee','price_band','exit_book']&&count(DemoExchangeOrders($db,$owner,$provider))===$orders,
                'SL/TP/HOLD did not remain exact read-only preview: '.$mode);
            $row=DemoExitObservation($db,$owner,$r['observation_id']);
            $verified=acts_demo_exit_observation_verify($row,$owner,$provider,'BTCUSDT',$digest,(int)$row['observed_ms'],true);
            demo_expect($verified!==null&&$verified['state']===$state&&$verified['net_quote']===$r['net_quote']&&
                acts_demo_exit_observation_verify($row,$owner,$provider,'BTCUSDT',$digest,(int)$row['observed_ms']+15001)===null&&
                acts_demo_exit_observation_verify(array_replace($row,['evidence_body'=>'{}']),$owner,$provider,'BTCUSDT',$digest,(int)$row['observed_ms'])===null&&
                DemoExitObservation($db,$otherAdmin['acts_user_id'],(int)$row['id'])===null&&
                !DemoExitObservationUpdate($db,(int)$row['id'],[])&&!DemoExitObservationStat($db,(int)$row['id'],0),'Exit proof freshness/hash/owner or immutability failed.');
            $data=json_decode($row['evidence_body'],true,32,JSON_THROW_ON_ERROR);
            demo_expect($data['version']==='demo_exit_observation_v3'&&$r['allocated_cost']===acts_demo_fill_decimal(acts_demo_pnl_div(acts_live_mul('4961000000','90000'),'99900'),8),
                'Proportional rounded oldest-lot cost mismatch.');
            // Preserve old v1 interpretation as read-only evidence; it cannot
            // satisfy new version-specific validation.
            $old=$data;$old['version']='demo_exit_observation_v1';
            unset($old['metadata_body'],$old['metadata_ms'],$old['band_body'],$old['band_ms']);
            $b=acts_demo_exit_book($provider,'BTCUSDT',['status'=>200,'body'=>$old['book_body']],$old['book_ms']);
            $f=acts_demo_fee_rate($provider,'BTCUSDT',['status'=>200,'body'=>$old['fee_body']],$old['fee_ms'],'sell');
            $old['valuation']=acts_demo_exit_valuation($old['lot'],$b,$f,$old['balances'],'BTCUSDT');
            $oldBody=json_encode($old,JSON_THROW_ON_ERROR);$oldRow=array_replace($row,['evidence_body'=>$oldBody,'evidence_sha256'=>hash('sha256',$oldBody),'decision'=>$old['valuation']['state']]);
            demo_expect(acts_demo_exit_observation_verify($oldRow,$owner,$provider,'BTCUSDT',$digest,(int)$row['observed_ms'])!==null&&
                acts_demo_exit_observation_verify($oldRow,$owner,$provider,'BTCUSDT',$digest,(int)$row['observed_ms'],true)===null,
                'Legacy v1 observation was reinterpreted or admitted as v2.');

            $fee=acts_demo_fee_rate($provider,'BTCUSDT',['status'=>200,'body'=>$data['fee_body']],$data['fee_ms'],'sell');
            demo_expect($fee['rate_units']===($provider==='binance_testnet'?'150000':'100000')&&$fee['expected_fee_asset']==='USDT','SELL rate component/currency mismatched.');
        }
        foreach(['partial_depth'=>['0.00050000','50000.00000000',false],'tight_max'=>['0.00080000','50000.00000000',true],
            'off_tick'=>['0.00090000','50000.00000000',true]] as $mode=>[$quantity,$limit,$dust]){
            $exitMode=$mode;$r=acts_demo_exit_observe($db,$admin,$provider,'BTCUSDT',$exitFixture);
            demo_expect(isset($r['observation_id'])&&$r['quantity']===$quantity&&$r['limit_price']===$limit&&
                $r['residual_dust_at_observed_limit']===$dust&&!$r['execution_allowed']&&count(DemoExchangeOrders($db,$owner,$provider))===$orders,
                'Dynamic depth/notional/tick rounded candidate invalid: '.$mode);
        }
        demo_expect(count(DemoExitObservations($db,$owner,$provider,'BTCUSDT'))===$prior+6,'Exit observation durable record count mismatch.');
        demo_expect(acts_demo_trailing_rule_save($db,$admin,$provider,'BTCUSDT',0,'SET FUTURE DEMO TRAILING RULE')['state']==='FUTURE_RULE_SAVED'&&
            acts_demo_trailing_rule_chain($db,$owner,$provider,'BTCUSDT')['latest']['trailing_bps']===0,'Future trailing OFF edit failed.');
        // Current setting OFF does not rewrite an already frozen 5% lot.
        $exitMode='hold';usleep(3000);$tr=acts_demo_exit_observe($db,$admin,$provider,'BTCUSDT',$exitFixture);
        $t=acts_demo_trailing_record($db,$admin,$provider,'BTCUSDT',$tr['observation_id']);
        demo_expect($t['state']==='TRAILING_HOLD'&&$t['sampled_peak_price']==='50000.00000000'&&$t['trailing_bps']===500&&
            !$t['execution_allowed']&&$t['sampled_only'],'Initial actual observed price/frozen rule failed: '.$t['state']);
        $buy=$t['buy_order_id'];$first=DemoTrailingSample($db,$buy,1);
        $exitMode='tp';usleep(3000);$tr=acts_demo_exit_observe($db,$admin,$provider,'BTCUSDT',$exitFixture);
        $t=acts_demo_trailing_record($db,$admin,$provider,'BTCUSDT',$tr['observation_id']);
        demo_expect($t['state']==='TRAILING_HOLD'&&$t['sampled_peak_price']==='55000.00000000'&&$t['threshold_price_exact']==='52250.000000000000','Rising sampled peak failed: '.$t['state']);
        demo_expect(acts_demo_trailing_record($db,$admin,$provider,'BTCUSDT',$tr['observation_id'])['state']==='OBSERVATION_ALREADY_USED_OR_OLD'&&
            acts_demo_trailing_record($db,$otherAdmin,$provider,'BTCUSDT',$tr['observation_id'])['state']==='ACCOUNT_SCOPE_REVIEW_REQUIRED','Replay or foreign sample accepted.');
        $exitMode='hold';usleep(3000);$tr=acts_demo_exit_observe($db,$admin,$provider,'BTCUSDT',$exitFixture);
        $sampleBefore=DemoTrailingHead($db,$buy);
        mysqli_execute_query($db,'UPDATE app_demo_trailing_sample SET evidence_body=? WHERE id=?',['{}',$first['id']]);
        demo_expect(acts_demo_trailing_record($db,$admin,$provider,'BTCUSDT',$tr['observation_id'])['state']==='TRAILING_HISTORY_REVIEW_REQUIRED','Tampered historical sample accepted.');
        mysqli_execute_query($db,'UPDATE app_demo_trailing_sample SET evidence_body=? WHERE id=?',[$first['evidence_body'],$first['id']]);
        mysqli_execute_query($db,'UPDATE app_demo_trailing_head SET sample_count=sample_count+1 WHERE id=?',[$sampleBefore['id']]);
        demo_expect(acts_demo_trailing_record($db,$admin,$provider,'BTCUSDT',$tr['observation_id'])['state']==='TRAILING_HISTORY_REVIEW_REQUIRED','Truncated sample chain reset peak.');
        mysqli_execute_query($db,'UPDATE app_demo_trailing_head SET sample_count=? WHERE id=?',[$sampleBefore['sample_count'],$sampleBefore['id']]);
        $t=acts_demo_trailing_record($db,$admin,$provider,'BTCUSDT',$tr['observation_id']);
        demo_expect($t['state']==='TRAILING_THRESHOLD'&&$t['sampled_peak_price']==='55000.00000000'&&
            $t['fixed_decision']==='HOLD_THRESHOLD_NOT_REACHED'&&count(DemoExchangeOrders($db,$owner,$provider))===$orders,
            'Falling trailing trigger changed fixed decision or sent order: '.$t['state']);
        $staleObs=acts_demo_exit_observe($db,$admin,$provider,'BTCUSDT',$exitFixture);$stale=DemoExitObservation($db,$owner,$staleObs['observation_id']);
        $o=json_decode($stale['evidence_body'],true,32,JSON_THROW_ON_ERROR);
        foreach(['account_ms','metadata_ms','fee_ms','band_ms','book_ms'] as $field){$o[$field]-=20000;}
        $oldBody=json_encode($o,JSON_THROW_ON_ERROR);
        mysqli_execute_query($db,'UPDATE app_demo_exit_observation SET evidence_body=?,evidence_sha256=?,observed_ms=? WHERE id=?',
            [$oldBody,hash('sha256',$oldBody),$o['book_ms'],$stale['id']]);
        demo_expect(acts_demo_trailing_record($db,$admin,$provider,'BTCUSDT',$staleObs['observation_id'])['state']==='OBSERVATION_REVIEW_REQUIRED','Stale observation raised peak.');
        mysqli_execute_query($db,'UPDATE app_demo_exit_observation SET evidence_body=?,evidence_sha256=?,observed_ms=? WHERE id=?',
            [$stale['evidence_body'],$stale['evidence_sha256'],$stale['observed_ms'],$stale['id']]);
        // Explicit current-generation control is OFF by default. Neither a
        // valid observation nor any prior legacy receipt authorizes an order.
        $last=$r['observation_id'];
        demo_expect(acts_demo_protection_control($db,$admin,$provider,'BTCUSDT','show')['state']==='RESERVATIONS_OFF'&&
            acts_demo_protection_reserve($db,$admin,$provider,'BTCUSDT',$last)['state']==='RESERVATIONS_OFF'&&
            acts_demo_protection_control($db,$admin,$provider,'BTCUSDT','on','YES')['state']==='CONFIRMATION_REQUIRED'&&
            acts_demo_protection_control($db,$otherAdmin,$provider,'BTCUSDT','on','ENABLE DEMO PROTECTION RESERVATIONS')['state']==='ACCOUNT_SCOPE_REVIEW_REQUIRED',
            'Default OFF, confirmation or owner scope bypassed.');
        demo_expect(acts_demo_protection_control($db,$admin,$provider,'BTCUSDT','on','ENABLE DEMO PROTECTION RESERVATIONS')['state']==='RESERVATIONS_ON','Explicit control ON failed.');
        demo_expect(acts_demo_protection_reserve($db,$admin,$provider,'BTCUSDT',$last)['state']==='OBSERVATION_GENERATION_OR_CONTROL_REVIEW_REQUIRED','Observation from before opt-in used.');
        usleep(3000);$exitMode='hold';$hold=acts_demo_exit_observe($db,$admin,$provider,'BTCUSDT',$exitFixture);
        demo_expect(acts_demo_protection_reserve($db,$admin,$provider,'BTCUSDT',$hold['observation_id'])['state']==='NO_PROTECTIVE_TRIGGER','HOLD reserved.');
        $exitMode='sl';$trigger=acts_demo_exit_observe($db,$admin,$provider,'BTCUSDT',$exitFixture);
        $proof=DemoExitObservation($db,$owner,$trigger['observation_id']);
        // Stale and foreign profile generation evidence cannot reserve.
        mysqli_execute_query($db,'UPDATE app_demo_exit_observation SET evidence_body=? WHERE id=?',['{}',$proof['id']]);
        demo_expect(acts_demo_protection_reserve($db,$admin,$provider,'BTCUSDT',$proof['id'])['state']==='OBSERVATION_REVIEW_REQUIRED','Tampered observation reserved.');
        mysqli_execute_query($db,'UPDATE app_demo_exit_observation SET evidence_body=? WHERE id=?',[$proof['evidence_body'],$proof['id']]);
        $old=json_decode($proof['evidence_body'],true,32,JSON_THROW_ON_ERROR);
        foreach(['account_ms','metadata_ms','fee_ms','band_ms','book_ms'] as $f){$old[$f]-=20000;}
        $oldBody=json_encode($old,JSON_THROW_ON_ERROR);
        mysqli_execute_query($db,'UPDATE app_demo_exit_observation SET evidence_body=?,evidence_sha256=?,observed_ms=? WHERE id=?',
            [$oldBody,hash('sha256',$oldBody),$old['book_ms'],$proof['id']]);
        demo_expect(acts_demo_protection_reserve($db,$admin,$provider,'BTCUSDT',$proof['id'])['state']==='OBSERVATION_REVIEW_REQUIRED','Stale valid-hash observation reserved.');
        mysqli_execute_query($db,'UPDATE app_demo_exit_observation SET evidence_body=?,evidence_sha256=?,observed_ms=? WHERE id=?',
            [$proof['evidence_body'],$proof['evidence_sha256'],$proof['observed_ms'],$proof['id']]);
        $scope=acts_demo_protection_scope($db,$provider);$ctrl=DemoProtectionControl($db,$owner,$provider,'BTCUSDT',$scope);
        mysqli_execute_query($db,'UPDATE app_demo_protection_control SET evidence_body=? WHERE id=?',['{}',$ctrl['id']]);
        demo_expect(acts_demo_protection_reserve($db,$admin,$provider,'BTCUSDT',$proof['id'])['state']==='CONTROL_EVIDENCE_REVIEW_REQUIRED','Tampered opt-in reserved.');
        mysqli_execute_query($db,'UPDATE app_demo_protection_control SET evidence_body=? WHERE id=?',[$ctrl['evidence_body'],$ctrl['id']]);
        $lock='acts_demo_'.substr(hash('sha256',(string)mysqli_fetch_row(mysqli_query($db,'SELECT DATABASE()'))[0].':'.$provider),0,40);
        demo_expect((int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT GET_LOCK(?,0)',[$lock]))[0]===1,'Test provider lock failed.');
        $otherDb=acts_app_db();
        try{demo_expect(acts_demo_protection_reserve($otherDb,$admin,$provider,'BTCUSDT',$proof['id'])['state']==='BUSY','Concurrent reservation bypassed provider lock.');}
        finally{mysqli_close($otherDb);mysqli_execute_query($db,'SELECT RELEASE_LOCK(?)',[$lock]);}
        // No actual order even when global order enable is ON; reservation
        // only has a stable future client ID and no exchange order journal.
        $beforeOrders=count(DemoExchangeOrders($db,$owner,$provider));
        $reserved=acts_demo_protection_reserve($db,$admin,$provider,'BTCUSDT',$proof['id']);
        demo_expect($reserved['state']==='RESERVED_NOT_AUTHORIZED'&&!$reserved['execution_allowed']&&!$reserved['live']&&
            count(DemoExchangeOrders($db,$owner,$provider))===$beforeOrders&&count(DemoProtectionReservations($db,$owner,$provider,'BTCUSDT'))===1,
            'Reservation was not durable/non-executable.');
        $manual=array_replace($intent,['client_id'=>$reserved['client_id'],'side'=>'sell','quantity'=>$reserved['quantity'],'limit_price'=>$reserved['limit_price']]);
        $before=count($calls);
        demo_expect(acts_demo_gateway($db,$admin,$provider,'submit',$manual,$fixture)['state']==='PROTECTIVE_RESERVATION_NOT_AUTHORIZED'&&count($calls)===$before,'Reservation smuggled through manual submit.');
        $dupe=acts_demo_protection_reserve($db,$admin,$provider,'BTCUSDT',$proof['id']);
        demo_expect($dupe['state']==='ALREADY_RESERVED_REVIEW_REQUIRED'&&$dupe['reservation_id']===$reserved['reservation_id'],'Same observation created second reservation.');
        $exitMode='tp';$new=acts_demo_exit_observe($db,$admin,$provider,'BTCUSDT',$exitFixture);
        demo_expect(acts_demo_protection_reserve($db,$admin,$provider,'BTCUSDT',$new['observation_id'])['state']==='ALREADY_RESERVED_REVIEW_REQUIRED'&&
            count(DemoProtectionReservations($db,$owner,$provider,'BTCUSDT'))===1,'New observation/trigger duplicated unchanged lot claim.');
        $rid=$reserved['reservation_id'];$auth='ENABLE DEMO PROTECTION EXECUTION PREPARATION';
        demo_expect(acts_demo_execution_control($db,$admin,$provider,'BTCUSDT','show')['state']==='EXECUTION_PREPARATION_OFF'&&
            acts_demo_execution_control($db,$admin,$provider,'BTCUSDT','on','YES')['state']==='CONFIRMATION_REQUIRED'&&
            acts_demo_execution_control($db,$otherAdmin,$provider,'BTCUSDT','on',$auth)['state']==='ACCOUNT_SCOPE_REVIEW_REQUIRED'&&
            acts_demo_protection_consume($db,$admin,$provider,'BTCUSDT',$rid,$new['observation_id'])['state']==='EXECUTION_PREPARATION_OFF',
            'Independent execution preparation consent not default OFF.');
        demo_expect(acts_demo_execution_control($db,$admin,$provider,'BTCUSDT','on',$auth)['state']==='EXECUTION_PREPARATION_ON'&&
            acts_demo_protection_consume($db,$admin,$provider,'BTCUSDT',$rid,(int)$proof['id'])['state']==='FRESH_POST_CONSENT_OBSERVATION_REQUIRED'&&
            acts_demo_protection_consume($db,$otherAdmin,$provider,'BTCUSDT',$rid,$new['observation_id'])['state']==='RESERVATION_REVIEW_REQUIRED',
            'Old or foreign trigger consumption allowed.');
        usleep(3000);$exitMode='tp';$changed=acts_demo_exit_observe($db,$admin,$provider,'BTCUSDT',$exitFixture);
        demo_expect(acts_demo_protection_consume($db,$admin,$provider,'BTCUSDT',$rid,$changed['observation_id'])['state']==='TRIGGER_OR_CANDIDATE_CHANGED_REVIEW_REQUIRED',
            'Changed price or trigger consumed.');
        $exitMode='hold';$hold2=acts_demo_exit_observe($db,$admin,$provider,'BTCUSDT',$exitFixture);
        demo_expect(acts_demo_protection_consume($db,$admin,$provider,'BTCUSDT',$rid,$hold2['observation_id'])['state']==='TRIGGER_OR_CANDIDATE_CHANGED_REVIEW_REQUIRED',
            'HOLD consumed.');
        $exitMode='sl';$fresh=acts_demo_exit_observe($db,$admin,$provider,'BTCUSDT',$exitFixture);
        $freshRow=DemoExitObservation($db,$owner,$fresh['observation_id']);
        mysqli_execute_query($db,'UPDATE app_demo_exit_observation SET evidence_body=? WHERE id=?',['{}',$freshRow['id']]);
        demo_expect(acts_demo_protection_consume($db,$admin,$provider,'BTCUSDT',$rid,$fresh['observation_id'])['state']==='OBSERVATION_REVIEW_REQUIRED',
            'Tampered fresh evidence consumed.');
        mysqli_execute_query($db,'UPDATE app_demo_exit_observation SET evidence_body=? WHERE id=?',[$freshRow['evidence_body'],$freshRow['id']]);
        $scope=acts_demo_protection_scope($db,$provider);
        $es=$scope+['reservation_control_id'=>(int)$ctrl['id'],'reservation_control_sha256'=>$ctrl['evidence_sha256']];
        $ec=DemoExecutionControl($db,$owner,$provider,'BTCUSDT',$es);
        mysqli_execute_query($db,'UPDATE app_demo_execution_control SET evidence_body=? WHERE id=?',['{}',$ec['id']]);
        demo_expect(acts_demo_protection_consume($db,$admin,$provider,'BTCUSDT',$rid,$fresh['observation_id'])['state']==='EXECUTION_CONTROL_REVIEW_REQUIRED','Tampered execution consent consumed.');
        mysqli_execute_query($db,'UPDATE app_demo_execution_control SET evidence_body=? WHERE id=?',[$ec['evidence_body'],$ec['id']]);
        demo_expect((int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT GET_LOCK(?,0)',[$lock]))[0]===1,'Test provider lock failed.');
        $otherDb=acts_app_db();
        try{demo_expect(acts_demo_protection_consume($otherDb,$admin,$provider,'BTCUSDT',$rid,$fresh['observation_id'])['state']==='BUSY','Concurrent consumption bypassed lock.');}
        finally{mysqli_close($otherDb);mysqli_execute_query($db,'SELECT RELEASE_LOCK(?)',[$lock]);}
        $rrow=mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT * FROM app_demo_protection_reservation WHERE id=?',[$rid]));
        mysqli_execute_query($db,'UPDATE app_demo_protection_reservation SET evidence_body=? WHERE id=?',['{}',$rid]);
        demo_expect(acts_demo_protection_consume($db,$admin,$provider,'BTCUSDT',$rid,$fresh['observation_id'])['state']==='RESERVATION_REVIEW_REQUIRED','Tampered reservation consumed.');
        mysqli_execute_query($db,'UPDATE app_demo_protection_reservation SET evidence_body=? WHERE id=?',[$rrow['evidence_body'],$rid]);
        $before=count($exitCalls);
        if($provider==='binance_testnet'){
            $result=acts_demo_protection_consume($db,$admin,$provider,'BTCUSDT',$rid,$fresh['observation_id']);
            demo_expect($result['state']==='CONSUMED_NOT_SUBMITTED'&&!$result['execution_allowed']&&!$result['submit_attempted'],'Valid consumption failed: '.$result['state']);
        }else{
            // Real elapsed expiry (no injected/backdated clock). A fresh
            // matching observation cannot silently extend the original claim.
            sleep(61);
            $fresh=acts_demo_exit_observe($db,$admin,$provider,'BTCUSDT',$exitFixture);
            demo_expect(acts_demo_protection_consume($db,$admin,$provider,'BTCUSDT',$rid,$fresh['observation_id'])['state']==='RESERVATION_EXPIRED_REVIEW_REQUIRED','Expired reservation consumed.');
            $before=count($exitCalls);
            $result=acts_demo_protection_consume($db,$admin,$provider,'BTCUSDT',$rid,0,'ABANDON UNATTEMPTED DEMO PROTECTION');
            demo_expect($result['state']==='ABANDONED_NOT_SUBMITTED'&&!$result['execution_allowed']&&!$result['submit_attempted'],'Explicit abandon failed: '.$result['state']);
        }
        $cons=DemoProtectionConsumption($db,$owner,$rid);
        demo_expect($cons!==null&&acts_demo_protection_consumption_verified($cons,$owner,$rid)&&count($exitCalls)===$before&&
            count(DemoExchangeOrders($db,$owner,$provider))===$beforeOrders&&
            acts_demo_protection_consume($db,$admin,$provider,'BTCUSDT',$rid,$fresh['observation_id'])['state']==='ALREADY_CONSUMED_OR_ABANDONED_REVIEW_REQUIRED'&&
            acts_demo_protection_consume($db,$admin,$provider,'BTCUSDT',$rid,0,'ABANDON UNATTEMPTED DEMO PROTECTION')['state']==='ALREADY_CONSUMED_OR_ABANDONED_REVIEW_REQUIRED'&&
            !DemoProtectionConsumptionUpdate($db,(int)$cons['id'],[])&&!DemoProtectionConsumptionStat($db,(int)$cons['id'],0),
            'Consumption not durable, append-only, no-journal or one-time.');
        $before=count($calls);
        demo_expect(acts_demo_gateway($db,$admin,$provider,'submit',$manual,$fixture)['state']==='PROTECTIVE_RESERVATION_NOT_AUTHORIZED'&&count($calls)===$before,
            'Consumed or abandoned client bypassed manual submit.');
        demo_expect(acts_demo_protection_reserve($db,$admin,$provider,'BTCUSDT',$fresh['observation_id'])['state']==='ALREADY_RESERVED_REVIEW_REQUIRED',
            'Consumption or abandonment silently reassigned claim.');
        $new=$fresh;
        demo_expect(acts_demo_protection_control($db,$admin,$provider,'BTCUSDT','off')['state']==='RESERVATIONS_OFF'&&
            acts_demo_protection_reserve($db,$admin,$provider,'BTCUSDT',$new['observation_id'])['state']==='RESERVATIONS_OFF','OFF not enforced.');
        demo_expect(acts_demo_protection_control($db,$admin,$provider,'BTCUSDT','on','ENABLE DEMO PROTECTION RESERVATIONS')['state']==='RESERVATIONS_ON','Re-enable failed.');
        demo_expect(acts_demo_execution_control($db,$admin,$provider,'BTCUSDT','show')['state']==='EXECUTION_PREPARATION_OFF','Reservation re-enable reused execution preparation consent.');
        $priorScope=acts_demo_protection_scope($db,$provider);
        // Disable/enable same key in same second invalidates old consent and observation.
        demo_expect(acts_api_profile_change($db,$admin,$provider,'disable')&&
            acts_demo_protection_control($db,$admin,$provider,'BTCUSDT','show')['state']==='PROFILE_DISABLED_PROTECTION_OFF'&&
            acts_api_profile_change($db,$admin,$provider,'enable'),'Same-key disable/enable fixture failed.');
        $afterScope=acts_demo_protection_scope($db,$provider);
        demo_expect($afterScope['profile_revision']>$priorScope['profile_revision']&&$afterScope['key_digest']===$priorScope['key_digest']&&
            acts_demo_protection_control($db,$admin,$provider,'BTCUSDT','show')['state']==='RESERVATIONS_OFF'&&
            acts_demo_protection_reserve($db,$admin,$provider,'BTCUSDT',$new['observation_id'])['state']==='RESERVATIONS_OFF','Same-key generation reused ON.');
        demo_expect(acts_demo_protection_control($db,$admin,$provider,'BTCUSDT','on','ENABLE DEMO PROTECTION RESERVATIONS')['state']==='RESERVATIONS_ON'&&
            acts_demo_protection_reserve($db,$admin,$provider,'BTCUSDT',$new['observation_id'])['state']==='OBSERVATION_GENERATION_OR_CONTROL_REVIEW_REQUIRED','New consent reused old observation.');
        demo_expect(acts_demo_protection_control($db,$admin,$provider,'BTCUSDT','off')['state']==='RESERVATIONS_OFF','Fixture opt-out failed.');
        usleep(3000);$exitMode='hold';$tr=acts_demo_exit_observe($db,$admin,$provider,'BTCUSDT',$exitFixture);
        $t=acts_demo_trailing_record($db,$admin,$provider,'BTCUSDT',$tr['observation_id']);
        demo_expect($t['state']==='TRAILING_THRESHOLD'&&$t['sampled_peak_price']==='55000.00000000'&&$t['sample_count']===4,
            'Profile generation reset sampled peak: '.$t['state']);
        demo_expect(!DemoProtectionControlUpdate($db,(int)$ctrl['id'],[])&&!DemoProtectionControlStat($db,(int)$ctrl['id'],0)&&
            !DemoProtectionReservationUpdate($db,$reserved['reservation_id'],[])&&!DemoProtectionReservationStat($db,$reserved['reservation_id'],0),
            'Append-only control/reservation mutation allowed.');

    }
    echo "PASS: one explicit read-only capability-to-fixed SL/TP/HOLD same-snapshot preview, owner/consent/safe-posture denied, failed latest no fallback or observation/order change.\n";
    echo "PASS: separate default OFF preparation, exact post-consent trigger, tamper/foreign/HOLD/lock refusal, one-time no-submit consumption, actual elapsed expiry/explicit abandonment, no reassignment or manual bypass.\n";
    echo "PASS: default OFF explicit profile-generation opt-in, stale/HOLD/foreign/tamper, unique unchanged-lot reservation, no journal or manual submit bypass, same-key rotation and opt-out.
";
    echo "PASS: both sandbox SELL metadata and SELL-side bands, dynamic depth/notional limits, tick/step floor, proportional oldest FIFO lot cost, residual dust, fresh v2 evidence and v1 historical compatibility.\n";
    // A second BUY with all terminal fees and actual remaining fixture
    // wallet matched is allowed. Roll back only this extra test journal.
    mysqli_begin_transaction($db);
    try {
        demo_expect(RiskControlStat($db,1,$admin['acts_user_id'],0),'Resume isolated post-fill admission test.');
        foreach(['binance_testnet'=>$bin,'bybit_demo'=>$byb] as $provider=>$intent){
            $walletMode='normal';$next=array_replace($intent,['client_id'=>'acts-demo-'.str_repeat('5',24)]);
            $tooMuch=array_replace($next,['quantity'=>'0.0011']);
            $before=count($calls);$r=acts_demo_gateway($db,$admin,$provider,'submit',$tooMuch,$fixture);
            demo_expect($r['state']==='INSUFFICIENT_VERIFIED_DEMO_QUOTE'&&!$r['submit_attempted']&&count($calls)===$before+1,'Fee-adjusted free quote overrun accepted.');
            $r=acts_demo_gateway($db,$admin,$provider,'submit',$next,$fixture);
            demo_expect($r['state']==='ACKNOWLEDGED_CHECK_STATUS'&&$r['submit_attempted']&&!$r['live'],'Matched post-fill wallet denied valid next demo fixture BUY.');
        }
    }finally{mysqli_rollback($db);}
    echo "PASS: exact matched terminal fee-adjusted balances permit next fixture BUY and reject spending beyond current free quote.\n";

    // Disposable SELL tests, rollback each provider separately. No actual request.
    foreach(['binance_testnet'=>$bin,'bybit_demo'=>$byb] as $provider=>$intent){
        mysqli_begin_transaction($db);
        try{
            $owner=$admin['acts_user_id'];$digest=hash('sha256',$provider.':'.$credentials['key']);
            $baseline=DemoWalletBaseline($db,$owner,$provider,$digest);
            $history=acts_demo_wallet_history($db,$owner,$provider,$digest,$baseline,true,'BTCUSDT');
            demo_expect($history['tracked_base_units']==='99900','Net tracked base not fee-adjusted.');
            $sellIntent=array_replace($intent,['client_id'=>'acts-demo-'.str_repeat('6',24),'side'=>'sell','quantity'=>'0.0004','limit_price'=>'60000']);
            $before=count($calls);
            $foreign=acts_demo_gateway($db,$otherAdmin,$provider,'submit',$sellIntent,$fixture);
            demo_expect($foreign['state']==='ACCOUNT_SCOPE_REVIEW_REQUIRED'&&!$foreign['requested']&&count($calls)===$before,'Foreign SELL reached transport.');
            // Existing opening base must not be sold as an ACTS acquired position.
            $opening=['BTC'=>'0.10000000','USDT'=>'100.00000000'];$sha=acts_demo_wallet_owner_hash($owner,$provider,$digest,0,$opening);
            mysqli_execute_query($db,'UPDATE app_demo_wallet_baseline SET balances=?,evidence_sha256=? WHERE id=?',[json_encode($opening),$sha,$baseline['id']]);
            $r=acts_demo_gateway($db,$admin,$provider,'submit',array_replace($sellIntent,['quantity'=>'0.001']),$fixture);
            demo_expect($r['state']==='INSUFFICIENT_TRACKED_DEMO_BASE'&&!$r['requested']&&count($calls)===$before,'Opening holdings included in SELL quantity.');
            mysqli_execute_query($db,'UPDATE app_demo_wallet_baseline SET balances=?,evidence_sha256=? WHERE id=?',[$baseline['balances'],$baseline['evidence_sha256'],$baseline['id']]);
            $r=acts_demo_gateway($db,$admin,$provider,'submit',array_replace($sellIntent,['symbol'=>'ETHUSDT']),$fixture);
            demo_expect($r['state']==='INSUFFICIENT_TRACKED_DEMO_BASE'&&!$r['requested']&&count($calls)===$before,'Unrelated pair SELL permitted.');
            $walletMode='mismatch';$r=acts_demo_gateway($db,$admin,$provider,'submit',$sellIntent,$fixture);
            demo_expect($r['state']==='BALANCE_MISMATCH_REVIEW_REQUIRED'&&!$r['submit_attempted'],'Unmatched account SELL admitted.');
            $walletMode='locked';$r=acts_demo_gateway($db,$admin,$provider,'submit',$sellIntent,$fixture);
            demo_expect($r['state']==='ACCOUNT_SNAPSHOT_REVIEW_REQUIRED'&&!$r['submit_attempted'],'Encumbered account SELL admitted.');
            $walletMode='normal';$sellCalls=[];$phase='before';
            $sellTransport=static function(string $p,string $action,array $i,array $k)use(&$sellCalls,&$phase,$walletFixture):array{
                $sellCalls[]=$action;
                demo_expect(in_array($action,['account','submit','status','cancel','fills'],true),'SELL called unrelated BUY-only source.');
                if($action==='account'){
                    if($phase==='before'){return $walletFixture($p,$action,$i,$k);}
                    $coins=[];foreach(['USDT'=>'74.39','BTC'=>'0.000598'] as $asset=>$v){
                        $coins[]=$p==='binance_testnet'?['asset'=>$asset,'free'=>$v,'locked'=>'0']:
                            ['coin'=>$asset,'walletBalance'=>$v,'equity'=>$v,'locked'=>'0','spotBorrow'=>'0','borrowAmount'=>'0','accruedInterest'=>'0','totalOrderIM'=>'0',
                                'totalPositionIM'=>'0','totalPositionMM'=>'0','unrealisedPnl'=>'0','bonus'=>'0','spotHedgingQty'=>'0'];
                    }
                    $d=$p==='binance_testnet'?['accountType'=>'SPOT','canTrade'=>true,'balances'=>$coins]:['retCode'=>0,'result'=>['list'=>[['accountType'=>'UNIFIED','coin'=>$coins]]]];
                }elseif($action==='submit'){
                    $d=$p==='binance_testnet'?['symbol'=>$i['symbol'],'orderId'=>456,'clientOrderId'=>$i['client_id']]:
                        ['retCode'=>0,'result'=>['orderId'=>'bybit-demo-456','orderLinkId'=>$i['client_id']]];
                }elseif($action==='status'){
                    $d=$p==='binance_testnet'?['symbol'=>$i['symbol'],'orderId'=>456,'clientOrderId'=>$i['client_id'],'origQty'=>$i['quantity'],'price'=>$i['limit_price'],
                        'executedQty'=>$i['quantity'],'type'=>'LIMIT','side'=>'SELL','status'=>'FILLED']:
                        ['retCode'=>0,'result'=>['category'=>'spot','list'=>[['symbol'=>$i['symbol'],'orderId'=>'bybit-demo-456','orderLinkId'=>$i['client_id'],
                            'qty'=>$i['quantity'],'price'=>$i['limit_price'],'cumExecQty'=>$i['quantity'],'orderType'=>'Limit','side'=>'Sell','orderStatus'=>'Filled']]]];
                }elseif($action==='fills'){
                    $d=$p==='binance_testnet'?[['symbol'=>$i['symbol'],'orderId'=>456,'id'=>3,'qty'=>'0.0004','price'=>'60000','quoteQty'=>'24','commission'=>'0.000001','commissionAsset'=>'BTC','isBuyer'=>false]]:
                        ['retCode'=>0,'result'=>['category'=>'spot','nextPageCursor'=>'','list'=>[['symbol'=>$i['symbol'],'orderId'=>$i['exchange_id'],'orderLinkId'=>$i['client_id'],'side'=>'Sell',
                            'orderType'=>'Limit','execType'=>'Trade','execId'=>'3','execQty'=>'0.0004','execPrice'=>'60000','execValue'=>'24','execFee'=>'0.000001','feeCurrency'=>'BTC']]]];
                }else{$d=['retCode'=>0];}
                return ['status'=>200,'body'=>json_encode($d,JSON_THROW_ON_ERROR)];
            };
            demo_expect((int)RiskControl($db,'paper_entries')['status']===0,'Fixture SELL should be entry-paused.');
            putenv('ACTS_ENABLE_DEMO_ORDERS=0');
            demo_expect(acts_demo_gateway($db,$admin,$provider,'submit',$sellIntent,$sellTransport)['state']==='DEMO_STOPPED'&&$sellCalls===[],'Global OFF bypassed.');
            putenv('ACTS_ENABLE_DEMO_ORDERS=1');
            $r=acts_demo_gateway($db,$admin,$provider,'submit',$sellIntent,$sellTransport);
            demo_expect($r['state']==='ACKNOWLEDGED_CHECK_STATUS'&&!$r['live']&&$sellCalls===['account','submit'],'Safe SELL denied or called BUY-only sources.');
            $row=DemoExchangeOrder($db,$owner,$provider,$sellIntent['client_id']);
            $proof=['body'=>$row['sell_admission_body'],'sha'=>$row['sell_admission_sha256']];
            $data=json_decode($proof['body'],true,16,JSON_THROW_ON_ERROR);
            demo_expect($data['tracked_base_units']==='99900'&&$data['free_base_units']==='99900'&&$data['opening_sha256']===$baseline['evidence_sha256']&&
                $row['instrument_evidence_id']===null&&acts_demo_sell_receipt_current($row,$proof,$data['observed_ms'])&&
                !acts_demo_sell_receipt_current(array_replace($row,['user'=>$owner+1]),$proof,$data['observed_ms'])&&
                !acts_demo_sell_receipt_current(array_replace($row,['sell_admission_body'=>'{}']),$proof,$data['observed_ms'])&&
                !acts_demo_sell_receipt_current($row,$proof,$data['observed_ms']+15001),'SELL receipt owner/hash/time invalid.');
            putenv('ACTS_ENABLE_DEMO_ORDERS=0');
            demo_expect(acts_demo_gateway($db,$admin,$provider,'cancel',$sellIntent,$sellTransport)['state']==='CANCEL_REQUESTED_CHECK_STATUS','Paused SELL cancel blocked.');
            demo_expect(acts_demo_gateway($db,$admin,$provider,'status',$sellIntent,$sellTransport)['state']==='TERMINAL','Paused SELL status blocked.');
            putenv('ACTS_ENABLE_DEMO_ORDERS=1');
            demo_expect(acts_demo_reconcile_fills($db,$admin,$provider,$sellIntent['client_id'],$sellTransport)['state']==='FILL_EVIDENCE_MATCHED','Partial inventory SELL fill evidence failed.');
            $p=acts_demo_protection_positions($db,$admin,$provider,'BTCUSDT');
            $remaining=acts_live_sub('4961000000',acts_demo_pnl_div(acts_live_mul('4961000000','40100'),'99900'));
            demo_expect($p['state']==='PROTECTION_LOTS_VERIFIED'&&$p['open_quantity']==='0.00059800'&&
                $p['open_cost']===acts_demo_fill_decimal($remaining,8)&&count($p['lots'])===1,'Partial SELL did not preserve exact residual cost and frozen protection.');
            // Current-account readiness is derived from latest same-generation
            // capability and reconciled balances, not historical other keys.
            $phase='after';
            $planId=(int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT id FROM app_demo_auto_plan WHERE user=? AND provider=? AND symbol=?',[$owner,$provider,'BTCUSDT']))[0];
            demo_expect(acts_demo_auto_control($db,$admin,'on',[],$planId,'ENABLE DEMO AUTO'),'Current-account fixture plan ON failed.');
            $accountFixtureCalls=[];
            $accountProofFixture=static function(string $p,string $action,array $i,array $k)use(&$accountFixtureCalls,$sellTransport):array{
                $accountFixtureCalls[]=$action;
                return match($action){
                    'account'=>$sellTransport($p,$action,$i,$k),
                    'instrument'=>demo_instrument_fixture($p,$i['symbol'],'good'),
                    'fee'=>demo_fee_fixture($p,$i['symbol']),
                    'price_band'=>demo_price_band_fixture($p,$i['symbol']),
                    'exit_book'=>demo_exit_book_fixture($p,$i['symbol']),
                    default=>throw new RuntimeException('Non-read account proof action.'),
                };
            };
            $priorAuto=getenv('ACTS_ENABLE_DEMO_AUTOMATION');
            putenv('ACTS_ENABLE_DEMO_ORDERS=0');putenv('ACTS_ENABLE_DEMO_AUTOMATION=0');
            try{
                $cap=acts_demo_capability_probe($db,$admin,$planId,'CHECK READ-ONLY DEMO CAPABILITIES',$accountProofFixture);
                demo_expect($cap['state']==='READ_ONLY_CAPABILITIES_OBSERVED'&&$cap['read_requests']===5,'Current account receipt fixture failed: '.$cap['state']);
                putenv('ACTS_API_MASTER_KEY');
                try{
                    $ev=acts_live_demo_account_evidence($db,$admin,$provider,[['id'=>$planId]]);
                    demo_expect($ev!==null&&$ev['state']==='FIXTURE_ACCOUNT_HISTORY_MATCHED_NOT_LOCAL'&&$ev['account_history_matched']&&
                        $ev['checked_orders']===2&&$ev['current_key_pnl_records_match']&&$ev['current_key_disposal_present']&&
                        !$ev['actual_local_receipt_matched']&&!$ev['current_revision_order_provenance_verified']&&
                        !$ev['actual_current_remote_balance_verified']&&!$ev['execution_allowed']&&!$ev['live']&&$ev['external_requests']===0&&
                        $ev['groups'][0]['open_quantity']==='0.00059800'&&$ev['groups'][0]['disposed_quantity']==='0.00040100',
                        'Current-account scoped P&L evidence failed: '.json_encode($ev));
                    demo_expect($ev['order_creation_scope_counts']===['CURRENT_FIXTURE_ONLY'=>1,'EARLIER_PROFILE_GENERATION'=>1],
                        'Current revision account evidence misclassified previous generation BUY/same-generation SELL: '.json_encode($ev['order_creation_scope_counts']));
                    // Tamper only creation receipt; historical economic fills remain valid,
                    // but current-generation readiness must display integrity review.
                    $sellRow=DemoExchangeOrder($db,$owner,$provider,$sellIntent['client_id']);
                    $receipt=acts_demo_order_creation_scope_verify($sellRow);
                    demo_expect($receipt!==null&&$receipt['mode']==='TEST_FIXTURE_ONLY'&&$receipt['side']==='sell','Terminal SELL lost creation proof.');
                    mysqli_execute_query($db,'UPDATE app_demo_exchange_order SET creation_scope_body=? WHERE id=?',['{}',$sellRow['id']]);
                    try{
                        $bad=acts_live_demo_account_evidence($db,$admin,$provider,[['id'=>$planId]]);
                        demo_expect($bad['order_creation_scope_counts']===['EARLIER_PROFILE_GENERATION'=>1,'INTEGRITY_REVIEW_REQUIRED'=>1]&&
                            !$bad['current_revision_order_provenance_verified']&&$bad['current_key_pnl_records_match'],'Tampered scope falsely accepted or changed economic history.');
                    }finally{mysqli_execute_query($db,'UPDATE app_demo_exchange_order SET creation_scope_body=? WHERE id=?',[$sellRow['creation_scope_body'],$sellRow['id']]);}
                    $encoded=json_encode($ev,JSON_THROW_ON_ERROR);
                    demo_expect(!str_contains($encoded,$credentials['key'])&&!str_contains($encoded,$credentials['secret'])&&
                        !str_contains($encoded,'key_digest')&&!str_contains($encoded,'profile_seal_sha256')&&
                        acts_live_demo_account_evidence($db,$user,$provider,[['id'=>$planId]])===null&&
                        acts_live_demo_account_evidence($db,$otherAdmin,$provider,[['id'=>$planId]])['state']==='CURRENT_ENABLED_PLAN_REQUIRED',
                        'Current-account report leaked metadata/foreign data.');
                    $latest=DemoCapabilityReceipt($db,$owner,$provider,'BTCUSDT');
                    mysqli_execute_query($db,'UPDATE app_demo_capability_receipt SET evidence_body=? WHERE id=?',['{}',$latest['id']]);
                    try{demo_expect(acts_live_demo_account_evidence($db,$admin,$provider,[['id'=>$planId]])['state']==='CAPABILITY_INTEGRITY_REVIEW_REQUIRED','Tampered latest receipt fell back.');}
                    finally{mysqli_execute_query($db,'UPDATE app_demo_capability_receipt SET evidence_body=? WHERE id=?',[$latest['evidence_body'],$latest['id']]);}
                    // Other key records cannot contribute to scoped disposal.
                    mysqli_query($db,'SAVEPOINT account_other_key');
                    try{
                        $old=array_replace($intent,['client_id'=>'acts-demo-'.str_repeat('8',24)]);
                        demo_expect(DemoExchangeOrderNew($db,$owner,$provider,str_repeat('f',64),$old),'Other key history fixture failed.');
                        $oldRow=DemoExchangeOrder($db,$owner,$provider,$old['client_id']);
                        demo_expect(acts_demo_order_creation_scope_classify($oldRow,['id'=>1,'profile_revision'=>1,'seal'=>''], '', 'TEST_FIXTURE_ONLY')==='LEGACY_UNATTESTED',
                            'Legacy unrelated record retrofitted.');
                        demo_expect(DemoExchangeOrderUpdate($db,$oldRow,['state'=>'TERMINAL','exchange_id'=>'old','exchange_state'=>'CANCELED','filled_quantity'=>'0']),'Other key terminal fixture failed.');
                        demo_expect(acts_live_demo_account_evidence($db,$admin,$provider,[['id'=>$planId]])===$ev,'Foreign key altered current account evidence.');
                    }finally{mysqli_query($db,'ROLLBACK TO SAVEPOINT account_other_key');}
                    demo_expect($accountFixtureCalls===['account','instrument','fee','price_band','exit_book'],'Read-only report accessed remote transport.');
                }finally{putenv('ACTS_API_MASTER_KEY='.str_repeat('12',32));}
            }finally{
                putenv('ACTS_ENABLE_DEMO_ORDERS=1');
                if($priorAuto===false){putenv('ACTS_ENABLE_DEMO_AUTOMATION');}else{putenv('ACTS_ENABLE_DEMO_AUTOMATION='.$priorAuto);}
            }
            $phase='after';$next=array_replace($sellIntent,['client_id'=>'acts-demo-'.str_repeat('7',24),'quantity'=>'0.000599']);
            $before=count($sellCalls);$r=acts_demo_gateway($db,$admin,$provider,'submit',$next,$sellTransport);
            demo_expect($r['state']==='INSUFFICIENT_TRACKED_DEMO_BASE'&&!$r['requested']&&count($sellCalls)===$before,'SELL failed to subtract previous quantity and base fee.');
            $next['quantity']='0.000598';
            $r=acts_demo_gateway($db,$admin,$provider,'submit',$next,$sellTransport);
            demo_expect($r['state']==='ACKNOWLEDGED_CHECK_STATUS'&&count($sellCalls)===$before+2,'Remaining exact reconciled base denied.');
            demo_expect(acts_live_demo_account_evidence($db,$admin,$provider,[['id'=>$planId]])['state']==='CURRENT_ACCOUNT_HISTORY_CHANGED',
                'Open/new order after receipt retained readiness.');
            demo_expect(acts_api_profile_change($db,$admin,$provider,'disable')&&acts_api_profile_change($db,$admin,$provider,'enable')&&
                acts_live_demo_account_evidence($db,$admin,$provider,[['id'=>$planId]])['state']==='CURRENT_PROFILE_RECEIPT_REQUIRED',
                'Same-key revision change retained current receipt.');
        }finally{putenv('ACTS_ENABLE_DEMO_ORDERS=1');mysqli_rollback($db);}
    }
    echo "PASS: immutable future journal mode/profile/owner/baseline intent proof, timeout/status/fill persistence, old generation and legacy/tamper classifications, fixture never local.\n";
    echo "PASS: locked live current-account scope, exact receipt/baseline/history, fee-adjusted disposal, foreign/other-key exclusion, tamper/open-order/rotation refusal; fixture never actual.\n";
    echo "PASS: owner/key matched SELL inventory excludes opening/unrelated holdings, subtracts quantity and base fees, pause-safe status/cancel, receipt binding, global OFF and exact base limit.\n";
    // Synthetic backlog is transaction-isolated; no real API or persistent test rows.
    mysqli_begin_transaction($db);
    try {
        $owner=$admin['acts_user_id'];$digest=hash('sha256','binance_testnet:'.$credentials['key']);
        foreach(range(1,13) as $i){
            $intent=array_replace($bin,['client_id'=>'acts-demo-'.str_pad(dechex(100+$i),24,'0',STR_PAD_LEFT)]);
            $who=$i===13?$user['acts_user_id']:$owner;
            $key=$i===12?str_repeat('f',64):$digest;
            demo_expect(DemoExchangeOrderNew($db,$who,'binance_testnet',$key,$intent),'Could not create queue fixture.');
            $row=DemoExchangeOrder($db,$who,'binance_testnet',$intent['client_id']);
            demo_expect(DemoExchangeOrderUpdate($db,$row,['state'=>'TERMINAL','exchange_id'=>'123','exchange_state'=>'FILLED','filled_quantity'=>'0.001']),'Queue terminal fixture failed.');
        }
        $mode='normal';$before=$fillCalls;
        $q=acts_demo_reconciliation_queue($db,$admin,'binance_testnet',$fillFixture);
        demo_expect($q['state']==='REVIEW_REQUIRED'&&$q['attempted']===10&&$q['matched']===10&&$q['other_credential_pending']===1&&
            $q['remaining']['pending']===2&&$fillCalls===$before+10,'Queue cap or credential isolation failed.');
        $q=acts_demo_reconciliation_queue($db,$admin,'binance_testnet',$fillFixture);
        demo_expect($q['attempted']===1&&$q['matched']===1&&$q['remaining']['pending']===1&&$q['other_credential_pending']===1,'Queue lost older credential work.');
        $before=$fillCalls;$q=acts_demo_reconciliation_queue($db,$admin,'binance_testnet',$fillFixture);
        demo_expect($q['attempted']===0&&$q['state']==='REVIEW_REQUIRED'&&$fillCalls===$before,'Queue called exchange for wrong credential.');
    } finally {mysqli_rollback($db);}
    // Independent new protective claim after complete terminal no-fill
    // manual order history. Existing reserved/abandoned claims never reset.
    foreach(['binance_testnet'=>$bin,'bybit_demo'=>$byb] as $provider=>$intent){
        $owner=$admin['acts_user_id'];$digest=hash('sha256',$provider.':'.$credentials['key']);$walletMode='normal';
        $phase='new';$submitCount=0;$protectiveCalls=[];
        $transport=static function(string $p,string $action,array $i,array $k)use(&$phase,&$submitCount,&$protectiveCalls,$walletFixture,$exitFixture):array{
            $protectiveCalls[]=$action;
            if(in_array($action,['account','instrument','fee','price_band','exit_book'],true)){return $exitFixture($p,$action,$i,$k);}
            $client=$i['client_id'];$symbol=$i['symbol'];
            $id=$phase==='new'?'789':'987';
            if($action==='submit'){
                $submitCount++;
                if($phase==='timeout'){return ['status'=>0,'body'=>''];}
                $d=$p==='binance_testnet'?['symbol'=>$symbol,'orderId'=>$id,'clientOrderId'=>$client]:
                    ['retCode'=>0,'result'=>['orderId'=>$id,'orderLinkId'=>$client]];
            }elseif($action==='status'){
                if($phase==='status_unknown'){return ['status'=>0,'body'=>''];}
                $done=$phase==='new'?'0':'0.0001';
                $state=$phase==='partial'?'PARTIALLY_FILLED':'CANCELED';
                $d=$p==='binance_testnet'?['symbol'=>$symbol,'orderId'=>$id,'clientOrderId'=>$client,'origQty'=>$i['quantity'],'price'=>$i['limit_price'],
                    'executedQty'=>$done,'type'=>'LIMIT','side'=>'SELL','status'=>$state]:
                    ['retCode'=>0,'result'=>['category'=>'spot','list'=>[['symbol'=>$symbol,'orderId'=>$id,'orderLinkId'=>$client,'qty'=>$i['quantity'],
                    'price'=>$i['limit_price'],'cumExecQty'=>$done,'orderType'=>'Limit','side'=>'Sell','orderStatus'=>$phase==='partial'?'PartiallyFilled':($phase==='new'?'Cancelled':'PartiallyFilledCanceled')]]]];
            }elseif($action==='cancel'){$d=['retCode'=>0];}
            elseif($action==='fills'){
                $q='0.0001';$price=$i['limit_price'];$value=acts_demo_fill_decimal(acts_demo_pnl_div(acts_live_mul(acts_demo_fill_units($q),acts_demo_fill_units($price)),'100000000'),8);
                $fills=$phase==='new'?[]:($p==='binance_testnet'?[['symbol'=>$symbol,'orderId'=>$id,'id'=>'9871','qty'=>$q,'price'=>$price,
                    'quoteQty'=>$value,'commission'=>'0.001','commissionAsset'=>'USDT','isBuyer'=>false]]:
                    [['symbol'=>$symbol,'orderId'=>$id,'orderLinkId'=>$client,'side'=>'Sell','orderType'=>'Limit','execType'=>'Trade','execId'=>'9871',
                    'execQty'=>$q,'execPrice'=>$price,'execValue'=>$value,'execFee'=>'0.001','feeCurrency'=>'USDT']]);
                $d=$p==='binance_testnet'?$fills:['retCode'=>0,'result'=>['category'=>'spot','nextPageCursor'=>'','list'=>$fills]];
            }else{throw new RuntimeException('Unexpected fixture transport action');}
            return ['status'=>200,'body'=>json_encode($d,JSON_THROW_ON_ERROR)];
        };
        $manualNew=array_replace($intent,['client_id'=>'acts-demo-'.str_repeat('9',24),'side'=>'sell','quantity'=>'0.0001','limit_price'=>'60000']);
        demo_expect(acts_demo_gateway($db,$admin,$provider,'submit',$manualNew,$transport)['state']==='ACKNOWLEDGED_CHECK_STATUS'&&
            acts_demo_gateway($db,$admin,$provider,'status',$manualNew,$transport)['state']==='TERMINAL'&&
            acts_demo_reconcile_fills($db,$admin,$provider,$manualNew['client_id'],$transport)['state']==='FILL_EVIDENCE_MATCHED',
            'Fixture new terminal history prerequisite failed.');
        demo_expect(acts_demo_protection_control($db,$admin,$provider,'BTCUSDT','on','ENABLE DEMO PROTECTION RESERVATIONS')['state']==='RESERVATIONS_ON'&&
            acts_demo_execution_control($db,$admin,$provider,'BTCUSDT','on','ENABLE DEMO PROTECTION EXECUTION PREPARATION')['state']==='EXECUTION_PREPARATION_ON',
            'Fresh protective fixture controls failed.');
        $trailFlow=$provider==='binance_testnet';
        usleep(3000);$exitMode=$trailFlow?'hold':'sl';$obs=acts_demo_exit_observe($db,$admin,$provider,'BTCUSDT',$exitFixture);
        if($trailFlow){
            demo_expect(acts_demo_protection_reserve($db,$admin,$provider,'BTCUSDT',$obs['observation_id'],true)['state']==='TRAILING_TRIGGER_REVIEW_REQUIRED'&&
                acts_demo_protection_reserve($db,$admin,$provider,'BTCUSDT',$obs['observation_id'])['state']==='NO_PROTECTIVE_TRIGGER',
                'Unrecorded trailing observation or implicit trailing reserve allowed.');
            $t=acts_demo_trailing_record($db,$admin,$provider,'BTCUSDT',$obs['observation_id']);
            demo_expect($t['state']==='TRAILING_THRESHOLD','Current trailing sample failed.');
            $older=$obs['observation_id'];$buy=$t['buy_order_id'];
            usleep(3000);$obs=acts_demo_exit_observe($db,$admin,$provider,'BTCUSDT',$exitFixture);
            $t=acts_demo_trailing_record($db,$admin,$provider,'BTCUSDT',$obs['observation_id']);
            demo_expect($t['state']==='TRAILING_THRESHOLD'&&acts_demo_protection_reserve($db,$admin,$provider,'BTCUSDT',$older,true)['state']==='TRAILING_TRIGGER_REVIEW_REQUIRED',
                'Non-head trailing source allowed reservation.');
            $hd=DemoTrailingHead($db,$buy);
            mysqli_execute_query($db,'UPDATE app_demo_trailing_head SET sample_count=sample_count+1 WHERE id=?',[$hd['id']]);
            demo_expect(acts_demo_protection_reserve($db,$admin,$provider,'BTCUSDT',$obs['observation_id'],true)['state']==='TRAILING_TRIGGER_REVIEW_REQUIRED','Tampered head admitted trailing reservation.');
            mysqli_execute_query($db,'UPDATE app_demo_trailing_head SET sample_count=? WHERE id=?',[$hd['sample_count'],$hd['id']]);
        }
        $res=acts_demo_protection_reserve($db,$admin,$provider,'BTCUSDT',$obs['observation_id'],true);
        demo_expect($res['state']==='RESERVED_NOT_AUTHORIZED','New history claim denied: '.$res['state']);
        $rbody=acts_demo_protection_reservation_read($db,$owner,$provider,'BTCUSDT',$res['reservation_id'])['body'];
        demo_expect($rbody['trigger']===($trailFlow?'TRAILING_THRESHOLD':'STOP_LOSS_THRESHOLD')&&
            $rbody['version']===($trailFlow?'demo_protection_reservation_v2':'demo_protection_reservation_v1'),'Trailing or fixed SL priority receipt wrong.');
        if($trailFlow){
            $exitMode='sl';usleep(3000);$otherTrigger=acts_demo_exit_observe($db,$admin,$provider,'BTCUSDT',$exitFixture);
            demo_expect(acts_demo_protection_reserve($db,$admin,$provider,'BTCUSDT',$otherTrigger['observation_id'],true)['state']==='ALREADY_RESERVED_REVIEW_REQUIRED',
                'Fixed SL created second claim after trailing reservation.');
            $exitMode='hold';
        }
        usleep(3000);$obs=acts_demo_exit_observe($db,$admin,$provider,'BTCUSDT',$exitFixture);
        $rid=$res['reservation_id'];
        if($trailFlow){
            demo_expect(acts_demo_protection_consume($db,$admin,$provider,'BTCUSDT',$rid,$obs['observation_id'])['state']==='TRAILING_TRIGGER_OR_PEAK_CHANGED_REVIEW_REQUIRED',
                'Unrecorded trailing consume allowed.');
            $t=acts_demo_trailing_record($db,$admin,$provider,'BTCUSDT',$obs['observation_id']);
            demo_expect($t['state']==='TRAILING_THRESHOLD','Fresh trailing consume sample failed.');
        }
        $prep=acts_demo_protection_consume($db,$admin,$provider,'BTCUSDT',$rid,$obs['observation_id']);
        demo_expect($prep['state']==='CONSUMED_NOT_SUBMITTED','Fresh fixture prep failed: '.$prep['state']);
        $prepared=DemoProtectionConsumption($db,$owner,$rid);
        $cbody=json_decode($prepared['evidence_body'],true,32,JSON_THROW_ON_ERROR);
        demo_expect($cbody['version']===($trailFlow?'demo_protection_consumption_v2':'demo_protection_consumption_v1')&&
            ($trailFlow?acts_demo_trailing_binding_continues($rbody['trailing'],$cbody['trailing']):!isset($cbody['trailing'])),
            'Consumed immutable trailing evidence or fixed compatibility failed.');
        $auth='EXECUTE ONE PROTECTIVE SELL FIXTURE';$before=count($protectiveCalls);
        demo_expect(acts_demo_protection_fixture_execute($db,$admin,$provider,'BTCUSDT',$rid,'',$transport)['state']==='FIXTURE_CONFIRMATION_REQUIRED'&&
            acts_demo_protection_fixture_execute($db,$otherAdmin,$provider,'BTCUSDT',$rid,$auth,$transport)['state']==='RESERVATION_REVIEW_REQUIRED'&&
            count($protectiveCalls)===$before,'Preparation alone or foreign owner authorized fixture execution.');
        putenv('ACTS_ENABLE_DEMO_ORDERS=0');
        demo_expect(acts_demo_protection_fixture_execute($db,$admin,$provider,'BTCUSDT',$rid,$auth,$transport)['state']==='DEMO_STOPPED'&&count($protectiveCalls)===$before,'Global OFF bypassed.');
        putenv('ACTS_ENABLE_DEMO_ORDERS=1');putenv('ACTS_DB_NAME=acts_nonfixture');
        try{demo_expect(acts_demo_protection_fixture_execute($db,$admin,$provider,'BTCUSDT',$rid,$auth,$transport)['state']==='FIXTURE_ONLY_DISABLED'&&count($protectiveCalls)===$before,'Nonfixture DB permitted execution.');}
        finally{putenv('ACTS_DB_NAME=acts_test');}
        $exitMode=$trailFlow?'sl':'hold';usleep(3000);
        demo_expect(acts_demo_protection_fixture_execute($db,$admin,$provider,'BTCUSDT',$rid,$auth,$transport)['state']==='FRESH_TRIGGER_OR_CANDIDATE_CHANGED'&&
            DemoExchangeOrder($db,$owner,$provider,$res['client_id'])===null,'Changed trigger created fixture journal.');
        $exitMode=$trailFlow?'hold':'sl';$phase=$provider==='binance_testnet'?'timeout':'ack';
        if($trailFlow){
            $hd=DemoTrailingHead($db,$buy);
            mysqli_execute_query($db,'UPDATE app_demo_trailing_head SET sample_count=sample_count+1 WHERE id=?',[$hd['id']]);
            usleep(3000);$before=$submitCount;
            $blocked=acts_demo_protection_fixture_execute($db,$admin,$provider,'BTCUSDT',$rid,$auth,$transport);
            demo_expect($blocked['state']==='FRESH_TRAILING_TRIGGER_REVIEW_REQUIRED'&&$submitCount===$before&&
                DemoExchangeOrder($db,$owner,$provider,$res['client_id'])===null,'Tampered head permitted fixture journal: '.$blocked['state']);
            mysqli_execute_query($db,'UPDATE app_demo_trailing_head SET sample_count=? WHERE id=?',[$hd['sample_count'],$hd['id']]);
            demo_expect(DemoTrailingHead($db,$buy)===$hd,'Denied fixture path committed a sample/head.');
        }

        $grant='SCHEDULE ONE PROTECTIVE SELL FIXTURE';$before=count($protectiveCalls);
        demo_expect(acts_demo_fixture_scheduler_tick($db,$admin,$transport)['jobs']===[]&&
            acts_demo_fixture_schedule($db,$admin,$provider,'BTCUSDT',$rid,0,1,1,'')['state']==='CONFIRMATION_REQUIRED'&&
            acts_demo_fixture_schedule($db,$otherAdmin,$provider,'BTCUSDT',$rid,0,1,1,$grant)['state']==='CONSUMPTION_REVIEW_REQUIRED'&&
            count($protectiveCalls)===$before,'Default OFF or foreign schedule bypassed.');
        // Simulate a crash after durable START but before journal. This
        // recovery test remains transaction-isolated and executes NO submit.
        mysqli_begin_transaction($db);
        try{
            $crash=acts_demo_fixture_schedule($db,$admin,$provider,'BTCUSDT',$rid,0,1,1,$grant);
            $cj=DemoFixtureJob($db,$owner,$crash['job_id']);$cc=acts_demo_fixture_job_chain($db,$cj);
            demo_expect(acts_demo_fixture_job_append($db,$cj,$cc,'SUBMIT_STARTED'),'Crash marker failed.');
            usleep(1100000);
            demo_expect(acts_demo_fixture_scheduler_one($db,$admin,(int)$cj['id'],$transport)['state']==='REVIEW_NO_JOURNAL'&&
                DemoExchangeOrder($db,$owner,$provider,$res['client_id'])===null&&count($protectiveCalls)===$before,
                'Crash before journal retried fixture submit.');
        }finally{mysqli_rollback($db);}
        $queued=acts_demo_fixture_schedule($db,$admin,$provider,'BTCUSDT',$rid,1,1,1,$grant);
        demo_expect($queued['state']==='QUEUED','Queue failed: '.$queued['state']);
        $job=$queued['job_id'];$jobRow=DemoFixtureJob($db,$owner,$job);
        demo_expect(acts_demo_fixture_schedule($db,$admin,$provider,'BTCUSDT',$rid,1,1,1,$grant)['state']==='ALREADY_SCHEDULED_OR_JOURNALED'&&
            acts_demo_fixture_scheduler_one($db,$otherAdmin,$job,$transport)['state']==='JOB_NOT_FOUND'&&
            acts_demo_fixture_scheduler_one($db,$admin,$job,$transport)['state']==='NOT_DUE','Duplicate/foreign/early job execution.');
        mysqli_execute_query($db,'UPDATE app_demo_fixture_job SET evidence_body=? WHERE id=?',['{}',$job]);
        demo_expect(acts_demo_fixture_scheduler_one($db,$admin,$job,$transport)['state']==='JOB_EVIDENCE_REVIEW_REQUIRED','Tampered job ran.');
        mysqli_execute_query($db,'UPDATE app_demo_fixture_job SET evidence_body=? WHERE id=?',[$jobRow['evidence_body'],$job]);
        usleep(1100000);
        $lock='acts_demo_'.substr(hash('sha256','acts_test:'.$provider),0,40);
        demo_expect((int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT GET_LOCK(?,0)',[$lock]))[0]===1,'Test provider lock failed.');
        $otherDb=acts_app_db();
        try{demo_expect(acts_demo_fixture_scheduler_one($otherDb,$admin,$job,$transport)['state']==='BUSY','Concurrent tick bypassed lock.');}
        finally{mysqli_close($otherDb);mysqli_execute_query($db,'SELECT RELEASE_LOCK(?)',[$lock]);}
        $before=$submitCount;$tick=acts_demo_fixture_scheduler_tick($db,$admin,$transport);$result=$tick['jobs'][0];
        demo_expect($result['state']===($phase==='timeout'?'REVIEW_REQUIRED':'ACKNOWLEDGED_CHECK_STATUS')&&!$result['live']&&
            $submitCount===$before+1&&$result['job_id']===$job,'Scheduled fixture submission failed: '.$result['state']);
        $order=DemoExchangeOrder($db,$owner,$provider,$res['client_id']);$cons=DemoProtectionConsumption($db,$owner,$rid);
        $link=DemoProtectionFixtureSubmit($db,$owner,(int)$cons['id']);
        demo_expect($order!==null&&$order['state']===($phase==='timeout'?'UNKNOWN':'ACKNOWLEDGED')&&$link!==null&&(int)$link['order_id']===(int)$order['id']&&
            hash('sha256',$link['evidence_body'])===$link['evidence_sha256']&&!DemoProtectionFixtureSubmitUpdate($db,(int)$link['id'],[])&&!DemoProtectionFixtureSubmitStat($db,(int)$link['id'],0),
            'Durable fixture journal or immutable link missing.');
        $creation=acts_demo_order_creation_scope_verify($order);
        demo_expect($creation!==null&&$creation['mode']==='TEST_FIXTURE_ONLY'&&$creation['origin']==='PROTECTIVE_FIXTURE'&&
            !$creation['execution_authority'],'Protective fixture journal lost provenance.');
        $fbody=json_decode($link['evidence_body'],true,32,JSON_THROW_ON_ERROR);
        demo_expect($fbody['version']===($trailFlow?'demo_protection_fixture_submit_v2':'demo_protection_fixture_submit_v1')&&
            ($trailFlow?acts_demo_trailing_binding_continues($cbody['trailing'],$fbody['trailing']):!isset($fbody['trailing'])),
            'Fixture durable fresh trailing sample binding missing.');
        $before=count($protectiveCalls);
        demo_expect(acts_demo_protection_fixture_execute($db,$admin,$provider,'BTCUSDT',$rid,$auth,$transport)['state']==='JOURNAL_EXISTS_STATUS_ONLY'&&
            acts_demo_gateway($db,$admin,$provider,'submit',$order,$transport)['state']==='DUPLICATE_CLIENT_ID'&&count($protectiveCalls)===$before,
            'Unknown/ack fixture order resubmitted.');
        // Copied fixture journal cannot access local HTTP transport.
        putenv('ACTS_ENV=local');
        try{demo_expect(!acts_demo_fixture_journal_transport_allowed($db,$order,null),'Fixture row not isolated from local transport.');}
        finally{putenv('ACTS_ENV=test');}
        putenv('ACTS_ENABLE_DEMO_ORDERS=0');
        $phase='status_unknown';usleep(1100000);$before=count($protectiveCalls);
        $unknown=acts_demo_fixture_scheduler_one($db,$admin,$job,$transport);
        demo_expect($unknown['state']==='REVIEW_REQUIRED'&&array_slice($protectiveCalls,$before)===['status'],'Unknown recovery did not remain status-only.');
        $phase='partial';usleep(1100000);$before=count($protectiveCalls);
        $partial=acts_demo_fixture_scheduler_one($db,$admin,$job,$transport);
        demo_expect($partial['state']==='CANCEL_REQUESTED_CHECK_STATUS'&&array_slice($protectiveCalls,$before)===['status','cancel']&&
            acts_demo_fill_units(DemoExchangeOrder($db,$owner,$provider,$res['client_id'])['filled_quantity'])===acts_demo_fill_units('0.0001'),'Partial status/cancel stopped by order OFF: '.$partial['state']);
        usleep(1100000);$before=count($protectiveCalls);
        demo_expect(acts_demo_fixture_scheduler_one($db,$admin,$job,$transport)['state']==='OPEN'&&array_slice($protectiveCalls,$before)===['status'],
            'Pending cancel was automatically repeated.');
        $phase='canceled';usleep(1100000);
        $terminal=acts_demo_fixture_scheduler_one($db,$admin,$job,$transport);
        usleep(1100000);$matched=acts_demo_fixture_scheduler_one($db,$admin,$job,$transport);
        $finalOrder=DemoExchangeOrder($db,$owner,$provider,$res['client_id']);$fill=DemoFillReconciliation($db,$owner,(int)$finalOrder['id']);
        demo_expect($terminal['state']==='TERMINAL'&&$matched['state']==='RECONCILED'&&$fill!==null&&(int)$fill['fill_count']===1&&
            $fill['filled_quantity']==='0.00010000'&&acts_demo_protection_positions($db,$admin,$provider,'BTCUSDT')['open_quantity']==='0.00089900',
            'Scheduled partial canceled fill reconciliation or oldest lot residual failed.');
        // Actual fixture partial fill has changed lot quantity and cost;
        // historical prefix replay must retain the same sampled peak.
        $expectedSamples=(int)DemoTrailingHead($db,$rbody['buy_order_id'])['sample_count']+1;
        $walletMode=$trailFlow?'partial_trailing_high':'partial_trailing';$exitMode='hold';usleep(3000);
        $tr=acts_demo_exit_observe($db,$admin,$provider,'BTCUSDT',$exitFixture);
        $t=acts_demo_trailing_record($db,$admin,$provider,'BTCUSDT',$tr['observation_id']);
        demo_expect($t['state']==='TRAILING_THRESHOLD'&&$t['sampled_peak_price']==='55000.00000000'&&$t['sample_count']===$expectedSamples&&
            !$t['execution_allowed'],'Partial FIFO disposal reset sampled peak: '.$t['state']);
        $walletMode='normal';
        $before=count($protectiveCalls);$chain=acts_demo_fixture_job_chain($db,$jobRow);
        demo_expect($chain!==null&&$chain['submit']===1&&$chain['cancel']===1&&$chain['phase']==='RECONCILED'&&
            acts_demo_fixture_scheduler_tick($db,$admin,$transport)['jobs']===[]&&
            acts_demo_fixture_scheduler_one($db,$admin,$job,$transport)['state']==='RECONCILED'&&count($protectiveCalls)===$before&&
            !DemoFixtureJobUpdate($db,$job,[])&&!DemoFixtureJobStat($db,$job,0),'Closed scheduler job retried.');
        putenv('ACTS_ENABLE_DEMO_ORDERS=1');
    }
    // Bounded monitor runs on the actual remaining partial FIFO fixture
    // position, after previous scheduled order/fill lifecycle completed.
    foreach(['binance_testnet','bybit_demo'] as $provider){
        $owner=$admin['acts_user_id'];$walletMode=$provider==='binance_testnet'?'partial_trailing_high':'partial_trailing';
        $before=count($exitCalls);$orders=count(DemoExchangeOrders($db,$owner,$provider));
        demo_expect(acts_demo_fixture_monitor_tick($db,$admin,$exitFixture)['monitors']===[]&&
            acts_demo_fixture_monitor_start($db,$admin,$provider,'BTCUSDT',1,5,3,1,0,'')['state']==='DISABLED_OR_CONFIRMATION_REQUIRED'&&
            acts_demo_fixture_monitor_start($db,$otherAdmin,$provider,'BTCUSDT',1,5,3,1,0,'MONITOR PROTECTIVE FIXTURE ONLY')['state']==='PROFILE_OR_OWNER_REVIEW_REQUIRED'&&
            count($exitCalls)===$before,'Default OFF/foreign monitor contacted fixture.');
        $plan=acts_demo_fixture_monitor_start($db,$admin,$provider,'BTCUSDT',1,5,3,1,0,'MONITOR PROTECTIVE FIXTURE ONLY');
        demo_expect($plan['state']==='MONITOR_SAVED','Monitor plan failed: '.$plan['state']);$mid=$plan['monitor_id'];
        $m=DemoFixtureMonitor($db,$owner,$mid);$mb=acts_demo_fixture_monitor_body($m,$owner);
        demo_expect(acts_demo_fixture_monitor_start($db,$admin,$provider,'BTCUSDT',1,5,3,1,0,'MONITOR PROTECTIVE FIXTURE ONLY')['state']==='MONITOR_ALREADY_ACTIVE'&&
            acts_demo_fixture_monitor_one($db,$otherAdmin,$mid,$exitFixture)['state']==='MONITOR_NOT_FOUND','Duplicate or foreign monitor.');
        $lock='acts_demo_'.substr(hash('sha256','acts_test:'.$provider),0,40);
        demo_expect((int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT GET_LOCK(?,0)',[$lock]))[0]===1,'Monitor lock failed.');
        $otherDb=acts_app_db();
        try{demo_expect(acts_demo_fixture_monitor_one($otherDb,$admin,$mid,$exitFixture)['state']==='BUSY','Concurrent monitor bypassed provider lock.');}
        finally{mysqli_close($otherDb);mysqli_execute_query($db,'SELECT RELEASE_LOCK(?)',[$lock]);}
        $exitMode='hold';usleep(3000);
        $first=acts_demo_fixture_monitor_one($db,$admin,$mid,$exitFixture);
        demo_expect($first['state']==='TRAILING_THRESHOLD'&&!$first['coverage_gap']&&!$first['closed']&&
            acts_demo_fixture_monitor_one($db,$admin,$mid,$exitFixture)['state']==='NOT_DUE','Monitor first sample or cadence failed: '.$first['state']);
        $buy=acts_demo_protection_positions($db,$admin,$provider,'BTCUSDT')['lots'][0]['buy_order_id'];
        $head=DemoTrailingHead($db,$buy);$exitMode='book_unavailable';usleep(1100000);
        $gap=acts_demo_fixture_monitor_one($db,$admin,$mid,$exitFixture);
        demo_expect($gap['state']==='BOOK_REVIEW_REQUIRED'&&$gap['coverage_gap']&&DemoTrailingHead($db,$buy)===$head,
            'Missing observation inferred a sampled peak.');
        $firstEvent=DemoFixtureMonitorEvent($db,$owner,$mid,1);
        mysqli_execute_query($db,'UPDATE app_demo_fixture_monitor_event SET evidence_body=? WHERE id=?',['{}',$firstEvent['id']]);
        demo_expect(acts_demo_fixture_monitor_one($db,$admin,$mid,$exitFixture)['state']==='MONITOR_EVIDENCE_REVIEW_REQUIRED','Tampered monitor event accepted.');
        mysqli_execute_query($db,'UPDATE app_demo_fixture_monitor_event SET evidence_body=? WHERE id=?',[$firstEvent['evidence_body'],$firstEvent['id']]);
        $exitMode='hold';usleep(1100000);
        $last=acts_demo_fixture_monitor_one($db,$admin,$mid,$exitFixture);$mc=acts_demo_fixture_monitor_chain($db,$m,$mb);
        demo_expect($last['state']==='TRAILING_THRESHOLD'&&$last['coverage_gap']&&$last['closed']&&$mc['cycles']===3&&$mc['terminal']&&
            DemoTrailingHead($db,$buy)['peak_price_units']===$head['peak_price_units']&&count(DemoExchangeOrders($db,$owner,$provider))===$orders,
            'Monitor gap continuity/finite budget or no-order guarantee failed.');
        $crash=acts_demo_fixture_monitor_start($db,$admin,$provider,'BTCUSDT',1,5,2,1,0,'MONITOR PROTECTIVE FIXTURE ONLY');
        $cm=DemoFixtureMonitor($db,$owner,$crash['monitor_id']);$cp=acts_demo_fixture_monitor_body($cm,$owner);
        $cc=acts_demo_fixture_monitor_chain($db,$cm,$cp);$before=count($exitCalls);
        demo_expect(acts_demo_fixture_monitor_append($db,$cm,$cp,$cc,'START',['due_ms'=>$cc['due_ms'],'late'=>false])&&
            acts_demo_fixture_monitor_one($db,$admin,(int)$cm['id'],$exitFixture)['state']==='INTERRUPTED_REVIEW_REQUIRED'&&count($exitCalls)===$before,
            'Interrupted monitor START was retried.');
        putenv('ACTS_ENV=local');
        try{demo_expect(acts_demo_fixture_monitor_tick($db,$admin,$exitFixture)['state']==='FIXTURE_ONLY_DISABLED'&&count($exitCalls)===$before,'Local monitor transport not isolated.');}
        finally{putenv('ACTS_ENV=test');}
        // Grant permits one fixture queue only. A gap suppresses that grant
        // for remainder of its finite plan, even with later fresh trigger.
        $grant='MONITOR AND QUEUE ONE PROTECTIVE FIXTURE';
        $latePlan=acts_demo_fixture_monitor_start($db,$admin,$provider,'BTCUSDT',1,1,1,1,0,$grant);
        demo_expect($latePlan['state']==='MONITOR_SAVED','Late sample plan setup failed.');
        $exitMode='hold';usleep(1200000);
        $late=acts_demo_fixture_monitor_one($db,$admin,$latePlan['monitor_id'],$exitFixture);
        demo_expect($late['closed']&&$late['coverage_gap']&&$late['job_id']===null,'Late cadence silently authorized queue.');
        $plan=acts_demo_fixture_monitor_start($db,$admin,$provider,'BTCUSDT',1,5,2,1,0,$grant);
        demo_expect($plan['state']==='MONITOR_SAVED','Bounded queue grant failed: '.$plan['state']);
        $mid=$plan['monitor_id'];$exitMode='book_unavailable';
        demo_expect(acts_demo_fixture_monitor_one($db,$admin,$mid,$exitFixture)['coverage_gap'],'Queue plan did not retain missing-source gap.');
        $exitMode='hold';usleep(1100000);
        $gap2=acts_demo_fixture_monitor_one($db,$admin,$mid,$exitFixture);
        demo_expect($gap2['closed']&&$gap2['coverage_gap']&&$gap2['job_id']===null&&count(DemoExchangeOrders($db,$owner,$provider))===$orders,
            'Later fresh sample silently restored gap-restricted queue authorization.');
        // A profile generation change stops plan before transport; new
        // explicit consent is required, even for identical credentials.
        $plan=acts_demo_fixture_monitor_start($db,$admin,$provider,'BTCUSDT',1,5,2,1,0,$grant);
        demo_expect($plan['state']==='MONITOR_SAVED','Rotation monitor plan failed.');
        $mid=$plan['monitor_id'];$before=count($exitCalls);
        demo_expect(acts_api_profile_change($db,$admin,$provider,'disable')&&acts_api_profile_change($db,$admin,$provider,'enable')&&
            acts_demo_fixture_monitor_one($db,$admin,$mid,$exitFixture)['state']==='PROFILE_OR_CONTROL_CHANGED'&&count($exitCalls)===$before,
            'Rotated monitor grant reused or called transport.');
        demo_expect(acts_demo_protection_control($db,$admin,$provider,'BTCUSDT','on','ENABLE DEMO PROTECTION RESERVATIONS')['state']==='RESERVATIONS_ON'&&
            acts_demo_execution_control($db,$admin,$provider,'BTCUSDT','on','ENABLE DEMO PROTECTION EXECUTION PREPARATION')['state']==='EXECUTION_PREPARATION_ON',
            'New profile generation controls failed.');
        $plan=acts_demo_fixture_monitor_start($db,$admin,$provider,'BTCUSDT',1,5,2,1,0,$grant);
        demo_expect($plan['state']==='MONITOR_SAVED','Fresh monitor grant failed.');
        $mid=$plan['monitor_id'];$exitMode='hold';usleep(3000);$queued=acts_demo_fixture_monitor_one($db,$admin,$mid,$exitFixture);
        demo_expect($queued['state']==='QUEUED'&&$queued['closed']&&$queued['job_id']!==null&&!$queued['coverage_gap']&&
            count(DemoExchangeOrders($db,$owner,$provider))===$orders,'Monitor could not create one new consumed fixture queue: '.$queued['state']);
        $j=DemoFixtureJob($db,$owner,$queued['job_id']);$mr=DemoFixtureMonitorEvent($db,$owner,$mid,2);
        $me=json_decode($mr['evidence_body'],true,32,JSON_THROW_ON_ERROR);
        demo_expect($j!==null&&$me['result']['job_sha256']===$j['evidence_sha256']&&count($me['result']['observations'])===2&&
            acts_demo_fixture_monitor_one($db,$admin,$mid,$exitFixture)['state']==='MONITOR_CLOSED'&&
            !DemoFixtureMonitorUpdate($db,$mid,[])&&!DemoFixtureMonitorEventUpdate($db,(int)$mr['id'],[]),'Monitor queue durable evidence/one-shot failure.');
        // No execution of this new queued fixture: monitor is only a
        // preparation layer; existing one-shot scheduler handles execution.
    }
    // Read-only actual evidence audit after both provider fixture monitor
    // queues, including historical and current credential generation.
    $tables=['app_demo_protection_reservation','app_demo_protection_consumption','app_demo_protection_fixture_submit','app_demo_fixture_job',
        'app_demo_fixture_job_event','app_demo_fixture_monitor','app_demo_fixture_monitor_event','app_demo_trailing_sample','app_demo_trailing_head',
        'app_demo_exit_observation','app_demo_exchange_order','app_demo_fill_reconciliation','app_api_profile'];
    $fingerprint=static function()use($db,$tables):string{
        $h=hash_init('sha256');foreach($tables as $table){
            hash_update($h,$table.json_encode(mysqli_fetch_all(mysqli_query($db,"SELECT * FROM $table ORDER BY id"),MYSQLI_ASSOC),JSON_THROW_ON_ERROR));}
        return hash_final($h);
    };
    $before=$fingerprint();$audit=acts_demo_protection_audit($db,$admin);$foreign=acts_demo_protection_audit($db,$otherAdmin);
    demo_expect($audit!==null&&$audit['external_requests']===0&&!$audit['execution_allowed']&&!$audit['actual_account_access_verified']&&!$audit['actual_protection_execution_verified']&&
        !$audit['live']&&$foreign!==null&&acts_demo_protection_audit($db,$user)===null&&$fingerprint()===$before,
        'Read-only audit altered data or falsely verified actual exchange.');
    $encoded=json_encode($audit,JSON_THROW_ON_ERROR);
    demo_expect(!str_contains($encoded,$credentials['key'])&&!str_contains($encoded,$credentials['secret'])&&!str_contains($encoded,'key_digest')&&
        !str_contains($encoded,'encrypted_credentials'),'Protective audit leaked key or raw account evidence.');
    foreach($audit['providers'] as $providerReport){
        $symbol=array_values(array_filter($providerReport['symbols'],static fn($v)=>$v['symbol']==='BTCUSDT'))[0];
        demo_expect($symbol['position']==='PROTECTION_LOTS_VERIFIED'&&$symbol['lot']['open_quantity']==='0.00089900'&&
            $symbol['trailing']['state']==='SAMPLED_PEAK_VERIFIED_NOT_CONTINUOUS'&&$symbol['trailing']['sampled_peak']==='55000.00000000'&&
            !$symbol['trailing']['continuous_coverage']&&$symbol['queue'][0]['state']==='QUEUED_FIXTURE_ONLY'&&
            $symbol['monitors'][0]['state']==='QUEUED'&&$symbol['reservations'][0]['state']==='FIXTURE_QUEUED_NOT_SUBMITTED'&&
            in_array('EARLIER_REVIEW_REQUIRED',array_column($symbol['reservations'],'generation'),true)&&
            in_array('FIXTURE_RECONCILED',array_column($symbol['queue'],'state'),true),
            'Protective audit failed actual lot/monitor/queue/generation: '.$providerReport['provider'].' '.json_encode($symbol['queue']));
    }
    foreach($foreign['providers'] as $p){demo_expect($p['symbols']===[],'Foreign admin report leaked another owner pair.');}
    $lot=acts_demo_protection_positions($db,$admin,'binance_testnet','BTCUSDT')['lots'][0];$head=DemoTrailingHead($db,$lot['buy_order_id']);
    mysqli_execute_query($db,'UPDATE app_demo_trailing_head SET sample_count=sample_count+1 WHERE id=?',[$head['id']]);
    try{
        $tampered=acts_demo_protection_audit($db,$admin);
        $s=array_values(array_filter($tampered['providers'][0]['symbols'],static fn($v)=>$v['symbol']==='BTCUSDT'))[0];
        demo_expect($s['trailing']['state']==='TRAILING_HISTORY_REVIEW_REQUIRED','Audit hid corrupt sampled head.');
    }finally{mysqli_execute_query($db,'UPDATE app_demo_trailing_head SET sample_count=? WHERE id=?',[$head['sample_count'],$head['id']]);}
    demo_expect($fingerprint()===$before,'Audit/tamper fixture did not restore exact rows.');
    // Even with master key absent, the local preflight must inspect only
    // metadata + historical receipts, never decrypt current credentials.
    putenv('ACTS_API_MASTER_KEY');$before=$fingerprint();
    try{
        $pf=acts_demo_local_preflight($db,$admin);$pfForeign=acts_demo_local_preflight($db,$otherAdmin);
        demo_expect($pf!==null&&$pf['state']==='ACTUAL_CAPABILITIES_UNVERIFIED'&&$pf['migrations']['state']==='verified'&&
            !$pf['credentials_decrypted']&&$pf['external_requests']===0&&!$pf['execution_allowed']&&!$pf['live']&&$fingerprint()===$before&&
            acts_demo_local_preflight($db,$user)===null,'Metadata preflight accessed key or mutated DB.');
        $encoded=json_encode($pf,JSON_THROW_ON_ERROR);
        demo_expect(!str_contains($encoded,$credentials['key'])&&!str_contains($encoded,$credentials['secret'])&&!str_contains($encoded,'key_digest')&&
            !str_contains($encoded,'demo-exchange.php submit'),'Preflight leaked secret/submit action.');
        foreach($pf['providers'] as $p){
            $s=array_values(array_filter($p['symbols'],static fn($v)=>$v['symbol']==='BTCUSDT'))[0];
            demo_expect($p['profile']==='SAVED_ENABLED_METADATA_ONLY'&&$p['actual_capabilities']==='UNVERIFIED'&&
                $s['instrument']['metadata']==='HISTORICAL_INTEGRITY_ONLY'&&$s['instrument']['signed_fee']==='HISTORICAL_INTEGRITY_ONLY'&&
                $s['instrument']['buy_band']==='HISTORICAL_INTEGRITY_ONLY'&&$s['instrument']['profile_binding']==='LEGACY_KEY_DIGEST_ONLY_CURRENT_PROFILE_UNATTESTED'&&
                $s['exit']['sell_band_fee_book']==='HISTORICAL_INTEGRITY_ONLY'&&$s['exit']['profile_binding']==='METADATA_REVISION_MATCH_KEY_UNATTESTED',
                'Historical capability metadata inaccurate or falsely attested: '.$p['provider'].' '.json_encode($s));
        }
        foreach($pfForeign['providers'] as $p){demo_expect($p['symbols']===[]&&$p['plans']===[]&&$p['baseline_records']===0,'Foreign preflight leaked pair/evidence.');}
        $p=mysqli_fetch_assoc(mysqli_query($db,"SELECT id,status,profile_revision FROM app_api_profile WHERE provider='binance_testnet' AND user=0"));
        $p['profile_revision']=(int)$p['profile_revision']+1;
        demo_expect(acts_demo_preflight_exit($db,$owner,'binance_testnet','BTCUSDT',$p,(int)floor(microtime(true)*1000))['profile_binding']==='EARLIER_PROFILE_REVISION',
            'Earlier profile capability treated as current.');
        $i=mysqli_fetch_assoc(mysqli_execute_query($db,"SELECT id,response_body FROM app_demo_instrument_evidence WHERE user=? AND provider='binance_testnet' AND symbol='BTCUSDT' ORDER BY id DESC LIMIT 1",[$owner]));
        mysqli_execute_query($db,'UPDATE app_demo_instrument_evidence SET response_body=? WHERE id=?',['{}',$i['id']]);
        try{demo_expect(acts_demo_preflight_instrument($db,$owner,'binance_testnet','BTCUSDT',(int)floor(microtime(true)*1000))['metadata']==='HISTORICAL_EVIDENCE_REVIEW_REQUIRED',
            'Corrupt latest source silently fell back to older receipt.');}
        finally{mysqli_execute_query($db,'UPDATE app_demo_instrument_evidence SET response_body=? WHERE id=?',[$i['response_body'],$i['id']]);}
        demo_expect($fingerprint()===$before,'Preflight changed stored evidence.');
    }finally{putenv('ACTS_API_MASTER_KEY='.str_repeat('12',32));}
    echo "PASS: no-master-key metadata preflight, historical filters/fee/band/SELL proof only, provider revision mismatch, tamper no fallback, owner isolation, no secret/request/order or DB mutation.\n";
    echo "PASS: owner-scoped read-only protective operator audit, actual FIFO lot/peak, current and earlier profile generation, monitor/queue states, tamper visibility, no key leak or DB mutation.\n";
    echo "PASS: bounded persistent fixture monitoring, dynamic cadence, explicit default OFF, owner/provider lock, missing data gap no inferred peak, gap blocks one-shot queue, profile generation stop, fresh two-observation consumed queue with no order.\n";
    echo "PASS: explicit trailing reservation, current head only, same fixed/trajectory claim, fresh consumption and atomic fixture journal with trail evidence; fixed SL priority, tampered head and changed trigger blocked.\n";
    echo "PASS: future-only frozen dynamic trailing rule, actual sampled peak rise/fall, stale/tamper/foreign/replay, checkpoint integrity, same-key rotation and partial FIFO continuity; preview only.\n";
    echo "PASS: durable fixture schedule default OFF, dynamic due/poll/cancel settings, owner/lock/replay/crash-before-journal/tamper refusal, one submit+one cancel, unknown status-only and reconciled terminal recovery.\n";
    echo "PASS: fixture-only explicit one-attempt consent, current trigger revalidation, atomic stable journal link, timeout UNKNOWN and ACK, no retry, partial status/cancel/fill reconciliation, local transport isolation.\n";
    echo "PASS: both isolated demo gateways, profiles, signatures, virtual spot order lifecycle and no retry.\n";
} finally {
    if ((int)RiskControl($db,'paper_entries')['status']===1) { RiskControlStat($db,0,$admin['acts_user_id'],1); }
    mysqli_execute_query($db,"UPDATE app_role_permission SET status=? WHERE user=0 AND role='admin' AND permission_key='admin.status.view'",[$prior]);
    mysqli_close($db);
}
