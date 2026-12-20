<?php
declare(strict_types=1);
require_once __DIR__ . '/paper_report.php';

/* Input is the owner's settled fills in chronological order (stable ID order within a second). */
function acts_paper_comparison_metrics(array $fills): array
{
    $groups=[];
    foreach ($fills as $f) {
        $pair=$f['pair'];
        if (!acts_market_pair_valid($pair)) { continue; }
        $quote=str_ends_with($pair,'_INR') ? 'INR' : 'USDT';
        $id=(int)$f['strategy_id'];
        $groups[$pair][$id]??=[
            'pair'=>$pair,'quote'=>$quote,'id'=>$id,'title'=>$f['strategy_title']??'Historical version',
            'version'=>$f['strategy_version']??null,'buys'=>0,'sells'=>0,'wins'=>0,
            'fees'=>0,'net'=>0,'peak'=>0,'drawdown'=>0,
        ];
        $m=&$groups[$pair][$id];
        $fee=(int)$f['fee_minor'];
        $m['fees']+=$fee;
        if ($f['side']==='sell') {
            // Released purchase cost already contains the allocated buy fees.
            $pnl=(int)$f['notional_minor']-$fee-(int)$f['released_cost_minor'];
            $m['sells']++;
            if ($pnl>0) { $m['wins']++; }
            $m['net']+=$pnl;
            $m['peak']=max($m['peak'],$m['net']);
            $m['drawdown']=max($m['drawdown'],$m['peak']-$m['net']);
        } else {
            $m['buys']++;
        }
        unset($m);
    }
    ksort($groups,SORT_STRING);
    foreach ($groups as &$versions) { ksort($versions,SORT_NUMERIC); }
    unset($versions);
    return $groups;
}

function acts_paper_comparison($db,array $session,array $input): ?array
{
    if (!acts_can($db,$session,'strategy.enable')) { return null; }
    $filters=acts_report_filters(array_intersect_key($input,array_flip(['quote','from','to'])));
    $fills=PricedFills($db,$filters+['owner'=>$session['acts_user_id'],'report'=>true]);
    if (count($fills)>5000) { throw new LengthException('More than 5,000 fills; choose a shorter date range.'); }
    return ['filters'=>$filters,'groups'=>acts_paper_comparison_metrics($fills)];
}

function acts_paper_comparison_win_rate(int $wins,int $sells): string
{
    if ($sells===0) { return 'N/A'; }
    $bp=intdiv($wins*10000+intdiv($sells,2),$sells);
    return acts_demo_amount($bp).'%';
}
