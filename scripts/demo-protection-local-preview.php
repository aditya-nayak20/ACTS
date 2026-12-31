<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='local'||$argc!==4||!preg_match('/\A[1-9][0-9]{0,9}\z/',$argv[1])||
    !preg_match('/\A[1-9][0-9]{0,9}\z/',$argv[2])||$argv[3]!=='PREVIEW ONE READ-ONLY DEMO PROTECTION'){exit(64);}
require __DIR__.'/../private/services/demo_local_protection_preview.php';
try{
    $db=acts_app_db();$r=acts_demo_local_protection_preview($db,['acts_user_id'=>(int)$argv[1]],(int)$argv[2],$argv[3]);
    mysqli_close($db);echo json_encode($r,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT).PHP_EOL;
    exit($r['state']==='FIXED_PROTECTION_PREVIEW_ONLY'&&$r['mode']==='LOCAL_READ_ONLY'?0:2);
}catch(Throwable $e){fwrite(STDERR,"Read-only protective preview unavailable. No order submitted.\n");exit(1);}
