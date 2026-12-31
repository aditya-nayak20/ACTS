<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='local'||$argc!==4||!preg_match('/\A[1-9][0-9]{0,9}\z/',$argv[1])||
    !preg_match('/\A[1-9][0-9]{0,9}\z/',$argv[2])||$argv[3]!=='CHECK READ-ONLY DEMO CAPABILITIES'){exit(64);}
require __DIR__.'/../private/services/demo_capability_receipt.php';
try{
    $db=acts_app_db();$r=acts_demo_capability_probe($db,['acts_user_id'=>(int)$argv[1]],(int)$argv[2],$argv[3]);mysqli_close($db);
    echo json_encode($r,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT).PHP_EOL;
    exit($r['state']==='READ_ONLY_CAPABILITIES_OBSERVED'&&$r['mode']==='LOCAL_READ_ONLY'?0:2);
}catch(Throwable $e){fwrite(STDERR,"Read-only sandbox capability check unavailable. No order submitted.\n");exit(1);}
