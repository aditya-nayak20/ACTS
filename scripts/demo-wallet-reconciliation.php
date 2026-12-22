<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='local'){exit(64);}
require __DIR__.'/../private/services/demo_wallet_reconciliation.php';
$action=$argv[1]??'';$provider=$argv[2]??'';$owner=$argv[3]??'';
if(!acts_demo_provider($provider)||!preg_match('/\A[1-9][0-9]{0,9}\z/',$owner)||
    !(($action==='check'&&$argc===4)||($action==='baseline'&&$argc===5&&$argv[4]==='CAPTURE DEMO OPENING'))){exit(64);}
try{
    $db=acts_app_db();$r=acts_demo_wallet_reconcile($db,['acts_user_id'=>(int)$owner],$provider,$action,$argv[4]??'');
    mysqli_close($db);echo json_encode($r,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT).PHP_EOL;
    exit(in_array($r['state'],['OPENING_BASELINE_CAPTURED','MATCHED_OBSERVED_BALANCES'],true)?0:2);
}catch(Throwable $e){fwrite(STDERR,"Demo wallet check unavailable. No orders submitted.\n");exit(1);}
