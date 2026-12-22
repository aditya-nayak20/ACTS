<?php
declare(strict_types=1);
require_once __DIR__.'/demo_fill_reconciliation.php';

// Exact integer division; preserve the remaining cost on partial disposals.
function acts_demo_pnl_div(string $n,string $d):?string
{
    $d=acts_live_u($d);if($d==='0'){return null;}$r='0';$out='';
    foreach(str_split(acts_live_u($n)) as $digit){
        $r=acts_live_u($r.$digit);$q=0;
        while(acts_live_cmp($r,$d)>=0){$r=acts_live_sub($r,$d);$q++;}
        $out.=(string)$q;
    }return acts_live_u($out);
}
function acts_demo_pnl_fail(string $reason):array
{
    return ['state'=>'REVIEW_REQUIRED','reason'=>$reason,'realized_pnl'=>null,'open_quantity'=>null,'open_cost'=>null,'demo_only'=>true,'live'=>false];
}
// Reconstruct the exact canonical stored evidence before calculating.
function acts_demo_pnl_check_record(array $row):?array
{
    if(($row['state']??null)!=='TERMINAL'||!is_string($row['evidence_sha256']??null)||
        !is_string($row['fill_evidence']??null)||!is_string($row['fee_totals']??null)||
        strlen($row['fill_evidence'])>1048576||strlen($row['fee_totals'])>65536){return null;}
    try{
        $raw=json_decode($row['fill_evidence'],true,16,JSON_THROW_ON_ERROR);
        $fee=json_decode($row['fee_totals'],true,16,JSON_THROW_ON_ERROR);
    }catch(Throwable $e){return null;}
    if(!is_array($raw)||!array_is_list($raw)||!is_array($fee)||count($raw)!==(int)($row['fill_count']??-1)||count($raw)>=1000){return null;}
    $filled=acts_demo_fill_units($row['filled_quantity']??null);$reported=acts_demo_fill_units($row['matched_quantity']??null);
    $gross=acts_demo_fill_units($row['quote_total']??null);
    if($filled===null||$reported===null||$gross===null||acts_live_cmp($filled,$reported)!==0){return null;}
    $canonical=[];$qsum='0';$vsum='0';$fees=[];$seen=[];
    foreach($raw as $r){
        if(!is_array($r)||!is_string($r['execution_id']??null)||!preg_match('/\A[A-Za-z0-9_-]{1,64}\z/',$r['execution_id'])||
            isset($seen['f:'.$r['execution_id']])||!is_string($r['fee_asset']??null)||!preg_match('/\A[A-Z0-9]{2,24}\z/',$r['fee_asset'])){return null;}
        $id=$r['execution_id'];$asset=$r['fee_asset'];$seen['f:'.$id]=true;
        $q=acts_demo_fill_units($r['quantity']??null);$p=acts_demo_fill_units($r['price']??null);
        $v=acts_demo_fill_units($r['quote_value']??null);$f=acts_demo_fill_units($r['fee']??null);
        if($q===null||$p===null||$v===null||$f===null||acts_live_u($q)==='0'||acts_live_u($p)==='0'||acts_live_u($v)==='0'){return null;}
        $qsum=acts_live_add($qsum,$q);$vsum=acts_live_add($vsum,$v);$fees[$asset]=acts_live_add($fees[$asset]??'0',$f);
        $canonical['f:'.$id]=['execution_id'=>$id,'quantity'=>acts_demo_fill_decimal($q,8),'price'=>acts_demo_fill_decimal($p,8),
            'quote_value'=>acts_demo_fill_decimal($v,8),'fee'=>acts_demo_fill_decimal($f,8),'fee_asset'=>$asset];
    }
    if(acts_live_cmp($qsum,$filled)!==0||acts_live_cmp($vsum,$gross)!==0){return null;}
    ksort($canonical,SORT_STRING);ksort($fees,SORT_STRING);ksort($fee,SORT_STRING);
    $decorated=array_map(static fn($v)=>acts_demo_fill_decimal($v,8),$fees);
    if($fee!==$decorated){return null;}
    $body=['fills'=>array_values($canonical),'fees'=>$decorated,'filled_quantity'=>acts_demo_fill_decimal($filled,8),
        'quote_total'=>acts_demo_fill_decimal($gross,8)];
    if(!hash_equals($row['evidence_sha256'],hash('sha256',json_encode($body,JSON_THROW_ON_ERROR)))){return null;}
    return ['quantity'=>$filled,'quote'=>$gross,'fees'=>$fees];
}
// Weighted-average cost, in 8-decimal USDT/base units. Reports ACTS fills only,
// not the account's opening balances or external activity.
function acts_demo_pnl_pair(string $symbol,array $orders):array
{
    if(!acts_demo_symbol($symbol)||!$orders){return acts_demo_pnl_fail('NO_EVIDENCE');}
    $asset=substr($symbol,0,-4);$qty='0';$cost='0';$gain='0';$loss='0';$sold='0';$last=0;$feeTotals=[];
    foreach($orders as $row){
        if(!is_array($row)||($row['symbol']??null)!==$symbol||!in_array($row['side']??null,['buy','sell'],true)||
            (int)($row['id']??0)<=$last){return acts_demo_pnl_fail('ORDER_SEQUENCE_UNVERIFIED');}
        $last=(int)$row['id'];$e=acts_demo_pnl_check_record($row);
        if($e===null){return acts_demo_pnl_fail('INCOMPLETE_OR_CONFLICTING_EVIDENCE');}
        foreach($e['fees'] as $currency=>$fee){
            if(acts_live_u($fee)!=='0'&&!in_array($currency,[$asset,'USDT'],true)){return acts_demo_pnl_fail('THIRD_ASSET_FEE_UNVALUED');}
            $feeTotals[$currency]=acts_live_add($feeTotals[$currency]??'0',$fee);
        }
        $baseFee=$e['fees'][$asset]??'0';$quoteFee=$e['fees']['USDT']??'0';
        if(acts_live_u($e['quantity'])==='0'){if(acts_live_u($e['quote'])!=='0'||acts_live_u($baseFee)!=='0'||acts_live_u($quoteFee)!=='0'){return acts_demo_pnl_fail('ZERO_FILL_MISMATCH');}continue;}
        if($row['side']==='buy'){
            $net=acts_live_sub($e['quantity'],$baseFee);
            if($net===null||$net==='0'){return acts_demo_pnl_fail('INVALID_BASE_FEE');}
            $qty=acts_live_add($qty,$net);$cost=acts_live_add($cost,acts_live_add($e['quote'],$quoteFee));
        }else{
            $removed=acts_live_add($e['quantity'],$baseFee);$proceeds=acts_live_sub($e['quote'],$quoteFee);
            if($proceeds===null||acts_live_cmp($removed,$qty)>0||$qty==='0'){return acts_demo_pnl_fail('UNTRACKED_OPENING_HOLDINGS_OR_FEE');}
            $allocated=acts_demo_pnl_div(acts_live_mul($cost,$removed),$qty);
            if($allocated===null){return acts_demo_pnl_fail('COST_BASIS_UNVERIFIED');}
            $qty=acts_live_sub($qty,$removed);$cost=acts_live_sub($cost,$allocated);
            $sold=acts_live_add($sold,$removed);
            if(acts_live_cmp($proceeds,$allocated)>=0){$gain=acts_live_add($gain,acts_live_sub($proceeds,$allocated));}
            else{$loss=acts_live_add($loss,acts_live_sub($allocated,$proceeds));}
        }
    }
    $positive=acts_live_cmp($gain,$loss)>=0;$net=$positive?acts_live_sub($gain,$loss):acts_live_sub($loss,$gain);
    ksort($feeTotals,SORT_STRING);
    return ['state'=>'MATCHED_ACTS_FILLS_ONLY','reason'=>'','realized_pnl'=>($positive?'':'-').acts_demo_fill_decimal($net,8),
        'open_quantity'=>acts_demo_fill_decimal($qty,8),'open_cost'=>acts_demo_fill_decimal($cost,8),'disposed_quantity'=>acts_demo_fill_decimal($sold,8),
        'fees'=>array_map(static fn($v)=>acts_demo_fill_decimal($v,8),$feeTotals),'demo_only'=>true,'live'=>false];
}
function acts_demo_pnl_report($db,array $session,string $provider):?array
{
    if(!acts_demo_provider($provider)||!acts_can($db,$session,'admin.status.view')||!acts_can($db,$session,'risk.control')){return null;}
    $owner=$session['acts_user_id'];
    // One database read; account digest never displayed or merged.
    $orders=mysqli_fetch_all(mysqli_execute_query($db,'SELECT o.id,o.key_digest,o.symbol,o.side,o.state,o.filled_quantity,
        r.filled_quantity AS matched_quantity,r.quote_total,r.fill_count,CASE WHEN OCTET_LENGTH(r.fee_totals)<=4096 THEN r.fee_totals ELSE NULL END AS fee_totals,
        CASE WHEN OCTET_LENGTH(r.fill_evidence)<=32768 THEN r.fill_evidence ELSE NULL END AS fill_evidence,r.evidence_sha256
        FROM app_demo_exchange_order o LEFT JOIN app_demo_fill_reconciliation r ON r.order_id=o.id AND r.user=o.user AND r.provider=o.provider AND r.client_id=o.client_id AND r.status=1
        WHERE o.user=? AND o.provider=? AND o.status=1 ORDER BY o.id LIMIT 501',[$owner,$provider]),MYSQLI_ASSOC);
    if(count($orders)>500){return ['state'=>'HISTORY_LIMIT_REVIEW_REQUIRED','groups'=>[]];}
    $groups=[];foreach($orders as $row){$groups[$row['key_digest']][$row['symbol']][]=$row;}
    $out=[];$account=0;
    foreach($groups as $pairs){$account++;foreach($pairs as $symbol=>$list){$out[]=['account_group'=>$account,'symbol'=>$symbol]+acts_demo_pnl_pair($symbol,$list);}}
    return ['state'=>$out?'REPORT':'NO_ORDERS','groups'=>$out];
}
