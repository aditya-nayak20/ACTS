<?php
declare(strict_types=1);
require __DIR__.'/../private/services/live_order_contract.php';
function require_contract(bool $pass,string $label): void {
    if (!$pass) { fwrite(STDERR,"FAIL: ".$label.PHP_EOL); exit(1); }
}
$intent=['client_order_id'=>'acts-'.str_repeat('a',32),'market'=>'BTCUSDT','side'=>'buy','total_quantity'=>'1.25','price_per_unit'=>'100.00'];
$open=$intent+['id'=>'123456','order_type'=>'limit_order','status'=>'open','remaining_quantity'=>'1.25000000','updated_at'=>1000];
$result=acts_live_contract_reconcile($intent,null,$open);
require_contract($result['state']==='EXCHANGE_OPEN' && !$result['execution_allowed'] && !$result['retry_allowed'],'open order observed but no execution');
$previous=$result['observation'];
require_contract(acts_live_contract_reconcile($intent,$previous,null)['state']==='REVIEW_REQUIRED','timeout cannot authorize retry');
require_contract(acts_live_contract_reconcile($intent,$previous,$open)['observation']===$previous,'duplicate snapshot is idempotent');
$partial=array_replace($open,['status'=>'partially_filled','remaining_quantity'=>'1.00','updated_at'=>2000]);
$p=acts_live_contract_reconcile($intent,$previous,$partial);
require_contract($p['state']==='EXCHANGE_OPEN','partial execution remains open');
$settled=array_replace($partial,['status'=>'partially_cancelled','updated_at'=>3000]);
$s=acts_live_contract_reconcile($intent,$p['observation'],$settled);
require_contract($s['state']==='TERMINAL_NEEDS_LEDGER_REVIEW','cancelled residual requires ledger review');
require_contract(acts_live_contract_reconcile($intent,$s['observation'],$partial)['state']==='REVIEW_REQUIRED','closed result cannot regress');
$filled=array_replace($partial,['status'=>'filled','remaining_quantity'=>'0','updated_at'=>3000]);
require_contract(acts_live_contract_reconcile($intent,$p['observation'],$filled)['state']==='TERMINAL_NEEDS_LEDGER_REVIEW','filled still needs ledger review');
foreach ([
 ['client_order_id'=>'acts-'.str_repeat('b',32)],['id'=>'789'],['market'=>'ETHUSDT'],['side'=>'sell'],
 ['order_type'=>'market_order'],['price_per_unit'=>'99.99'],['price_per_unit'=>100.0],['total_quantity'=>'2.00'],['remaining_quantity'=>'2.00'],
 ['remaining_quantity'=>0.9],['remaining_quantity'=>'1e-1'],['remaining_quantity'=>'0.999999999'],
 ['remaining_quantity'=>'1.1','updated_at'=>3000],['status'=>'filled','remaining_quantity'=>'0.1'],
 ['status'=>'cancelled','remaining_quantity'=>'0'],['status'=>'new_unknown'],['updated_at'=>1000],
 ['status'=>'open','remaining_quantity'=>'1.25','updated_at'=>3000],
 ['status'=>'rejected','remaining_quantity'=>'1.25','updated_at'=>3000],
] as $change) {
    $out=acts_live_contract_reconcile($intent,$p['observation'],array_replace($partial,$change));
    require_contract($out['state']==='REVIEW_REQUIRED' && !$out['retry_allowed'] && !$out['execution_allowed'],
        'unsafe observation blocked: '.json_encode($change));
}
require_contract(acts_live_contract_quantity('1234567890123456.12345678')!==null,'bounded decimal preserves digits');
require_contract(acts_live_contract_quantity('12345678901234567')===null,'oversize refused');
echo "PASS: offline live order identity, lifecycle, exact quantity and uncertain-response gates. No orders sent.\n";
