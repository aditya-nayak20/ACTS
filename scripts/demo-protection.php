<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='local'||$argc!==4||
    !preg_match('/\A[1-9][0-9]{0,9}\z/',$argv[1])){exit(64);}
require __DIR__.'/../private/services/demo_protection.php';
if(!acts_demo_provider($argv[2])||!acts_demo_symbol($argv[3])){exit(64);}
try{
    $db=acts_app_db();$r=acts_demo_protection_positions($db,['acts_user_id'=>(int)$argv[1]],$argv[2],$argv[3]);
    mysqli_close($db);echo json_encode($r,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT).PHP_EOL;
    exit(in_array($r['state'],['PROTECTION_LOTS_VERIFIED','NO_POSITION'],true)?0:2);
}catch(Throwable $e){fwrite(STDERR,"Demo protection report unavailable. No order submitted.\n");exit(1);}
