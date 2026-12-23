<?php
declare(strict_types=1);
require_once __DIR__.'/priced_paper.php';

/* Long spot scenario only. Exact minor currency units, 0.0001 asset lots.
 * Stop execution, spreads, gaps and liquidity are not guaranteed by a price scenario. */
function acts_paper_plan_terms(int $entry,int $stop,int $target,int $lots): ?array
{
    if ($entry<1 || $entry>99999999999999 || $stop<1 || $stop>=$entry ||
        $target<=$entry || $target>199999999999998 || $lots<1 || $lots>10000) { return null; }
    $buy=intdiv($entry*$lots+99999999,100000000);
    $stopSell=intdiv($stop*$lots,100000000); $targetSell=intdiv($target*$lots,100000000);
    if (min($buy,$stopSell,$targetSell)<1) { return null; }
    $fee=static fn(int $n):int=>intdiv($n*10+9999,10000);
    $cash=$buy+$fee($buy);
    $loss=$cash-$stopSell+$fee($stopSell);
    $reward=$targetSell-$fee($targetSell)-$cash;
    return ['notional_minor'=>$buy,'cash_minor'=>$cash,'loss_minor'=>$loss,'reward_minor'=>$reward,
        'buy_fee_minor'=>$fee($buy),'stop_fee_minor'=>$fee($stopSell),'target_fee_minor'=>$fee($targetSell)];
}

function acts_paper_position_plan(string $quote,array $rules,?array $scope,int $entry,int $scenarioFunds): array
{
    $deny=static fn(string $reason):array=>['state'=>'NO_PLAN','reason'=>$reason,'execution_allowed'=>false,'live'=>false,'plan'=>null];
    $policy=acts_paper_quote_policy($quote);
    $v=acts_paper_rule_validate($rules,$quote);
    if ($policy===null || $v===null || $scope===null || $entry<1 || $entry>99999999999999 ||
        $scenarioFunds<1 || $scenarioFunds>$policy['opening']) { return $deny('INVALID_OR_UNVERIFIED_INPUT'); }
    foreach (['exposure','exposure_cap','daily_loss','daily_cap','weekly_loss','weekly_cap','monthly_loss','monthly_cap'] as $key) {
        if (!is_int($scope[$key]??null) || $scope[$key]<0 || $scope[$key]>1000000000000) { return $deny('INVALID_OR_UNVERIFIED_INPUT'); }
    }
    if ($scope['exposure_cap']!==$v['account_exposure_minor'] || $scope['daily_cap']!==$v['account_daily_loss_minor'] ||
        $scope['weekly_cap']!==$v['account_weekly_loss_minor'] || $scope['monthly_cap']!==$v['account_monthly_loss_minor'] ||
        $scope['weekly_loss']<$scope['daily_loss'] || $scope['monthly_loss']<$scope['daily_loss']) { return $deny('INVALID_OR_UNVERIFIED_INPUT'); }
    $riskBudget=min($v['trade_risk_budget_minor'],$v['pair_daily_loss_minor']-1,
        $scope['daily_cap']-$scope['daily_loss']-1,$scope['weekly_cap']-$scope['weekly_loss']-1,
        $scope['monthly_cap']-$scope['monthly_loss']-1);
    $cashBudget=min($scenarioFunds,$v['pair_exposure_minor'],$scope['exposure_cap']-$scope['exposure']);
    if ($riskBudget<1 || $cashBudget<1) { return $deny('NO_REMAINING_RISK_OR_CAPITAL'); }
    $stop=intdiv($entry*(10000-$v['stop_loss_bps']),10000);
    $target=intdiv($entry*(10000+$v['take_profit_bps']),10000);
    if ($stop<1 || $stop>=$entry || $target<=$entry) { return $deny('INVALID_STOP_OR_TARGET'); }
    $best=null;
    // Test every bounded quantity. Rounding means ratio/estimated loss is not strictly monotone.
    for ($lots=1;$lots<=10000;$lots++) {
        $terms=acts_paper_plan_terms($entry,$stop,$target,$lots);
        if ($terms===null) { continue; }
        if ($terms['cash_minor']>$cashBudget) { break; }
        if ($terms['loss_minor']<1 || $terms['loss_minor']>$riskBudget || $terms['reward_minor']<1 ||
            $terms['reward_minor']*100<$terms['loss_minor']*$v['min_reward_risk_hundredths']) { continue; }
        $best=$terms+['lots'=>$lots,'quantity_1e4'=>$lots];
    }
    if ($best===null) { return $deny('NO_QUANTITY_MEETS_RISK_REWARD_AND_BUDGET'); }
    return ['state'=>'PLAN_PREVIEW','reason'=>'PREVIEW_NOT_TRADE_PERMISSION','execution_allowed'=>false,'live'=>false,
        'plan'=>$best+['entry_micros'=>$entry,'stop_micros'=>$stop,'target_micros'=>$target,
            'risk_budget_minor'=>$riskBudget,'cash_budget_minor'=>$cashBudget,
            'minimum_ratio_hundredths'=>$v['min_reward_risk_hundredths'],
            'ratio_hundredths'=>intdiv($best['reward_minor']*100,$best['loss_minor'])]];
}
