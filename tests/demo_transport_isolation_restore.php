<?php
declare(strict_types=1);
// Only the disposable local-named CI clone, with curl_exec disabled by PHP
// invocation. Never run on user PC, even accidentally.
if(PHP_SAPI!=='cli'||getenv('GITHUB_ACTIONS')!=='true'||getenv('ACTS_ENV')!=='local'||
    getenv('ACTS_DB_NAME')!=='acts_dev_transport_fixture_ci'||getenv('ACTS_DB_HOST')!=='127.0.0.1'||function_exists('curl_exec')){exit(64);}
require __DIR__.'/../private/services/demo_reconciliation_queue.php';
require_once __DIR__.'/../private/services/demo_auto.php';
function iso_expect(bool $v,string $m):void{if(!$v){throw new RuntimeException($m);}}
putenv('ACTS_API_SETTINGS_SOURCE=database');putenv('ACTS_API_MASTER_KEY='.str_repeat('12',32));
putenv('ACTS_ENABLE_DEMO_EXCHANGES=1');putenv('ACTS_ENABLE_DEMO_ORDERS=1');putenv('ACTS_ENABLE_DEMO_AUTOMATION=1');
$db=acts_app_db();
try{
    $owner=(int)mysqli_fetch_row(mysqli_query($db,"SELECT id FROM app_user WHERE email='c@example.invalid'"))[0];$session=['acts_user_id'=>$owner];
    mysqli_begin_transaction($db);
    try{
        mysqli_query($db,"UPDATE app_role_permission SET status=1 WHERE user=0 AND role='admin' AND permission_key='admin.status.view'");
        foreach(['binance_testnet','bybit_demo'] as $provider){
            $row=mysqli_fetch_assoc(mysqli_execute_query($db,"SELECT * FROM app_demo_exchange_order WHERE user=? AND provider=? AND side='buy'
                AND creation_transport_mode='TEST_FIXTURE_ONLY' AND state='TERMINAL' ORDER BY id LIMIT 1",[$owner,$provider]));
            $scope=acts_demo_order_creation_scope_verify($row??[]);
            iso_expect($row!==null&&$scope!==null&&$scope['origin']==='DEMO_GATEWAY','Tagged regular source fixture missing.');
            $client=$row['client_id'];$identity=['client_id'=>$client];
            iso_expect(!acts_demo_fixture_journal_transport_allowed($db,$row,null),'Copied regular fixture permitted local transport.');
            // Actual local entry points deny before credential read; no HTTP
            // is possible in this process (curl_exec disabled).
            putenv('ACTS_API_MASTER_KEY');
            try{
                foreach(['status','cancel'] as $action){
                    $r=acts_demo_gateway($db,$session,$provider,$action,$identity);
                    iso_expect($r['state']==='FIXTURE_JOURNAL_ISOLATED'&&!$r['requested'],'Local '.$action.' reached transport or keys.');
                }
                $r=acts_demo_reconcile_fills($db,$session,$provider,$client);
                iso_expect($r['state']==='FIXTURE_JOURNAL_ISOLATED'&&!$r['requested'],'Local fill read reached transport or keys.');
            }finally{putenv('ACTS_API_MASTER_KEY='.str_repeat('12',32));}
            // Independently tagged future row cannot strip both hash/body;
            // raw DB CHECK rejects this. A caller cannot erase its fields.
            try{
                mysqli_execute_query($db,'UPDATE app_demo_exchange_order SET creation_scope_body=NULL,creation_scope_sha256=NULL WHERE id=?',[$row['id']]);
                throw new RuntimeException('Mode marker allowed scope removal.');
            }catch(mysqli_sql_exception $e){}
            iso_expect(!acts_demo_fixture_journal_transport_allowed($db,array_replace($row,['creation_scope_body'=>null,'creation_scope_sha256'=>null,'creation_transport_mode'=>null]),null),
                'Caller-erased tag bypassed source lookup.');
            // A changed hashed body or disagreement with independent marker
            // must fail even if the body claims local mode and is rehashed.
            $changed=$scope;$changed['mode']='LOCAL_SANDBOX_GATEWAY';$body=json_encode($changed,JSON_THROW_ON_ERROR);
            mysqli_execute_query($db,'UPDATE app_demo_exchange_order SET creation_scope_body=?,creation_scope_sha256=? WHERE id=?',
                [$body,hash('sha256',$body),$row['id']]);
            try{
                $bad=DemoExchangeOrder($db,$owner,$provider,$client);
                iso_expect(!acts_demo_fixture_journal_transport_allowed($db,$bad,null)&&
                    acts_demo_reconcile_fills($db,$session,$provider,$client)['state']==='FIXTURE_JOURNAL_ISOLATED','Rehashed mode mismatch accepted.');
                // This synthetic local tag exercises only the read-only guard
                // on an isolated copy; no calls to status/cancel/fill.
                mysqli_execute_query($db,"UPDATE app_demo_exchange_order SET creation_transport_mode='LOCAL_SANDBOX_GATEWAY' WHERE id=?",[$row['id']]);
                iso_expect(acts_demo_fixture_journal_transport_allowed($db,DemoExchangeOrder($db,$owner,$provider,$client),null),
                    'Valid local mode guard denied.');
                mysqli_execute_query($db,'UPDATE app_demo_exchange_order SET creation_transport_mode=NULL,creation_scope_body=NULL,creation_scope_sha256=NULL WHERE id=?',[$row['id']]);
                iso_expect(acts_demo_fixture_journal_transport_allowed($db,DemoExchangeOrder($db,$owner,$provider,$client),null),'Legacy local guard denied.');
            }finally{
                mysqli_execute_query($db,'UPDATE app_demo_exchange_order SET creation_transport_mode=?,creation_scope_body=?,creation_scope_sha256=? WHERE id=?',
                    [$row['creation_transport_mode'],$row['creation_scope_body'],$row['creation_scope_sha256'],$row['id']]);
            }
            // Real local-mode auto recovery entry point with a copied fixture
            // pending journal. No market call, retry or order submission.
            mysqli_execute_query($db,"UPDATE app_demo_exchange_order SET state='UNKNOWN' WHERE id=?",[$row['id']]);
            $plan=(int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT id FROM app_demo_auto_plan WHERE user=? AND provider=? AND symbol=?',[$owner,$provider,$row['symbol']]))[0];
            mysqli_execute_query($db,'UPDATE app_demo_auto_plan SET status=1 WHERE id=?',[$plan]);
            $recovered=acts_demo_auto_tick($db,$session,$plan);
            iso_expect($recovered['state']==='FIXTURE_JOURNAL_ISOLATED'&&$recovered['auto_recovery']&&!$recovered['requested'],'Copied fixture reached auto recovery transport.');
            mysqli_execute_query($db,"UPDATE app_demo_exchange_order SET state='TERMINAL' WHERE id=?",[$row['id']]);
            // Queue on a copied synthetic terminal journal without fill record.
            $newClient='acts-demo-'.substr(hash('sha256','isolated-clone:'.$provider),0,24);
            $new=$scope;$new['client_id']=$newClient;
            $newBody=json_encode($new,JSON_THROW_ON_ERROR);
            $intent=['client_id'=>$newClient,'symbol'=>$row['symbol'],'side'=>$row['side'],'quantity'=>$row['quantity'],'limit_price'=>$row['limit_price']];
            iso_expect(DemoExchangeOrderNew($db,$owner,$provider,$row['key_digest'],$intent,null,null,null,
                ['body'=>$newBody,'sha'=>hash('sha256',$newBody),'mode'=>'TEST_FIXTURE_ONLY']),'Clone queue fixture journal failed.');
            $terminal=DemoExchangeOrder($db,$owner,$provider,$newClient);
            iso_expect(DemoExchangeOrderUpdate($db,$terminal,['state'=>'TERMINAL','exchange_id'=>'123','exchange_state'=>'CANCELED','filled_quantity'=>'0']),'Clone queue terminal state failed.');
            $q=acts_demo_reconciliation_queue($db,$session,$provider);
            $denied=array_values(array_filter($q['review'],static fn($v)=>$v['client_id']===$newClient));
            iso_expect($q['state']==='REVIEW_REQUIRED'&&$q['matched']===0&&count($denied)===1&&$denied[0]['state']==='FIXTURE_JOURNAL_ISOLATED',
                'Copied fixture fill queue failed closed.');
        }
    }finally{mysqli_rollback($db);}
    echo "PASS: local-named isolated restore regular fixture status/cancel/fills/auto recovery/reconciliation queue denied, marker/hash tamper and caller erase rejected, valid local/legacy guard retained, curl_exec disabled.\n";
}finally{mysqli_close($db);}
