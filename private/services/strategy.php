<?php
declare(strict_types=1);
require_once __DIR__ . '/rbac.php';
require_once __DIR__ . '/../models/strategy.php';
require_once __DIR__ . '/../models/user_strategy.php';

function acts_strategy_action($db, array $session, string $action, int $id, mixed $limit = null): bool
{
    if ($id < 1) { return false; }
    if (in_array($action, ['approve','reject'], true)) {
        return acts_can($db,$session,'strategy.review') &&
            StrategyStat($db,$id,$action === 'approve' ? 11 : 6,$session['acts_user_id']);
    }
    if (!acts_can($db,$session,'strategy.enable')) { return false; }
    $user = $session['acts_user_id'];
    if ($action === 'disable') { return UserStrategyStat($db,$id,0,$user); }
    if ($action !== 'enable' || !is_string($limit) ||
        !preg_match('/\A(?:0|[1-9][0-9]{0,5})(?:\.[0-9]{1,2})?\z/', $limit) ||
        !preg_match('/[1-9]/', $limit)) { return false; }
    return UserStrategyNew($db,['strategy_id'=>$id,'user'=>$user,'amount'=>$limit]);
}
