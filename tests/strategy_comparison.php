<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || getenv('ACTS_ENV')!=='test' || getenv('ACTS_DB_NAME')!=='acts_test') { exit(1); }
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/strategy_comparison.php';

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
mysqli_close($db);
echo "PASS: strategy comparison fees, realized P&L, win rate, drawdown, and authenticated owner scope.\n";
