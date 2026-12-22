<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='test'||getenv('ACTS_DB_NAME')!=='acts_test') { exit(1); }
require __DIR__.'/../private/services/demo_reconciliation_queue.php';
require __DIR__.'/../private/services/demo_wallet_reconciliation.php';
function demo_expect(bool $ok,string $m): void { if (!$ok) { throw new RuntimeException($m); } }
$db=acts_app_db();
$ids=array_column(mysqli_fetch_all(mysqli_query($db,"SELECT id,email FROM app_user WHERE email IN ('a@example.invalid','c@example.invalid')"),MYSQLI_ASSOC),'id','email');
$admin=['acts_user_id'=>(int)$ids['c@example.invalid']];$user=['acts_user_id'=>(int)$ids['a@example.invalid']];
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
    foreach (['binance_testnet','bybit_demo'] as $provider) {
        demo_expect(acts_api_profile_change($db,$admin,$provider,'save',$credentials)&&acts_api_profile_change($db,$admin,$provider,'enable'),'Demo profile failed.');
    }
    $walletMode='opening';$walletCalls=0;
    $walletFixture=static function(string $provider,string $action,array $intent,array $keys)use(&$walletMode,&$walletCalls):array{
        demo_expect($action==='account','Wallet check attempted non-read request.');
        $walletCalls++;
        $balances=$walletMode==='opening'?['USDT'=>'100']:($walletMode==='mismatch'?['USDT'=>'50.38','BTC'=>'0.000999']:['USDT'=>'50.39','BTC'=>'0.000999']);
        $coins=[];
        foreach($balances as $asset=>$v){
            $coins[]=$provider==='binance_testnet'?['asset'=>$asset,'free'=>$v,'locked'=>'0']:
                ['coin'=>$asset,'walletBalance'=>$v,'equity'=>$v,'locked'=>'0','spotBorrow'=>'0','borrowAmount'=>'0','accruedInterest'=>'0',
                'totalOrderIM'=>'0','totalPositionIM'=>'0','totalPositionMM'=>'0','unrealisedPnl'=>'0','bonus'=>'0','spotHedgingQty'=>'0'];
        }
        if($walletMode==='locked'){$coins[0]['locked']='0.1';}
        $data=$provider==='binance_testnet'?['accountType'=>'SPOT','balances'=>$coins]:
            ['retCode'=>0,'result'=>['list'=>[['accountType'=>'UNIFIED','coin'=>$coins]]]];
        return ['status'=>200,'body'=>json_encode($data,JSON_THROW_ON_ERROR)];
    };
    foreach(['binance_testnet','bybit_demo'] as $provider){
        demo_expect(acts_demo_wallet_reconcile($db,$user,$provider,'baseline','CAPTURE DEMO OPENING',$walletFixture)['state']==='DISABLED_OR_DENIED'&&
            acts_demo_wallet_reconcile($db,$admin,$provider,'baseline','',$walletFixture)['state']==='CONFIRMATION_REQUIRED','Unsafe wallet baseline access.');
        $walletMode='locked';
        demo_expect(acts_demo_wallet_reconcile($db,$admin,$provider,'baseline','CAPTURE DEMO OPENING',$walletFixture)['state']==='ACCOUNT_SNAPSHOT_REVIEW_REQUIRED','Encumbered balance accepted.');
        $walletMode='opening';
        demo_expect(acts_demo_wallet_reconcile($db,$admin,$provider,'baseline','CAPTURE DEMO OPENING',$walletFixture)['state']==='OPENING_BASELINE_CAPTURED','Opening balance rejected.');
        $before=$walletCalls;
        demo_expect(acts_demo_wallet_reconcile($db,$admin,$provider,'baseline','CAPTURE DEMO OPENING',$walletFixture)['state']==='BASELINE_ALREADY_EXISTS'&&
            $walletCalls===$before,'Immutable baseline overwritten.');
        demo_expect(acts_demo_wallet_reconcile($db,$admin,$provider,'check','',$walletFixture)['state']==='MATCHED_OBSERVED_BALANCES','Opening balance did not match.');
    }
    $calls=[];$timeout=false;$current='open';
    $fixture=static function(string $provider,string $action,array $intent,array $keys)use(&$calls,&$timeout,&$current):array {
        $calls[]=[$provider,$action];
        if ($action==='account') { $data=$provider==='binance_testnet'?['canTrade'=>true,'balances'=>[]]:['retCode'=>0,'result'=>['list'=>[['accountType'=>'UNIFIED','coin'=>[]]]]]; }
        elseif ($action==='submit') {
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
    demo_expect(acts_demo_gateway($db,$admin,'binance_testnet','submit',$bin,$fixture)['state']==='ACKNOWLEDGED_CHECK_STATUS','Binance demo submit fixture failed.');
    $before=count($calls);demo_expect(acts_demo_gateway($db,$admin,'binance_testnet','submit',$bin,$fixture)['state']==='DUPLICATE_CLIENT_ID'&&count($calls)===$before,'Duplicate submission.');
    demo_expect(acts_demo_gateway($db,$admin,'binance_testnet','status',$bin,$fixture)['state']==='OPEN','Binance demo status failed.');
    $timeout=true;demo_expect(acts_demo_gateway($db,$admin,'bybit_demo','submit',$byb,$fixture)['state']==='REVIEW_REQUIRED','Timeout was assumed accepted.');
    $before=count($calls);$other=array_replace($byb,['client_id'=>'acts-demo-'.str_repeat('3',24)]);
    demo_expect(acts_demo_gateway($db,$admin,'bybit_demo','submit',$other,$fixture)['state']==='UNRESOLVED_DEMO_ORDER'&&count($calls)===$before,'Ambiguous order permitted another submit.');
    $timeout=false;demo_expect(acts_demo_gateway($db,$admin,'bybit_demo','status',$byb,$fixture)['state']==='OPEN','Bybit status recovery failed.');
    demo_expect(RiskControlStat($db,0,$admin['acts_user_id'],1)&&acts_demo_gateway($db,$admin,'bybit_demo','cancel',$byb,$fixture)['state']==='CANCEL_REQUESTED_CHECK_STATUS','Emergency stop prevented explicit demo cancellation.');
    $before=$walletCalls;demo_expect(acts_demo_wallet_reconcile($db,$admin,'binance_testnet','check','',$walletFixture)['state']==='UNRESOLVED_ORDER_REVIEW_REQUIRED'&&$walletCalls===$before,'Open demo order skipped by wallet check.');
    $current='filled';demo_expect(acts_demo_gateway($db,$admin,'bybit_demo','status',$byb,$fixture)['state']==='TERMINAL','Bybit terminal state failed.');
    demo_expect(acts_demo_gateway($db,$admin,'binance_testnet','status',$bin,$fixture)['state']==='TERMINAL','Binance terminal state failed.');
    $before=$walletCalls;demo_expect(acts_demo_wallet_reconcile($db,$admin,'binance_testnet','check','',$walletFixture)['state']==='FILL_OR_BALANCE_EVIDENCE_REVIEW_REQUIRED'&&$walletCalls===$before,'Unmatched terminal order accepted.');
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
    echo "PASS: both isolated demo gateways, profiles, signatures, virtual spot order lifecycle and no retry.\n";
} finally {
    if ((int)RiskControl($db,'paper_entries')['status']===1) { RiskControlStat($db,0,$admin['acts_user_id'],1); }
    mysqli_execute_query($db,"UPDATE app_role_permission SET status=? WHERE user=0 AND role='admin' AND permission_key='admin.status.view'",[$prior]);
    mysqli_close($db);
}
