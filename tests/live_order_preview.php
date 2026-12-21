<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='test'){exit(1);}
require __DIR__.'/../private/services/live_order_preview.php';
function live_preview_expect(bool $ok,string $reason):void{if(!$ok)throw new RuntimeException($reason);}
$d=['max_order_minor'=>1000,'max_exposure_minor'=>3000,'max_daily_loss_minor'=>200,'max_fee_minor'=>10,'stop_loss_bps'=>200,'take_profit_bps'=>400];
$f=['side'=>'buy','quantity'=>'0.001','price'=>'9000','available_base'=>'0','available_quote'=>'20','exposure'=>'20','daily_loss'=>'0'];
$r=acts_live_preview_compare($d,$f);
live_preview_expect($r['draft_checks_match']&&!$r['execution_allowed']&&!$r['live']&&$r['hypothetical']&&
    $r['gross_quote']==='9.0000000000000000'&&$r['gross_plus_fee_cap']==='9.1000000000000000','Exact offline buy preview failed.');
foreach([
    ['quantity'=>'0.0011','price'=>'9001','expected'=>'ORDER_LIMIT'],
    ['daily_loss'=>'2','expected'=>'DAILY_LOSS_LIMIT'],
    ['exposure'=>'21','expected'=>'EXPOSURE_LIMIT'],
    ['available_quote'=>'9','expected'=>'INSUFFICIENT_HYPOTHETICAL_QUOTE'],
    ['side'=>'sell','available_base'=>'0.0009','expected'=>'INSUFFICIENT_HYPOTHETICAL_BASE_OR_FEE'],
    ['quantity'=>'0.000000001','expected'=>'INVALID_INPUT'],
    ['side'=>'other','expected'=>'INVALID_INPUT'],
] as $case){
    $expected=$case['expected'];unset($case['expected']);$r=acts_live_preview_compare($d,array_replace($f,$case));
    live_preview_expect($r['reason']===$expected&&!$r['execution_allowed'],'Invalid or overlimit order not blocked: '.$expected);
}
$r=acts_live_preview_compare($d,array_replace($f,['side'=>'sell','available_base'=>'0.001']));
live_preview_expect($r['draft_checks_match']&&!$r['execution_allowed'],'Hypothetical sell check incorrectly authorized.');
live_preview_expect(acts_live_preview_compare([], $f)['reason']==='MISSING_DRAFT','Missing draft not blocked.');
echo "PASS: exact hypothetical buy/sell, fee-inclusive limit, exposure/loss/balance limits, no execution.\n";
