<?php
declare(strict_types=1);

require_once __DIR__ . '/local_session.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/paper_dashboard.php';
require_once __DIR__ . '/paper_report.php';
require_once __DIR__ . '/paper_daily.php';
require_once __DIR__ . '/market_worker.php';

function acts_api_reply(int $status, ?array $data=null, ?string $code=null, ?string $message=null): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode(['version'=>1,'ok'=>$status===200,'data'=>$data,
        'error'=>$code===null?null:['code'=>$code,'message'=>$message],
        'mode'=>'paper','live'=>false], JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/* Session lock serializes updates; no DB writes and no trading actions occur. */
function acts_api_rate_limit(array &$session,int $now): int
{
    $window=intdiv($now,60);
    $prior=$session['acts_api_rate_v1']??null;
    $used=is_array($prior) && ($prior['window']??null)===$window ? (int)($prior['used']??0) : 0;
    $used=max(0,min(60,$used));
    if ($used>=60) { return 60-($now%60); }
    $session['acts_api_rate_v1']=['window'=>$window,'used'=>$used+1];
    return 0;
}

function acts_api_integer(mixed $value,int $min,int $max): int
{
    if (!is_string($value) || preg_match('/\A[0-9]{1,5}\z/',$value)!==1 ||
        (int)$value<$min || (int)$value>$max) {
        throw new InvalidArgumentException('Invalid pagination value.');
    }
    return (int)$value;
}

function acts_api_history($db,array $session,array $query): ?array
{
    $page=acts_api_integer($query['page']??'1',1,5000);
    $limit=acts_api_integer($query['limit']??'25',1,100);
    $offset=($page-1)*$limit;
    if ($offset>=5000) { throw new InvalidArgumentException('Pagination exceeds 5000 rows; use a shorter date range.'); }
    unset($query['page'],$query['limit']);
    $f=acts_report_filters($query);
    mysqli_begin_transaction($db,MYSQLI_TRANS_START_READ_ONLY | MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
    try {
        if (!acts_can($db,$session,'strategy.enable')) { mysqli_rollback($db); return null; }
        $args=$f+['owner'=>$session['acts_user_id'],'report'=>true];
        $rows=$f['type']==='fills' ? PricedFills($db,$args) : AutoPaperEvents($db,$args);
        $total=count($rows);
        if ($total>5000) { throw new LengthException('More than 5000 rows; narrow the date range.'); }
        $items=array_slice($rows,$offset,$limit);
        // Keep SQL-scaled money and quantities as decimal strings; don't coerce to floats.
        $fields=$f['type']==='fills'
            ? ['id','created','pair','side','lots','strategy_id','close_micros','candle_open_ms','notional_minor','fee_minor','released_cost_minor','priced_order_id','auto_plan_id']
            : ['id','created','pair','plan_id','strategy_id','bucket_kind','bucket_ms','outcome','reason','side','fill_id'];
        $allowed=array_fill_keys($fields,true);
        $items=array_map(static fn(array $r):array=>array_map(static fn($v)=>$v===null?null:(string)$v,array_intersect_key($r,$allowed)),$items);
        mysqli_commit($db);
        return ['type'=>$f['type'],'quote'=>$f['quote'],'from'=>$f['from'],'to'=>$f['to'],'items'=>$items,
            'pagination'=>['page'=>$page,'limit'=>$limit,'total'=>$total,
                'next_page'=>$offset+$limit<$total?$page+1:null]];
    } catch (Throwable $e) { mysqli_rollback($db); throw $e; }
}

function acts_api_status($db,array $session): ?array
{
    mysqli_begin_transaction($db,MYSQLI_TRANS_START_READ_ONLY | MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
    try {
        if (!acts_can($db,$session,'strategy.enable')) { mysqli_rollback($db); return null; }
        $control=RiskControl($db,'paper_entries');
        $worker=acts_market_worker_health($db);
        mysqli_commit($db);
        return ['paper_open'=>$control!==null && (int)$control['status']===1,
            'market_worker_state'=>$worker['state'],'live'=>false];
    } catch (Throwable $e) { mysqli_rollback($db); throw $e; }
}

function acts_api_run(string $resource): never
{
    if (!in_array(getenv('ACTS_ENV'),['local','test'],true)
        || !in_array($_SERVER['REMOTE_ADDR']??'', ['127.0.0.1','::1'],true)) {
        acts_api_reply(404,null,'NOT_FOUND','Not found.');
    }
    acts_local_session();
    if (($_SERVER['REQUEST_METHOD']??'GET')!=='GET') {
        header('Allow: GET'); acts_api_reply(405,null,'METHOD_NOT_ALLOWED','Only GET is available.');
    }
    $owner=$_SESSION['acts_user_id']??null;
    if (!is_int($owner) || $owner<1) { acts_api_reply(401,null,'SIGN_IN_REQUIRED','Sign in first.'); }
    $retry=acts_api_rate_limit($_SESSION,time());
    if ($retry>0) {
        header('Retry-After: '.$retry);
        acts_api_reply(429,null,'RATE_LIMITED','Try again after the rate window resets.');
    }
    $session=$_SESSION;
    session_write_close();
    try {
        $allowed=match($resource) {
            'history'=>['type','quote','from','to','page','limit'],
            'daily'=>['date'],
            'dashboard','status'=>[],
            default=>throw new InvalidArgumentException('Unknown resource.')
        };
        if (array_diff(array_keys($_GET),$allowed)!==[]) {
            throw new InvalidArgumentException('Unsupported query parameter; account is determined by sign-in.');
        }
        foreach ($_GET as $value) {
            if (!is_string($value)) { throw new InvalidArgumentException('Query values must be scalar.'); }
        }
        $db=acts_app_db();
        try {
            $data=match($resource) {
                'history'=>acts_api_history($db,$session,$_GET),
                'daily'=>acts_paper_daily($db,$session,$_GET['date']??null),
                'status'=>acts_api_status($db,$session),
                'dashboard'=>acts_paper_dashboard($db,$session)
            };
            // Full historical rows must go through bounded history, not dashboard.
            if ($resource==='dashboard' && $data!==null) {
                unset($data['fills'],$data['orders']);
            }
        } finally { mysqli_close($db); }
        if ($data===null) { acts_api_reply(403,null,'ACCESS_DENIED','Access denied.'); }
        acts_api_reply(200,$data);
    } catch (InvalidArgumentException|LengthException $e) {
        acts_api_reply(422,null,'INVALID_QUERY',$e->getMessage());
    } catch (Throwable $e) {
        acts_api_reply(503,null,'UNAVAILABLE','The paper API is temporarily unavailable.');
    }
}
