<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='local'||$argc!==3||
    !preg_match('/\A[1-9][0-9]{0,9}\z/',$argv[1])||!preg_match('/\A[1-9][0-9]{0,9}\z/',$argv[2])){exit(64);}
require __DIR__.'/../private/services/demo_instrument.php';
try{
    $db=acts_app_db();$r=acts_demo_instrument_capture($db,['acts_user_id'=>(int)$argv[1]],(int)$argv[2]);
    mysqli_close($db);echo json_encode($r,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT).PHP_EOL;
    exit($r['state']==='INSTRUMENT_EVIDENCE_SAVED'?0:2);
}catch(Throwable $e){fwrite(STDERR,"Demo instrument check unavailable. No order submitted.\n");exit(1);}
