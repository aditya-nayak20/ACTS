<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='local') { exit(64); }
require __DIR__.'/../private/services/demo_fill_reconciliation.php';
$action=$argv[1]??'';
if ($action==='new-id'&&$argc===2) { echo 'acts-demo-'.bin2hex(random_bytes(12)).PHP_EOL;exit(0); }
$provider=$argv[2]??'';$owner=$argv[3]??'';
if (!acts_demo_provider($provider)||!preg_match('/\A[1-9][0-9]{0,9}\z/',$owner)) { exit(64); }
$intent=[];
if (in_array($action,['account','history'],true)&&$argc===4) {}
elseif (in_array($action,['status','reconcile'],true)&&$argc===5) { $intent=['client_id'=>$argv[4]]; }
elseif ($action==='cancel'&&$argc===6&&$argv[5]==='--confirm-demo') { $intent=['client_id'=>$argv[4]]; }
elseif ($action==='submit'&&$argc===10&&$argv[9]==='--confirm-demo') {
    $intent=['client_id'=>$argv[4],'symbol'=>$argv[5],'side'=>$argv[6],'quantity'=>$argv[7],'limit_price'=>$argv[8]];
} else {
    fwrite(STDERR,"Usage: demo-exchange.php account|history PROVIDER ADMIN_ID; status|reconcile PROVIDER ADMIN_ID CLIENT_ID; cancel ... CLIENT_ID --confirm-demo; submit ... CLIENT_ID SYMBOL SIDE QUANTITY PRICE --confirm-demo; new-id\n");exit(64);
}
try {
    $db=acts_app_db();
    $result=$action==='reconcile'?acts_demo_reconcile_fills($db,['acts_user_id'=>(int)$owner],$provider,$intent['client_id']):acts_demo_gateway($db,['acts_user_id'=>(int)$owner],$provider,$action,$intent);
    mysqli_close($db);
    echo json_encode($result,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT).PHP_EOL;
    exit(in_array($result['state'],['DEMO_ACCOUNT_VERIFIED','ACKNOWLEDGED_CHECK_STATUS','OPEN','TERMINAL','HISTORY','CANCEL_REQUESTED_CHECK_STATUS','FILL_EVIDENCE_MATCHED'],true)?0:2);
} catch (Throwable $e) { fwrite(STDERR,"Demo exchange check unavailable. No live connection.\n");exit(1); }
