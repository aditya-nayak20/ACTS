<?php
declare(strict_types=1);
require_once __DIR__ . '/risk.php';
require_once __DIR__ . '/strategy_signal_rule.php';
require_once __DIR__ . '/../models/strategy.php';
require_once __DIR__ . '/../models/user_strategy.php';
require_once __DIR__ . '/../models/strategy_event.php';

function acts_strategy_review_lock($db,array $session): bool
{
    if (!acts_can($db,$session,'strategy.review')) { return false; }
    $id=$session['acts_user_id'];
    $r=mysqli_execute_query($db,"SELECT id FROM app_user
        WHERE id=? AND user=id AND role='admin' AND status=1 FOR UPDATE",[$id]);
    return mysqli_fetch_assoc($r)!==null && acts_can($db,$session,'strategy.review');
}

function acts_strategy_create_version($db,array $session,mixed $quote,mixed $title,mixed $limit,bool $allowAuto=false,mixed $signalRule='reversal',mixed $signalPercent='0.00'): int
{
    $families=['INR'=>['DEMO_PAPER',1000000],'USDT'=>['DEMO_PRICED_USDT',100000]];
    if (!is_string($quote) || !isset($families[$quote]) || !is_string($title) ||
        !preg_match('/\A[\p{L}\p{M}\p{N} .,()_\-]{1,80}\z/u',trim($title)) ||
        !acts_can($db,$session,'strategy.review')) { return 0; }
    $minor=acts_risk_minor($limit);
    $settings=acts_strategy_signal_rule(['signal_rule'=>$signalRule,'signal_min_move_bps'=>acts_risk_minor($signalPercent)]);
    [$key,$max]=$families[$quote];
    if ($minor===null || $minor<1 || $minor>$max || $settings===null) { return 0; }
    mysqli_begin_transaction($db);
    try {
        if (!acts_strategy_review_lock($db,$session)) { mysqli_rollback($db); return 0; }
        $actor=$session['acts_user_id'];
        $id=StrategyNew($db,['key'=>$key,'quote'=>$quote,'title'=>trim($title),'limit'=>$limit,'actor'=>$actor,'auto'=>$allowAuto]+$settings);
        if ($id<1 || !StrategyEventNew($db,['actor'=>$actor,'strategy_id'=>$id,'action'=>'create','before'=>null,'after'=>2])) {
            mysqli_rollback($db); return 0;
        }
        mysqli_commit($db);
        return $id;
    } catch (Throwable $e) {
        mysqli_rollback($db);
        return 0;
    }
}

function acts_strategy_review_history($db,array $session,?int $id=null): array
{
    return acts_can($db,$session,'strategy.review') ? StrategyEvents($db,['strategy_id'=>$id]) : [];
}

function acts_strategy_action($db,array $session,string $action,int $id,mixed $limit=null): bool
{
    if ($id<1) { return false; }
    $transitions=['approve'=>[2,11,'approve'],'reject'=>[2,6,'reject'],'retire'=>[11,0,'disable']];
    if (isset($transitions[$action])) {
        if (!acts_can($db,$session,'strategy.review')) { return false; }
        [$before,$after,$event]=$transitions[$action];
        mysqli_begin_transaction($db);
        try {
            if (!acts_strategy_review_lock($db,$session)) { mysqli_rollback($db); return false; }
            $row=Strategy($db,$id,true);
            $actor=$session['acts_user_id'];
            if ($row===null || (int)$row['status']!==$before || ($action==='approve' && acts_strategy_signal_rule($row)===null) || !StrategyStat($db,$id,$after,$actor) ||
                !StrategyEventNew($db,['actor'=>$actor,'strategy_id'=>$id,'action'=>$event,'before'=>$before,'after'=>$after])) {
                mysqli_rollback($db); return false;
            }
            mysqli_commit($db);
            return true;
        } catch (Throwable $e) {
            mysqli_rollback($db);
            return false;
        }
    }
    if (!acts_can($db,$session,'strategy.enable')) { return false; }
    $user=$session['acts_user_id'];
    if ($action==='disable') { return UserStrategyStat($db,$id,0,$user); }
    if ($action!=='enable' || !is_string($limit) ||
        !preg_match('/\A(?:0|[1-9][0-9]{0,5})(?:\.[0-9]{1,2})?\z/',$limit) ||
        !preg_match('/[1-9]/',$limit)) { return false; }
    return UserStrategyNew($db,['strategy_id'=>$id,'user'=>$user,'amount'=>$limit]);
}
