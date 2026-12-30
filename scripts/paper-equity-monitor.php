<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404);exit; }
require_once __DIR__.'/../private/config/db.php';
require_once __DIR__.'/../private/services/paper_equity_monitor.php';
$raw=$argv[2]??'';
$owner=is_string($raw)&&preg_match('/\A[1-9][0-9]{0,18}\z/',$raw)?
    filter_var($raw,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]):false;
if ($argc!==3||!in_array($argv[1],['--owner','--check-owner'],true)||$owner===false||getenv('ACTS_ENV')!=='local') {
    fwrite(STDERR,"Usage: php scripts/paper-equity-monitor.php --owner|--check-owner LOCAL_OWNER_ID (local paper only)\n");exit(64);
}
try {
    $db=acts_app_db();
    try {
        if ($argv[1]==='--check-owner') {
            $ok=acts_can($db,['acts_user_id'=>$owner],'strategy.enable');
            echo $ok?"OWNER_VERIFIED; PAPER_ONLY; LIVE_OFF\n":"OWNER_NOT_VERIFIED\n";
            exit($ok?0:64);
        }
        $result=acts_paper_equity_monitor($db,$owner);
    }
    finally { mysqli_close($db); }
    echo json_encode($result,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;
    exit(match($result['state']){'RECORDED'=>0,'DENIED'=>64,default=>2});
} catch (Throwable $e) { fwrite(STDERR,"Paper equity monitor unavailable. No trade authorized.\n");exit(1); }
