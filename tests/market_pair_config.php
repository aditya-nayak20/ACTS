<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='test'||getenv('ACTS_DB_NAME')!=='acts_test') { exit(1); }
require __DIR__.'/../private/config/db.php';
require __DIR__.'/../private/services/market_worker.php';
function pair_check(bool $ok,string $message): void { if (!$ok) { throw new RuntimeException($message); } }
$db=acts_app_db();
$users=array_column(mysqli_fetch_all(mysqli_query($db,"SELECT id,email FROM app_user WHERE email IN ('a@example.invalid','b@example.invalid')"),MYSQLI_ASSOC),'id','email');
$a=(int)($users['a@example.invalid']??0); $b=(int)($users['b@example.invalid']??0);
pair_check($a>0 && $b>0 && $a!==$b,'Fixture users unavailable.');
mysqli_begin_transaction($db);
try {
    pair_check(acts_market_saved_pairs($db)===[] && acts_market_worker_config($db,false)===[],'Empty database selected an implicit market.');
    $plan=static function(int $owner,string $pair,int $status) use($db):void {
        mysqli_execute_query($db,'INSERT INTO app_auto_paper_plan (user,status,created,created_at,modified,modified_at,`by`,pair,strategy_id) VALUES (?,?,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),?,?,1)',[$owner,$status,$owner,$pair]);
    };
    $wallet=static function(int $owner,string $pair,int $lots) use($db):void {
        mysqli_execute_query($db,'INSERT INTO app_priced_wallet (user,status,created,created_at,modified,modified_at,`by`,pair,cash_minor,lots) VALUES (?,1,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),?,?,100000,?)',[$owner,$owner,$pair,$lots]);
    };
    $plan($a,'I-ETH_INR',1); $plan($b,'B-SOL_USDT',1); $plan($a,'I-DISABLED_INR',0);
    $wallet($a,'B-BTC_USDT',2); $wallet($a,'I-EMPTY_INR',0);
    mysqli_execute_query($db,"INSERT INTO app_priced_order (user,status,created,created_at,modified,modified_at,`by`,pair,request_key,strategy_id,side,lots,remaining_lots,limit_micros,hold_per_lot) VALUES (?,3,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),?,'I-LTC_INR',?,1,'buy',1,1,1000,1)",[$b,$b,str_repeat('f',32)]);
    pair_check(acts_market_saved_pairs($db,$a)===['B-BTC_USDT','I-ETH_INR'],'Owner isolated chart pairs incorrect.');
    pair_check(acts_market_saved_pairs($db,$b)===['B-SOL_USDT','I-LTC_INR'],'Pending order or other owner missing.');
    $all=['B-BTC_USDT','B-SOL_USDT','I-ETH_INR','I-LTC_INR'];
    pair_check(acts_market_worker_config($db,false)===$all,'Saved monitored pair set incorrect.');
    pair_check(acts_market_worker_config($db,'I-LTC_INR')===['I-LTC_INR','B-BTC_USDT','B-SOL_USDT','I-ETH_INR'],'Explicit overlap duplicated a pair.');
    pair_check(acts_market_worker_config($db,'I-XRP_INR')===null,'Worker silently dropped a fifth market.');
    pair_check(acts_market_worker_config($db,'INVALID')===null,'Invalid explicit pair accepted.');
    $plan($b,'I-A_INR,I-B_INR',1);
    pair_check(acts_market_saved_pairs($db,$b)===null,'Malformed stored market expanded into valid pairs.');
    $plan($a,'I-XRP_INR',1);
    pair_check(acts_market_saved_pairs($db)===null && acts_market_worker_config($db,false)===null,'Over-capacity saved set truncated.');
} finally { mysqli_rollback($db); mysqli_close($db); }
echo "PASS: dynamic pair selection, empty configuration, owner isolation, holds, pending orders and fail-closed capacity.\n";
