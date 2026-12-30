<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='local'||$argc<5||!preg_match('/\A[1-9][0-9]{0,9}\z/',$argv[1])){exit(64);}
require __DIR__.'/../private/services/demo_protection_consumption.php';
try{
    $db=acts_app_db();$session=['acts_user_id'=>(int)$argv[1]];
    $action=$argv[4];$id=static fn($v):bool=>is_string($v)&&preg_match('/\A[1-9][0-9]{0,17}\z/',$v)===1;
    if($action==='consume'&&$argc===7&&$id($argv[5])&&$id($argv[6])){
        $r=acts_demo_protection_consume($db,$session,$argv[2],$argv[3],(int)$argv[5],(int)$argv[6]);
    }elseif($action==='abandon'&&$argc===7&&$id($argv[5])){
        $r=acts_demo_protection_consume($db,$session,$argv[2],$argv[3],(int)$argv[5],0,$argv[6]);
    }elseif(in_array($action,['show','off'],true)&&$argc===5){
        $r=acts_demo_execution_control($db,$session,$argv[2],$argv[3],$action);
    }elseif($action==='on'&&$argc===6){
        $r=acts_demo_execution_control($db,$session,$argv[2],$argv[3],$action,$argv[5]);
    }else{mysqli_close($db);exit(64);}
    mysqli_close($db);echo json_encode($r,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT).PHP_EOL;
    exit(in_array($r['state'],['EXECUTION_PREPARATION_ON','EXECUTION_PREPARATION_OFF','CONSUMED_NOT_SUBMITTED','ABANDONED_NOT_SUBMITTED'],true)?0:2);
}catch(Throwable $e){fwrite(STDERR,"Demo execution preparation unavailable. No order submitted.\n");exit(1);}
