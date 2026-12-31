<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || getenv('ACTS_ENV')!=='test' || getenv('ACTS_DB_NAME')!=='acts_test') { exit(1); }
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/strategy_comparison.php';
require __DIR__ . '/../private/services/paper_attributed_pnl.php';

function verify_comparison(bool $ok,string $message): void
{
    if (!$ok) { fwrite(STDERR,$message.PHP_EOL); exit(1); }
}

$line=static fn(string $pair,int $strategy,string $side,int $gross,int $fee,int $cost):array=>[
    'pair'=>$pair,'strategy_id'=>$strategy,'strategy_title'=>'Test version','strategy_version'=>2,
    'side'=>$side,'notional_minor'=>$gross,'fee_minor'=>$fee,'released_cost_minor'=>$cost,
];
$inr='I-BTC_INR'; $usdt='B-BTC_USDT';
$m=acts_paper_comparison_metrics([
    $line($inr,1,'buy',9900,100,0),
    $line($inr,1,'sell',12000,50,10000),
    $line($inr,2,'sell',11000,100,9000),
    $line($inr,1,'sell',9000,100,10000),
    $line($inr,1,'sell',10100,100,10000),
    $line($usdt,1,'sell',300,1,500),
    $line($usdt,3,'buy',100,1,0),
]);
$first=$m[$inr][1]; $second=$m[$inr][2]; $third=$m[$usdt][1]; $open=$m[$usdt][3];
verify_comparison($first['net']===850 && $first['drawdown']===1100 && $first['fees']===350 &&
    $first['buys']===1 && $first['sells']===3 && $first['wins']===1 &&
    acts_paper_comparison_win_rate($first['wins'],$first['sells'])==='33.33%',
    'Fees, break-even treatment, win rate or drawdown incorrect.');
verify_comparison($second['net']===1900 && $second['drawdown']===0 && $second['quote']==='INR' &&
    $third['net']===-201 && $third['drawdown']===201 && $third['quote']==='USDT' &&
    acts_paper_comparison_win_rate($open['wins'],$open['sells'])==='N/A',
    'Currency, strategy isolation, first loss or no-sell summary incorrect.');

$db=acts_app_db();
$ids=array_column(mysqli_fetch_all(mysqli_query($db,"SELECT id,email FROM app_user
    WHERE email IN ('a@example.invalid','c@example.invalid')"),MYSQLI_ASSOC),'id','email');
$a=(int)($ids['a@example.invalid']??0); $admin=(int)($ids['c@example.invalid']??0);
verify_comparison(min($a,$admin)>0,'Fixture identities missing.');
$grouped=acts_paper_comparison($db,['acts_user_id'=>$a],['quote'=>'INR','user'=>$admin]);
verify_comparison($grouped!==null && count($grouped['groups'])>0,'No historical comparison rows for owner.');
foreach ($grouped['groups'] as $versions) {
    foreach ($versions as $row) {
        verify_comparison($row['quote']==='INR' && $row['version']!==null,'Report leaked a currency or lost version labels.');
    }
}
$private=acts_paper_comparison($db,['acts_user_id'=>$admin],['user'=>$a]);
verify_comparison($private!==null && $private['groups']===[] && acts_paper_comparison($db,[],[])===null,
    'Non-owner or unsigned comparison disclosed private results.');
try {
    acts_paper_comparison($db,['acts_user_id'=>$a],['from'=>'1990-01-01']);
    verify_comparison(false,'Invalid dates accepted.');
} catch (InvalidArgumentException $e) { /* expected */ }
$filters=acts_report_filters(['quote'=>'INR']);
$pair='I-SOL_INR';$at=acts_paper_attributed_report($db,['acts_user_id'=>$a],$filters,$pair);
$g=$at['groups'][$pair];
verify_comparison($at['complete']&&$g['state']==='RECONCILED_ATTRIBUTION_ONLY'&&count($g['groups'])===1&&
    $g['groups'][0]['sells']===1&&$g['groups'][0]['realized_minor']===-22&&$g['groups'][0]['released_cost_minor']===411&&
    $g['groups'][0]['sell_fee_minor']===1,'Exact funded auto closed-lot attribution missing: '.json_encode($g));
$buy=mysqli_fetch_assoc(mysqli_execute_query($db,"SELECT id,strategy_id FROM app_priced_fill WHERE user=? AND pair=? AND side='buy' ORDER BY id LIMIT 1",[$a,$pair]));
$sell=mysqli_fetch_assoc(mysqli_execute_query($db,"SELECT id,released_cost_minor FROM app_priced_fill WHERE user=? AND pair=? AND side='sell' ORDER BY id LIMIT 1",[$a,$pair]));
verify_comparison(acts_paper_attributed_report($db,['acts_user_id'=>$admin],$filters,$pair)['groups']===[]&&
    acts_paper_attributed_report($db,['acts_user_id'=>$a],$filters,$pair,(int)$buy['strategy_id'])['groups'][$pair]['groups']===$g['groups'],
    'Owner or strategy filters failed.');
// Different historical opening strategy cannot be assigned to the sell.
// This mutation is only in the disposable fixture and is restored.
mysqli_execute_query($db,'UPDATE app_priced_fill SET strategy_id=? WHERE id=?',[(int)$buy['strategy_id']+100000,$buy['id']]);
try{$mixed=acts_paper_attributed_report($db,['acts_user_id'=>$a],$filters,$pair)['groups'][$pair];
    verify_comparison($mixed['state']==='RECONCILED_ATTRIBUTION_ONLY'&&$mixed['groups']===[]&&$mixed['excluded_sells']===1,'Cross-strategy inventory falsely attributed.');}
finally{mysqli_execute_query($db,'UPDATE app_priced_fill SET strategy_id=? WHERE id=?',[$buy['strategy_id'],$buy['id']]);}
mysqli_execute_query($db,'UPDATE app_priced_fill SET released_cost_minor=released_cost_minor+1 WHERE id=?',[$sell['id']]);
try{$bad=acts_paper_attributed_report($db,['acts_user_id'=>$a],$filters,$pair)['groups'][$pair];
    verify_comparison($bad['state']==='RELEASED_COST_REVIEW_REQUIRED'&&$bad['groups']===[],'Cost tamper falsely attributed.');}
finally{mysqli_execute_query($db,'UPDATE app_priced_fill SET released_cost_minor=? WHERE id=?',[$sell['released_cost_minor'],$sell['id']]);}
echo "PASS: owner-funded full-sequence weighted-average realized attribution, exact fees, cross-strategy exclusion and released-cost tamper refusal.\n";
mysqli_close($db);
echo "PASS: strategy comparison fees, realized P&L, win rate, drawdown, and authenticated owner scope.\n";
