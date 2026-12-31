<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='local'||$argc!==2||!preg_match('/\A[1-9][0-9]{0,9}\z/',$argv[1])){exit(64);}
require __DIR__.'/../private/services/demo_local_preflight.php';
try{
    $db=acts_app_db();$r=acts_demo_local_preflight($db,['acts_user_id'=>(int)$argv[1]]);mysqli_close($db);
    if($r===null){fwrite(STDERR,"Admin access required.\n");exit(2);}
    echo json_encode($r,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT).PHP_EOL;
    exit(2); // Structural check only, never actual capability PASS.
}catch(Throwable $e){fwrite(STDERR,"Local preflight unavailable. No credentials or external requests used.\n");exit(1);}
