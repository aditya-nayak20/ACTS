<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='local'||$argc<6||!preg_match('/\A[1-9][0-9]{0,9}\z/',$argv[1])){exit(64);}
require __DIR__.'/../private/services/demo_trailing_preview.php';
try{
    $db=acts_app_db();$session=['acts_user_id'=>(int)$argv[1]];
    if($argv[4]==='record'&&$argc===6&&preg_match('/\A[1-9][0-9]{0,17}\z/',$argv[5])){
        $r=acts_demo_trailing_record($db,$session,$argv[2],$argv[3],(int)$argv[5]);
    }elseif($argv[4]==='future-rule'&&$argc===7&&preg_match('/\A(?:0|[1-9][0-9]{0,3})\z/',$argv[5])){
        $r=acts_demo_trailing_rule_save($db,$session,$argv[2],$argv[3],(int)$argv[5],$argv[6]);
    }else{mysqli_close($db);exit(64);}
    mysqli_close($db);echo json_encode($r,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT).PHP_EOL;
    exit(in_array($r['state'],['FUTURE_RULE_SAVED','TRAILING_HOLD','TRAILING_THRESHOLD'],true)?0:2);
}catch(Throwable $e){fwrite(STDERR,"Trailing preview unavailable. No order submitted.\n");exit(1);}
