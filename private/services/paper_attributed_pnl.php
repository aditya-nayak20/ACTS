<?php
declare(strict_types=1);
require_once __DIR__.'/priced_paper.php';

// The existing paper wallet is pair-wide, weighted-average cost. It is not
// a strategy lot ledger. Only homogeneous inventory from the same strategy
// as the closing sell is attributable; mixed cost stays ambiguous until flat.
// Reconstruct the complete sequence, not just the selected report period.
function acts_paper_attributed_pair(array $wallet,array $fills,int $from,int $until,int $strategy=0):array
{
    $deny=static fn(string $s):array=>['state'=>$s,'groups'=>[],'excluded_sells'=>0,'checked_fills'=>0];
    $pair=$wallet['pair'];$policy=acts_priced_market_policy($pair);
    if($policy===null||($wallet['receipt_wallet_id']??null)===null||($opening=acts_priced_wallet_opening($wallet))===null){
        return $deny('OPENING_PROVENANCE_REVIEW_REQUIRED');}
    if(acts_priced_wallet_snapshot_issues($wallet,$policy)!==[]){return $deny('CURRENT_WALLET_REVIEW_REQUIRED');}
    $cash=$opening;$lots=0;$cost=0;$origin=null;$mixed=false;$last=0;$lastTime=0;$groups=[];$excluded=0;
    foreach($fills as $r){
        $id=(int)$r['id'];$at=(int)$r['created_at'];$sid=(int)$r['strategy_id'];$n=(int)$r['lots'];$price=(int)$r['close_micros'];
        $buy=$r['side']==='buy';
        if($id<=$last||$at<$lastTime||$at<(int)$wallet['wallet_created_at']||(int)$r['user']!==(int)$wallet['user']||
            $r['pair']!==$pair||(int)$r['status']!==4||(int)$r['by']!==(int)$wallet['user']||$sid<1||
            $n<1||$n>10000||$price<1||$price>99999999999999||!in_array($r['side'],['buy','sell'],true)){
            return $deny('FILL_SEQUENCE_REVIEW_REQUIRED');}
        $last=$id;$lastTime=$at;
        $gross=intdiv($price*$n+($buy?99999999:0),100000000);
        $fee=intdiv($gross*10+9999,10000);
        if($gross<1||$gross!==(int)$r['notional_minor']||$fee!==(int)$r['fee_minor']){
            return $deny('FEE_OR_PRICE_REVIEW_REQUIRED');}
        if($buy){
            if((int)$r['released_cost_minor']!==0||$cash<$gross+$fee){return $deny('FILL_BOOK_REVIEW_REQUIRED');}
            if($lots===0){$origin=$sid;$mixed=false;}
            elseif($origin!==$sid){$mixed=true;}
            $cash-=$gross+$fee;$lots+=$n;$cost+=$gross+$fee;
        }else{
            if($n>$lots||$lots===0){return $deny('FILL_BOOK_REVIEW_REQUIRED');}
            $released=intdiv($cost*$n,$lots);
            if($released!==(int)$r['released_cost_minor']){return $deny('RELEASED_COST_REVIEW_REQUIRED');}
            if($at>=$from&&$at<$until&&($strategy===0||$sid===$strategy)){
                if($mixed||$origin!==$sid||$r['strategy_version']===null){$excluded++;}
                else{
                    $g=$groups[$sid]??['strategy_id'=>$sid,'version'=>(int)$r['strategy_version'],'title'=>$r['strategy_title'],
                        'sells'=>0,'closed_lots'=>0,'released_cost_minor'=>0,'gross_minor'=>0,'sell_fee_minor'=>0,'realized_minor'=>0];
                    $g['sells']++;$g['closed_lots']+=$n;$g['released_cost_minor']+=$released;
                    $g['gross_minor']+=$gross;$g['sell_fee_minor']+=$fee;$g['realized_minor']+=$gross-$fee-$released;$groups[$sid]=$g;
                }
            }
            $cash+=$gross-$fee;$lots-=$n;$cost-=$released;
            if($lots===0){if($cost!==0){return $deny('FILL_BOOK_REVIEW_REQUIRED');}$origin=null;$mixed=false;}
        }
        if($cash<0||$cash>4294967295||$cost<0||$cost>4294967295||$lots<0||$lots>10000000){
            return $deny('FILL_BOOK_REVIEW_REQUIRED');}
    }
    if($cash!==(int)$wallet['cash_minor']||$lots!==(int)$wallet['lots']){return $deny('CURRENT_WALLET_REVIEW_REQUIRED');}
    return ['state'=>'RECONCILED_ATTRIBUTION_ONLY','groups'=>array_values($groups),'excluded_sells'=>$excluded,'checked_fills'=>count($fills)];
}

