<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='local'||$argc!==3){exit(64);}
require __DIR__.'/../private/services/demo_reconciliation_queue.php';
$scope=$argv[1];$raw=$argv[2];
if(!in_array($scope,['all','bybit_demo','binance_testnet'],true)||!preg_match('/\A[1-9][0-9]{0,9}\z/',$raw)){exit(64);}
try{
    $db=acts_app_db();$session=['acts_user_id'=>(int)$raw];$out=[];$ok=true;
    foreach($scope==='all'?['bybit_demo','binance_testnet']:[$scope] as $p){
        $r=acts_demo_reconciliation_queue($db,$session,$p);$out[]=$r;$ok=$ok&&$r['state']==='UP_TO_DATE';
    }
    mysqli_close($db);
    echo json_encode(['results'=>$out,'demo_only'=>true,'live'=>false],JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT).PHP_EOL;
    exit($ok?0:2);
}catch(Throwable $e){fwrite(STDERR,"Demo reconciliation unavailable. No orders submitted.\n");exit(1);}
