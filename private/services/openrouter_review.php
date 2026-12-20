<?php
declare(strict_types=1);
require_once __DIR__ . '/rbac.php';
require_once __DIR__ . '/market_data.php';
require_once __DIR__ . '/../models/risk_control.php';
require_once __DIR__ . '/../adapters/openrouter_advisor.php';

function acts_free_review_result(string $reason,?int $strategy=null): array
{
    return ['decision'=>$strategy===null ? 'NO_RECOMMENDATION' : 'REVIEW_ONLY',
        'strategy_id'=>$strategy,'reason'=>$reason,'execution_allowed'=>false];
}

function acts_free_review_select(bool $open,string $marketState,string $quote,array $candidates,callable $provider): array
{
    if (!$open) { return acts_free_review_result('PAPER_PAUSED'); }
    if ($marketState!=='fresh' || !in_array($quote,['INR','USDT'],true)) {
        return acts_free_review_result('MARKET_UNVERIFIED');
    }
    $ids=array_values(array_unique(array_filter($candidates,static fn($id)=>is_int($id) && $id>0)));
    if (!$ids || count($ids)>50) { return acts_free_review_result('NO_ELIGIBLE_STRATEGIES'); }
    try {
        // The external provider receives only the quote code and number of anonymous slots.
        $slot=$provider($quote,count($ids));
        if (!is_int($slot) || $slot<0 || $slot>count($ids)) { return acts_free_review_result('INVALID_MODEL_OUTPUT'); }
        return $slot===0 ? acts_free_review_result('MODEL_ABSTAINED') : acts_free_review_result('APPROVED_CANDIDATE',$ids[$slot-1]);
    } catch (Throwable $e) {
        return acts_free_review_result('FREE_MODEL_UNAVAILABLE');
    }
}

function acts_free_review_allowed($db,array $session,string $quote): array
{
    if (!acts_can($db,$session,'strategy.enable')) { return []; }
    $r=mysqli_execute_query($db,'SELECT s.id FROM app_strategy s JOIN app_user_strategy p
        ON p.strategy_id=s.id AND p.user=? AND p.status=1
        WHERE s.user=0 AND s.status=11 AND s.quote_currency=? ORDER BY s.id LIMIT 51',
        [$session['acts_user_id'],$quote]);
    return array_map('intval',array_column(mysqli_fetch_all($r,MYSQLI_ASSOC),'id'));
}

function acts_free_review($db,array $session,string $pair): array
{
    if (!acts_can($db,$session,'strategy.enable')) { return acts_free_review_result('ACCESS_DENIED'); }
    if (acts_openrouter_key()===null) { return acts_free_review_result('FREE_ADVISOR_OFF'); }
    if (!acts_market_pair_valid($pair)) { return acts_free_review_result('MARKET_UNVERIFIED'); }
    $quote=str_ends_with($pair,'_INR') ? 'INR' : 'USDT';
    if ((int)(RiskControl($db,'paper_entries')['status']??0)!==1) { return acts_free_review_result('PAPER_PAUSED'); }
    $ids=acts_free_review_allowed($db,$session,$quote);
    if (!$ids || count($ids)>50) { return acts_free_review_result('NO_ELIGIBLE_STRATEGIES'); }
    try { $market=acts_market_candles($pair,'1m',1); }
    catch (Throwable $e) { return acts_free_review_result('MARKET_UNVERIFIED'); }
    $out=acts_free_review_select(true,$market['data_state'],$quote,$ids,'acts_openrouter_review_slot');
    if ($out['strategy_id']!==null) {
        $now=(int)floor(microtime(true)*1000);
        $open=$market['closed_candles'][0]['open_time_ms']??0;
        if ($open<=0 || $now-$open-60000>120000) { return acts_free_review_result('MARKET_UNVERIFIED'); }
        if ((int)(RiskControl($db,'paper_entries')['status']??0)!==1) { return acts_free_review_result('PAPER_PAUSED'); }
        if (!in_array($out['strategy_id'],acts_free_review_allowed($db,$session,$quote),true)) {
            return acts_free_review_result('NO_ELIGIBLE_STRATEGIES');
        }
    }
    return $out;
}
