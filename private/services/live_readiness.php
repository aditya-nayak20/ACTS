<?php
declare(strict_types=1);
require_once __DIR__.'/paper_readiness.php';
require_once __DIR__.'/paper_pilot_report.php';
require_once __DIR__.'/system_audit.php';
require_once __DIR__.'/live_risk_plan.php';
require_once __DIR__.'/live_journal_review.php';
require_once __DIR__.'/live_demo_evidence.php';

/* Evidence is advisory only. No state, query, environment or fixture unlocks live execution. */
function acts_live_pilot_window(array $days): array
{
    $count=0;$run=0;$longest=0;
    foreach ($days as $day) {
        $complete=($day['expected_minutes']??null)===1440&&($day['paper_completed_minutes']??null)===1440&&
            ($day['missing_paper_minutes']??null)===0&&($day['paper_incomplete']??null)===0&&($day['unresolved']??null)===0;
        if ($complete) { $count++;$run++;$longest=max($longest,$run); } else { $run=0; }
    }
    return ['complete_days'=>$count,'longest_run'=>$longest,'review_required'=>true,'execution_allowed'=>false];
}
function acts_live_readiness($db,array $session): ?array
{
    $setup=acts_paper_setup_readiness($db,$session);
    if ($setup===null) { return null; }
    $recovery='not_verified';$pilot=null;
    if ($setup['migrations']['state']==='verified'&&$setup['mysql']) {
        try { $recovery=PaperCycleRuns($db,['unresolved'=>true])===[]?'no_unresolved_cycle':'review_required'; }
        catch (Throwable $e) { /* Unknown is not permission. */ }
        try {
            $today=new DateTimeImmutable('today',new DateTimeZone('UTC'));
            $report=acts_paper_pilot_report($db,$session,$today->modify('-15 days')->format('Y-m-d'),$today->modify('-1 day')->format('Y-m-d'));
            if ($report!==null) { $pilot=acts_live_pilot_window($report['days']); }
        } catch (Throwable $e) { /* Missing evidence remains pending. */ }
    }
    $pilotState=$pilot===null?'not_verified':($pilot['longest_run']>=10?'evidence_present_review_required':'insufficient_paper_evidence');
    if (getenv('ACTS_ENV')==='test') { $pilotState='fixture_only_not_live_evidence'; }
    $drafts=null;try{$drafts=acts_live_risk_plan_view($db,$session);}catch(Throwable $e){}
    $journal=null;try{$journal=acts_live_journal_review($db,$session);}catch(Throwable $e){}
    $demo=null;
    if ($setup['mysql']&&$setup['migrations']['state']==='verified') {
        try {$demo=acts_live_demo_evidence($db,$session);}catch(Throwable $e){}
    }
    return ['mode'=>'OFF','execution_allowed'=>false,'can_enable'=>false,'pilot_window'=>$pilot,
        'journal_review'=>$journal,'demo_evidence'=>$demo,'paper_state'=>$setup['paper'],'can_pause_paper'=>acts_can($db,$session,'risk.control'),
        'checks'=>[
            'php_database'=>$setup['php']&&$setup['mysql']?'verified':'not_verified',
            'migrations'=>$setup['migrations']['state'],
            'market_worker'=>$setup['worker'],
            'paper_emergency_stop'=>$setup['paper'],
            'automatic_feed_pauses'=>$setup['paused_pairs']===null?'not_verified':($setup['paused_pairs']===0?'no_latched_pauses':'review_required'),
            'cycle_recovery'=>$recovery,
            'paper_pilot'=>$pilotState,
            'demo_pilot_and_reconciliation'=>$demo['state']??'not_verified',
            'exchange_credentials_and_ip'=>'not_verified',
            'live_risk_drafts'=>$drafts===null?'not_verified':(count(array_filter($drafts))===2?'drafts_saved_not_active':'drafts_incomplete'),
            'live_order_safety'=>'offline_fixtures_only',
            'live_journal_integrity'=>$journal['state']??'not_verified',
            'real_order_transport'=>'not_implemented',
            'live_release_review'=>'pending',
        ]];
}
/* Only pause the existing paper-control row. This cannot resume any mode, cancel
   exchange orders or activate real trading. Existing durable audit rules apply. */
function acts_live_dashboard_stop_paper($db,array $session): array
{
    $denied=['state'=>'denied','execution_allowed'=>false];
    if (!acts_can($db,$session,'admin.status.view')||!acts_can($db,$session,'risk.control')) { return $denied; }
    $state=RiskControl($db,'paper_entries');
    if ($state===null||!in_array((int)$state['status'],[0,1],true)) { return ['state'=>'unverified','execution_allowed'=>false]; }
    if ((int)$state['status']===0) { return ['state'=>'already_paused','execution_allowed'=>false]; }
    $result=acts_audited_risk_change($db,$session,0);
    if (!$result['changed']) { return ['state'=>'unverified','execution_allowed'=>false]; }
    return ['state'=>$result['audited']?'paused':'paused_audit_unavailable','execution_allowed'=>false];
}
