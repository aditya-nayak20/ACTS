<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='test'){exit(1);}
require __DIR__.'/../private/services/demo_pnl.php';
function pnl_expect(bool $ok,string $m):void{if(!$ok)throw new RuntimeException($m);}
function pnl_row(int $id,string $side,string $q,string $p,string $v,string $f,string $asset):array
{
    $fill=['execution_id'=>(string)$id,'quantity'=>$q,'price'=>$p,'quote_value'=>$v,'fee'=>$f,'fee_asset'=>$asset];
    $fees=[$asset=>$f];$canonical=['fills'=>[$fill],'fees'=>$fees,'filled_quantity'=>$q,'quote_total'=>$v];
    return ['id'=>$id,'symbol'=>'BTCUSDT','side'=>$side,'state'=>'TERMINAL','filled_quantity'=>$q,'matched_quantity'=>$q,'quote_total'=>$v,
        'fill_count'=>1,'fee_totals'=>json_encode($fees,JSON_THROW_ON_ERROR),'fill_evidence'=>json_encode([$fill],JSON_THROW_ON_ERROR),
        'evidence_sha256'=>hash('sha256',json_encode($canonical,JSON_THROW_ON_ERROR))];
}
$buy=pnl_row(1,'buy','2.00000000','10.00000000','20.00000000','1.00000000','USDT');
$sell=pnl_row(2,'sell','1.00000000','15.00000000','15.00000000','0.50000000','USDT');
$r=acts_demo_pnl_pair('BTCUSDT',[$buy,$sell]);
pnl_expect($r['state']==='MATCHED_ACTS_FILLS_ONLY'&&$r['realized_pnl']==='4.00000000'&&$r['open_quantity']==='1.00000000'&&$r['open_cost']==='10.50000000'&&!$r['live'],'Partial weighted average.');
$sell2=pnl_row(3,'sell','1.00000000','9.00000000','9.00000000','0.00000000','USDT');
$r=acts_demo_pnl_pair('BTCUSDT',[$buy,$sell,$sell2]);
pnl_expect($r['realized_pnl']==='2.50000000'&&$r['open_quantity']==='0.00000000'&&$r['open_cost']==='0.00000000','Final cost allocation.');
$buy2=pnl_row(1,'buy','1.00000000','10.00000000','10.00000000','0.10000000','BTC');
$sell3=pnl_row(2,'sell','0.80000000','10.00000000','8.00000000','0.10000000','BTC');
$r=acts_demo_pnl_pair('BTCUSDT',[$buy2,$sell3]);
pnl_expect($r['realized_pnl']==='-2.00000000'&&$r['open_quantity']==='0.00000000','Base fee and loss.');
pnl_expect(acts_demo_pnl_pair('BTCUSDT',[$sell])['reason']==='UNTRACKED_OPENING_HOLDINGS_OR_FEE','Unknown opening position treated as cost zero.');
pnl_expect(acts_demo_pnl_pair('BTCUSDT',[array_replace($buy,['evidence_sha256'=>str_repeat('0',64)])])['realized_pnl']===null,'Digest mismatch accepted.');
pnl_expect(acts_demo_pnl_pair('BTCUSDT',[array_replace($buy,['state'=>'OPEN'])])['realized_pnl']===null,'Unresolved order accepted.');
$third=pnl_row(1,'buy','2.00000000','10.00000000','20.00000000','0.10000000','BNB');
pnl_expect(acts_demo_pnl_pair('BTCUSDT',[$third])['reason']==='THIRD_ASSET_FEE_UNVALUED','Unvalued third-asset fee ignored.');
pnl_expect(acts_demo_pnl_div('100000000000000000000000','3')==='33333333333333333333333','Exact integer division.');
echo "PASS: fee-aware weighted average, partial disposals, losses, unverified evidence blocks.\n";
