<?php
declare(strict_types=1);
require_once __DIR__ . '/rbac.php';
require_once __DIR__ . '/../models/alert.php';
require_once __DIR__ . '/../models/risk_control.php';

function acts_alerts_inbox($db, array $session): ?array
{
    if (!acts_can($db,$session,'alert.inbox')) { return null; }
    $state=RiskControl($db,'paper_entries');
    return ['paper_entries_paused'=>$state===null || (int)$state['status']!==1,
        'alerts'=>Alerts($db,['owner'=>$session['acts_user_id']])];
}

function acts_alert_read($db, array $session, int $id): bool
{
    return acts_can($db,$session,'alert.inbox') && AlertStat($db,$id,4,$session['acts_user_id']);
}
