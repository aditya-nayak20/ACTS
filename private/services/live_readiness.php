<?php
declare(strict_types=1);
require_once __DIR__ . '/paper_readiness.php';
require_once __DIR__ . '/../models/paper_cycle_run.php';

/* No live adapter, credentials, signing, order endpoint or state-changing path exists. */
function acts_live_readiness($db,array $session): ?array
{
    $setup=acts_paper_setup_readiness($db,$session);
    if ($setup===null) { return null; }
    $recovery='not_verified';
    if ($setup['migrations']['state']==='verified') {
        try { $recovery=PaperCycleRuns($db,['unresolved'=>true])===[]?'no_unresolved_cycle':'review_required'; }
        catch (Throwable $e) { /* An unknown result never authorizes execution. */ }
    }
    return ['mode'=>'OFF','execution_allowed'=>false,'can_enable'=>false,
        'checks'=>[
            'php_database'=>$setup['php'] && $setup['mysql']?'verified':'not_verified',
            'migrations'=>$setup['migrations']['state'],
            'market_worker'=>$setup['worker'],
            'cycle_recovery'=>$recovery,
            'paper_pilot'=>'not_verified',
            'exchange_credentials_and_ip'=>'not_verified',
            'live_order_safety'=>'not_implemented',
            'live_release_review'=>'pending',
        ]];
}