function acts_paper_attributed_report($db,array $session,array $filters,string $pair='',int $strategy=0):?array
{
    $owner=$session['acts_user_id']??null;
    if(!is_int($owner)||$owner<1||!acts_can($db,$session,'strategy.enable')){return null;}
    if(($pair!==''&&!acts_market_pair_valid($pair))||$strategy<0){throw new InvalidArgumentException('Invalid pair/strategy filter.');}
    mysqli_begin_transaction($db,MYSQLI_TRANS_START_READ_ONLY|MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
    try{
        if(!acts_can($db,$session,'strategy.enable')){mysqli_rollback($db);return null;}
        $wallets=PricedWallets($db,['owner'=>$owner,'summary'=>true]);
        $out=['pairs'=>[],'strategies'=>[],'groups'=>[],'complete'=>count($wallets)<=50,'live'=>false,'execution_allowed'=>false];
        if(!$out['complete']){mysqli_commit($db);return $out;}
        $fills=mysqli_fetch_all(mysqli_execute_query($db,'SELECT f.id,f.user,f.status,f.`by`,f.created_at,f.pair,f.strategy_id,f.side,f.lots,
            f.close_micros,f.notional_minor,f.fee_minor,f.released_cost_minor,s.version strategy_version,s.title strategy_title
            FROM app_priced_fill f LEFT JOIN app_strategy s ON s.id=f.strategy_id AND s.user=0
            WHERE f.user=? AND f.status=4 ORDER BY f.id LIMIT 5001',[$owner]),MYSQLI_ASSOC);
        if(count($fills)>5000){$out['complete']=false;mysqli_commit($db);return $out;}
        $perPair=[];
        foreach($fills as $r){$perPair[$r['pair']][]=$r;$out['strategies'][(int)$r['strategy_id']]=(int)$r['strategy_id'];}
        $from=(new DateTimeImmutable($filters['from'],new DateTimeZone('UTC')))->getTimestamp();
        $until=(new DateTimeImmutable($filters['until'],new DateTimeZone('UTC')))->getTimestamp();
        foreach($wallets as $w){
            $p=$w['pair'];$out['pairs'][]=$p;
            if(($pair!==''&&$p!==$pair)||($filters['quote']!=='ALL'&&!str_ends_with($p,'_'.$filters['quote']))){continue;}
            $out['groups'][$p]=acts_paper_attributed_pair($w,$perPair[$p]??[],$from,$until,$strategy);
            unset($perPair[$p]);
        }
        // A fill sequence with no corresponding current wallet is not a
        // reconciled result, and must not silently disappear from review.
        foreach($perPair as $p=>$rows){
            if(!in_array($p,$out['pairs'],true)&&($pair===''||$p===$pair)&&($filters['quote']==='ALL'||str_ends_with($p,'_'.$filters['quote']))){
                $out['groups'][$p]=['state'=>'WALLET_MISSING_REVIEW_REQUIRED','groups'=>[],'excluded_sells'=>0,'checked_fills'=>0];
            }
        }
        $out['strategies']=array_values($out['strategies']);mysqli_commit($db);return $out;
    }catch(Throwable $e){mysqli_rollback($db);throw $e;}
}
