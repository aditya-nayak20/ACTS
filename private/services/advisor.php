<?php
declare(strict_types=1);
require_once __DIR__ . '/rbac.php';
require_once __DIR__ . '/market_data.php';
require_once __DIR__ . '/../models/risk_control.php';
require_once __DIR__ . '/../adapters/ollama_advisor.php';

function acts_advisor_result(string $reason, ?int $id=null): array
{
    return ['decision'=>$id===null ? 'NO_RECOMMENDATION' : 'REVIEW_ONLY',
        'strategy_id'=>$id,'reason'=>$reason,'execution_allowed'=>false];
}

function acts_advisor_select(bool $open, string $marketState, string $quote, array $candidateIds, callable $provider): array
{
    if (!$open) { return acts_advisor_result('PAPER_PAUSED'); }
    if ($marketState!=='fresh' || !in_array($quote,['INR','USDT'],true)) {
        return acts_advisor_result('MARKET_UNVERIFIED');
    }
    $ids=array_values(array_unique(array_filter($candidateIds,static fn($id)=>is_int($id) && $id>0)));
    if (!$ids || count($ids)>50) { return acts_advisor_result('NO_ELIGIBLE_STRATEGIES'); }
    try {
        /* No account identity, balances, secrets, raw candles, or execution tools are sent. */
        $raw=$provider(['context'=>'paper_review','quote'=>$quote,'candidate_ids'=>$ids]);
        if (!is_string($raw) || strlen($raw)>1024) { return acts_advisor_result('INVALID_MODEL_OUTPUT'); }
        $choice=json_decode($raw,true,8);
        if (!is_array($choice) || count($choice)!==2 ||
            !array_key_exists('strategy_id',$choice) || !array_key_exists('reason',$choice)) {
            return acts_advisor_result('INVALID_MODEL_OUTPUT');
        }
        if ($choice['strategy_id']===null && $choice['reason']==='abstain') {
            return acts_advisor_result('MODEL_ABSTAINED');
        }
        if (!is_int($choice['strategy_id']) || !in_array($choice['strategy_id'],$ids,true) ||
            $choice['reason']!=='approved_candidate') { return acts_advisor_result('INVALID_MODEL_OUTPUT'); }
        return acts_advisor_result('APPROVED_CANDIDATE',$choice['strategy_id']);
    } catch (Throwable $e) {
        return acts_advisor_result('MODEL_UNAVAILABLE');
    }
}

function acts_advisor_allowed($db, array $session, string $quote): array
{
    if (!acts_can($db,$session,'strategy.enable')) { return []; }
    $r=mysqli_execute_query($db,'SELECT s.id FROM app_strategy s JOIN app_user_strategy p
        ON p.strategy_id=s.id AND p.user=? AND p.status=1
        WHERE s.user=0 AND s.status=11 AND s.quote_currency=? ORDER BY s.id LIMIT 51',
        [$session['acts_user_id'],$quote]);
    return array_map('intval',array_column(mysqli_fetch_all($r,MYSQLI_ASSOC),'id'));
}

function acts_advisor_review($db, array $session, string $pair, string $interval): array
{
    if (!acts_can($db,$session,'strategy.enable')) { return acts_advisor_result('ACCESS_DENIED'); }
    if (acts_local_advisor_model()===null) { return acts_advisor_result('MODEL_UNAVAILABLE'); }
    if (!acts_market_pair_valid($pair)) { return acts_advisor_result('MARKET_UNVERIFIED'); }
    $quote=str_ends_with($pair,'_INR') ? 'INR' : 'USDT';
    $control=RiskControl($db,'paper_entries');
    if ($control===null || (int)$control['status']!==1) { return acts_advisor_result('PAPER_PAUSED'); }
    $eligible=acts_advisor_allowed($db,$session,$quote);
    if (!$eligible || count($eligible)>50) { return acts_advisor_result('NO_ELIGIBLE_STRATEGIES'); }
    try {
        $market=acts_market_candles($pair,$interval,1);
    } catch (Throwable $e) {
        return acts_advisor_result('MARKET_UNVERIFIED');
    }
    $out=acts_advisor_select(true,$market['data_state'],$quote,$eligible,'acts_ollama_choose');
    if ($out['decision']==='REVIEW_ONLY') {
        $control=RiskControl($db,'paper_entries');
        if ($control===null || (int)$control['status']!==1) { return acts_advisor_result('PAPER_PAUSED'); }
        if (!in_array($out['strategy_id'],acts_advisor_allowed($db,$session,$quote),true)) {
            return acts_advisor_result('NO_ELIGIBLE_STRATEGIES');
        }
    }
    return $out;
}
