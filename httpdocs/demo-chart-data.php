<?php
declare(strict_types=1);
require __DIR__.'/../private/config/db.php';
require __DIR__.'/../private/services/local_session.php';
require __DIR__.'/../private/services/demo_chart.php';
acts_local_session();
header('Content-Type: application/json; charset=UTF-8');
function demo_chart_send(int $status,array $body): never {http_response_code($status);echo json_encode($body,JSON_THROW_ON_ERROR);exit;}
if (($_SERVER['REQUEST_METHOD']??'GET')!=='GET') {header('Allow: GET');demo_chart_send(405,['error'=>'read_only']);}
if (!isset($_SESSION['acts_user_id'])) {demo_chart_send(401,['error'=>'sign_in']);}
$id=filter_var($_GET['plan_id']??null,FILTER_VALIDATE_INT);$interval=$_GET['interval']??'';
if (!is_int($id)||$id<1||!is_string($interval)||acts_history_interval($interval)===null) {demo_chart_send(400,['error'=>'invalid_selection']);}
try {
    $db=acts_app_db();$p=acts_demo_chart_plan($db,$_SESSION,$id);mysqli_close($db);
    if ($p===null) {demo_chart_send(403,['error'=>'not_owned_or_not_allowed']);}
    if (time()-(int)($_SESSION['acts_demo_chart_requested']??0)<5){header('Retry-After: 5');demo_chart_send(429,['error'=>'wait_before_refresh']);}
    $_SESSION['acts_demo_chart_requested']=time();session_write_close();
    // Test CI never uses the network. Local mode performs a credential-free read.
    $reply=acts_demo_public_candles_read($p['provider'],$p['symbol'],$interval,100);
    $result=acts_demo_chart_parse($p['provider'],$p['symbol'],$interval,$reply,(int)floor(microtime(true)*1000));
    if ($result===null) {demo_chart_send(503,['error'=>'market_data_unverified','provider_status'=>$reply['status']??0]);}
    demo_chart_send(200,$result+['plan_id'=>$id]);
} catch(Throwable $e){demo_chart_send(503,['error'=>'chart_unavailable']);}
