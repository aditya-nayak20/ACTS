<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='local'||$argc!==2||!preg_match('/\A[1-9][0-9]{0,9}\z/',$argv[1])){exit(64);}
require __DIR__.'/../private/services/demo_readiness.php';
try{
    $db=acts_app_db();$r=acts_demo_readiness($db,['acts_user_id'=>(int)$argv[1]]);mysqli_close($db);
    if($r===null){fwrite(STDERR,"Admin access required.\n");exit(2);}
    echo json_encode($r,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT).PHP_EOL;
    // At least one configured provider must pass local-only checks. Others remain visible.
    exit(in_array('LOCAL_CHECKS_PASS_REMOTE_TESTS_REQUIRED',array_column($r['provider_reports'],'state'),true)?0:2);
}catch(Throwable $e){fwrite(STDERR,"Demo readiness unavailable. No external requests sent.\n");exit(1);}
