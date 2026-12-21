<?php
declare(strict_types=1);
require __DIR__.'/../private/config/db.php';
require __DIR__.'/../private/services/local_session.php';
require __DIR__.'/../private/services/market_chart.php';
acts_local_session();
header('Content-Type: application/json; charset=UTF-8');
function acts_chart_send(int $status,array $body): never {
    http_response_code($status); echo json_encode($body,JSON_THROW_ON_ERROR); exit;
}
if (($_SERVER['REQUEST_METHOD']??'GET')!=='GET') { header('Allow: GET'); acts_chart_send(405,['error'=>'read_only']); }
if (!isset($_SESSION['acts_user_id'])) { acts_chart_send(401,['error'=>'sign_in']); }
$pair=$_GET['pair']??''; $interval=$_GET['interval']??'';
if (!is_string($pair)||!is_string($interval)||!acts_market_pair_valid($pair)||acts_history_interval($interval)===null) {
    acts_chart_send(400,['error'=>'invalid_pair_or_interval']);
}
$last=(int)($_SESSION['acts_chart_requested']??0);
if (time()-$last<2) { header('Retry-After: 2'); acts_chart_send(429,['error'=>'wait_before_refresh']); }
$_SESSION['acts_chart_requested']=time();
try {
    $db=acts_app_db();
    $data=acts_chart_snapshot($db,$_SESSION,$pair,$interval);
    mysqli_close($db);
    if ($data===null) { acts_chart_send(403,['error'=>'access_denied']); }
    acts_chart_send(200,$data);
} catch (Throwable $e) { acts_chart_send(503,['error'=>'history_unavailable']); }
