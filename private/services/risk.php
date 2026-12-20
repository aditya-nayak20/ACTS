<?php
declare(strict_types=1);
require_once __DIR__ . '/rbac.php';
require_once __DIR__ . '/../models/risk_control.php';

/* Values are currency minor units. Only exact decimal strings are accepted. */
function acts_risk_minor(mixed $v): ?int
{
    if (PHP_INT_SIZE < 8 || !is_string($v) ||
        !preg_match('/\A(0|[1-9][0-9]{0,8})(?:\.([0-9]{1,2}))?\z/', $v, $m)) {
        return null;
    }
    return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');
}

function acts_risk_result(string $reason): array
{
    return ['decision'=>$reason === 'PAPER_CHECKS_PASSED' ? 'PAPER_CHECKS_PASSED' : 'NO_TRADE',
        'reason'=>$reason,'execution_allowed'=>false];
}

/* Internal evaluator only: snapshots must be provided by trusted server-side services.
 * No HTTP route or executor consumes a passing decision. */
function acts_risk_evaluate(array $intent, array $snapshot): array
{
    if (($intent['mode'] ?? null) !== 'paper') { return acts_risk_result('NON_PAPER_MODE'); }
    if (($snapshot['entries_open'] ?? null) !== true) { return acts_risk_result('STOPPED_OR_UNVERIFIED'); }
    if (($snapshot['approved_version'] ?? null) !== true || ($snapshot['enabled_for_user'] ?? null) !== true) {
        return acts_risk_result('STRATEGY_UNAPPROVED_OR_DISABLED');
    }
    if (($snapshot['market_state'] ?? null) !== 'fresh' || ($snapshot['order_state_known'] ?? null) !== true) {
        return acts_risk_result('MARKET_OR_ORDER_STATE_UNVERIFIED');
    }
    $quote = $intent['quote'] ?? null;
    if (!in_array($quote,['INR','USDT'],true) || ($snapshot['quote'] ?? null) !== $quote) {
        return acts_risk_result('WRONG_CURRENCY');
    }
    $amount = acts_risk_minor($intent['notional'] ?? null);
    $funds = acts_risk_minor($snapshot['paper_available'] ?? null);
    $fees = acts_risk_minor($snapshot['estimated_fee'] ?? null);
    $cap = acts_risk_minor($snapshot['order_limit'] ?? null);
    $exposure = acts_risk_minor($snapshot['current_exposure'] ?? null);
    $exposureCap = acts_risk_minor($snapshot['exposure_limit'] ?? null);
    $loss = acts_risk_minor($snapshot['daily_realized_loss'] ?? null);
    $lossCap = acts_risk_minor($snapshot['daily_loss_limit'] ?? null);
    if ($amount === null || $amount === 0 || in_array(null,[$funds,$fees,$cap,$exposure,$exposureCap,$loss,$lossCap],true) ||
        $cap === 0 || $exposureCap === 0 || $lossCap === 0) { return acts_risk_result('MISSING_OR_INVALID_LIMITS'); }
    $side = $intent['side'] ?? 'buy';
    if (!in_array($side,['buy','sell'],true)) { return acts_risk_result('INVALID_SIDE'); }
    if ($side === 'sell' && (!is_int($intent['units'] ?? null) || $intent['units'] < 1 ||
        !is_int($snapshot['owned_units'] ?? null) || $snapshot['owned_units'] < $intent['units'] ||
        $amount < $fees)) { return acts_risk_result('INSUFFICIENT_PAPER_HOLDINGS'); }
    if ($amount > $cap) { return acts_risk_result('ORDER_LIMIT'); }
    if ($side === 'buy' && $amount + $fees > $funds) { return acts_risk_result('INSUFFICIENT_PAPER_FUNDS'); }
    if (($side === 'buy' ? $exposure + $amount : max(0,$exposure - $amount)) > $exposureCap) { return acts_risk_result('EXPOSURE_LIMIT'); }
    if ($loss >= $lossCap) { return acts_risk_result('DAILY_LOSS_LIMIT'); }
    return acts_risk_result('PAPER_CHECKS_PASSED');
}

/* Runtime wrapper always reads the stop flag from the database, never from input. */
function acts_risk_preflight($db, array $intent, array $snapshot): array
{
    try {
        $state = RiskControl($db,'paper_entries');
        $snapshot['entries_open'] = $state !== null && (int) $state['status'] === 1;
        return acts_risk_evaluate($intent,$snapshot);
    } catch (Throwable $e) {
        return acts_risk_result('CONTROL_UNAVAILABLE');
    }
}
