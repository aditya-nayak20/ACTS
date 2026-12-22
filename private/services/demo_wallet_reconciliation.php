<?php
declare(strict_types=1);
require_once __DIR__.'/demo_pnl.php';
require_once __DIR__.'/../models/demo_wallet_baseline.php';

function acts_demo_wallet_asset(mixed $asset):bool
{
    return is_string($asset)&&preg_match('/\A[A-Z0-9]{2,24}\z/',$asset)===1&&preg_match('/[A-Z]/',$asset)===1;
}
// Restrict to demonstrably unencumbered spot balances. Never use USD equity or
// infer spendable funds from Bybit unified margin or loan-bearing balances.
function acts_demo_wallet_snapshot(string $provider,array $reply):?array
{
    if(!acts_demo_provider($provider)||($reply['status']??null)!==200||!is_string($reply['body']??null)){return null;}
    try{$r=acts_spot_lossless_json($reply['body'],1048576,100000);}catch(Throwable $e){return null;}
    if(!($r instanceof stdClass)){return null;}
    if($provider==='binance_testnet'){
        if(($r->accountType??null)!=='SPOT'||isset($r->code)){return null;}
        $rows=$r->balances??null;
    }else{
        if(($r->retCode??null)!=='0'||!(($r->result??null) instanceof stdClass)||!is_array($r->result->list??null)||count($r->result->list)!==1){return null;}
        $account=$r->result->list[0];
        if(!($account instanceof stdClass)||($account->accountType??null)!=='UNIFIED'){return null;}
        $rows=$account->coin??null;
    }
    if(!is_array($rows)||count($rows)>500){return null;}
    $out=[];$seen=[];
    foreach($rows as $row){
        if(!($row instanceof stdClass)){return null;}
        $asset=$provider==='binance_testnet'?($row->asset??null):($row->coin??null);
        if(!acts_demo_wallet_asset($asset)||isset($seen[$asset])){return null;}
        $seen[$asset]=true;
        if($provider==='binance_testnet'){
            $v=acts_demo_fill_units($row->free??null);$locked=acts_demo_fill_units($row->locked??null);
            if($v===null||$locked===null||acts_live_u($locked)!=='0'){return null;}
        }else{
            $v=acts_demo_fill_units($row->walletBalance??null);
            if($v===null){return null;}
            foreach(['locked','spotBorrow','borrowAmount','accruedInterest','totalOrderIM','totalPositionIM','totalPositionMM','unrealisedPnl','bonus','spotHedgingQty'] as $f){
                $n=acts_demo_fill_units($row->$f??null);
                if($n===null||acts_live_u($n)!=='0'){return null;}
            }
            $equity=acts_demo_fill_units($row->equity??null);
            if($equity===null||acts_live_cmp($equity,$v)!==0){return null;}
        }
        if(acts_live_u($v)!=='0'){$out[$asset]=acts_demo_fill_decimal($v,8);}
    }
    ksort($out,SORT_STRING);return $out;
}
function acts_demo_wallet_hash(string $provider,string $digest,int $cutoff,array $balances):string
{
    ksort($balances,SORT_STRING);
    return hash('sha256',json_encode([$provider,$digest,$cutoff,(object)$balances],JSON_THROW_ON_ERROR));
}
function acts_demo_wallet_baseline_data(array $row):?array
{
    if(!is_string($row['balances']??null)||strlen($row['balances'])>65536){return null;}
    try{$b=json_decode($row['balances'],true,8,JSON_THROW_ON_ERROR);}catch(Throwable $e){return null;}
    if(!is_array($b)||count($b)>500){return null;}
    foreach($b as $asset=>$v){
        $n=acts_demo_fill_units($v);
        if(!acts_demo_wallet_asset($asset)||$n===null||acts_live_u($n)==='0'||acts_demo_fill_decimal($n,8)!==$v){return null;}
    }
    ksort($b,SORT_STRING);
    return hash_equals($row['evidence_sha256'],acts_demo_wallet_hash($row['provider'],$row['key_digest'],(int)$row['cutoff_order_id'],$b))?$b:null;
}
// Opening snapshot + exact matched quantity and fee deltas across all assets.
// Uses chronological local order identity, rejects missing/inconsistent evidence,
// and tracks third-asset fees in native units, without exchange-rate guesses.
function acts_demo_wallet_expected(array $opening,array $orders):?array
{
    $net=[];$last=0;
    foreach($opening as $a=>$v){
        if(!acts_demo_wallet_asset($a)||($u=acts_demo_fill_units($v))===null){return null;}
        $net[$a]=$u;
    }
    foreach($orders as $r){
        if((int)($r['id']??0)<=$last||!acts_demo_symbol($r['symbol']??null)||!in_array($r['side']??null,['buy','sell'],true)){return null;}
        $last=(int)$r['id'];$e=acts_demo_pnl_check_record($r);if($e===null){return null;}
        $base=substr($r['symbol'],0,-4);$quote='USDT';
        $credit=$r['side']==='buy'?$base:$quote;$debit=$r['side']==='buy'?$quote:$base;
        $incoming=$r['side']==='buy'?$e['quantity']:$e['quote'];
        $outgoing=$r['side']==='buy'?$e['quote']:$e['quantity'];
        $net[$credit]=acts_live_add($net[$credit]??'0',$incoming);
        $net[$debit]=acts_live_sub($net[$debit]??'0',$outgoing);
        if($net[$debit]===null){return null;}
        foreach($e['fees'] as $asset=>$fee){
            if(!acts_demo_wallet_asset($asset)){return null;}
            $net[$asset]=acts_live_sub($net[$asset]??'0',$fee);
            if($net[$asset]===null){return null;}
        }
    }
    $out=[];foreach($net as $asset=>$units){if(acts_live_u($units)!=='0'){
        $v=acts_demo_fill_decimal($units,8);if(acts_demo_fill_units($v)===null){return null;}$out[$asset]=$v;
    }}
    ksort($out,SORT_STRING);return $out;
}
function acts_demo_wallet_compare(array $expected,array $observed):array
{
    $keys=array_unique(array_merge(array_keys($expected),array_keys($observed)));sort($keys,SORT_STRING);$diff=[];
    foreach($keys as $a){$x=$expected[$a]??'0.00000000';$y=$observed[$a]??'0.00000000';if($x!==$y){$diff[]=['asset'=>$a,'expected'=>$x,'observed'=>$y];}}
    return $diff;
}
function acts_demo_wallet_reconcile($db,array $session,string $provider,string $action,string $confirmation='',?callable $fixture=null):array
{
    $deny=static fn(string $state):array=>['state'=>$state,'provider'=>$provider,'demo_only'=>true,'live'=>false,'submitted_orders'=>0];
    $env=getenv('ACTS_ENV');$owner=$session['acts_user_id']??0;
    if(PHP_SAPI!=='cli'||!is_int($owner)||$owner<1||!acts_demo_provider($provider)||!in_array($action,['baseline','check'],true)||
        !in_array($env,['local','test'],true)||($env==='test'&&$fixture===null)||($env==='local'&&$fixture!==null)||
        getenv('ACTS_ENABLE_DEMO_EXCHANGES')!=='1'||acts_api_source()!=='database'||
        !acts_can($db,$session,'admin.status.view')||!acts_can($db,$session,'risk.control')){return $deny('DISABLED_OR_DENIED');}
    if($action==='baseline'&&$confirmation!=='CAPTURE DEMO OPENING'){return $deny('CONFIRMATION_REQUIRED');}
    $name=(string)mysqli_fetch_row(mysqli_query($db,'SELECT DATABASE()'))[0];
    $lock='acts_demo_'.substr(hash('sha256',$name.':'.$provider),0,40);
    if((int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT GET_LOCK(?,0)',[$lock]))[0]!==1){return $deny('BUSY');}
    try{
        $keys=acts_api_credentials($provider);if($keys===null){return $deny('DEMO_PROFILE_NOT_CONFIGURED');}
        $digest=hash('sha256',$provider.':'.$keys['key']);$baseline=DemoWalletBaseline($db,$owner,$provider,$digest);
        if($action==='baseline'&&$baseline!==null){return $deny('BASELINE_ALREADY_EXISTS');}
        if($action==='check'&&$baseline===null){return $deny('OPENING_BASELINE_REQUIRED');}
        // Check all owned current-generation journals; cannot capture/check mid-order.
        $open=(int)mysqli_fetch_row(mysqli_execute_query($db,"SELECT COUNT(*) FROM app_demo_exchange_order WHERE user=? AND provider=? AND key_digest=? AND status=1 AND state<>'TERMINAL'",[$owner,$provider,$digest]))[0];
        if($open!==0){return $deny('UNRESOLVED_ORDER_REVIEW_REQUIRED');}
        $cutoff=$action==='baseline'?(int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT COALESCE(MAX(id),0) FROM app_demo_exchange_order WHERE user=? AND provider=? AND key_digest=? AND status=1',[$owner,$provider,$digest]))[0]:(int)$baseline['cutoff_order_id'];
        if($action==='baseline'){
            // Capture a new starting point only while all earlier matching-account history is complete.
            $missing=(int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT COUNT(*) FROM app_demo_exchange_order o WHERE o.user=? AND o.provider=? AND o.key_digest=? AND o.status=1 AND NOT EXISTS(SELECT 1 FROM app_demo_fill_reconciliation r WHERE r.order_id=o.id AND r.user=o.user AND r.provider=o.provider AND r.client_id=o.client_id AND r.status=1)',[$owner,$provider,$digest]))[0];
            if($missing!==0){return $deny('UNVERIFIED_PRIOR_FILLS');}
            $expected=null;
        }else{
            $opening=acts_demo_wallet_baseline_data($baseline);if($opening===null){return $deny('BASELINE_REVIEW_REQUIRED');}
            $rows=mysqli_fetch_all(mysqli_execute_query($db,'SELECT o.id,o.symbol,o.side,o.state,o.filled_quantity,
                r.filled_quantity AS matched_quantity,r.quote_total,r.fill_count,
                CASE WHEN OCTET_LENGTH(r.fee_totals)<=4096 THEN r.fee_totals ELSE NULL END AS fee_totals,
                CASE WHEN OCTET_LENGTH(r.fill_evidence)<=32768 THEN r.fill_evidence ELSE NULL END AS fill_evidence,r.evidence_sha256
                FROM app_demo_exchange_order o LEFT JOIN app_demo_fill_reconciliation r ON r.order_id=o.id AND r.user=o.user AND r.provider=o.provider AND r.client_id=o.client_id AND r.status=1
                WHERE o.user=? AND o.provider=? AND o.key_digest=? AND o.status=1 AND o.id>? ORDER BY o.id LIMIT 501',[$owner,$provider,$digest,$cutoff]),MYSQLI_ASSOC);
            if(count($rows)>500){return $deny('HISTORY_LIMIT_REVIEW_REQUIRED');}
            $expected=acts_demo_wallet_expected($opening,$rows);if($expected===null){return $deny('FILL_OR_BALANCE_EVIDENCE_REVIEW_REQUIRED');}
        }
        // Only the fixed signed read-only demo account endpoint. The internal provider lock
        // serializes ACTS operations, not independent exchange-side changes or resets.
        $observed=acts_demo_wallet_snapshot($provider,($fixture??'acts_demo_http')($provider,'account',[],$keys));
        if($observed===null){return $deny('ACCOUNT_SNAPSHOT_REVIEW_REQUIRED');}
        $current=acts_api_credentials($provider);
        if($current===null||!hash_equals($digest,hash('sha256',$provider.':'.$current['key']))){return $deny('PROFILE_CHANGED_REVIEW_REQUIRED');}
        if($action==='baseline'){
            if(!DemoWalletBaselineNew($db,$owner,$provider,$digest,$cutoff,$observed,acts_demo_wallet_hash($provider,$digest,$cutoff,$observed))){return $deny('BASELINE_REVIEW_REQUIRED');}
            return $deny('OPENING_BASELINE_CAPTURED')+['asset_count'=>count($observed),'cutoff_order_id'=>$cutoff];
        }
        $diff=acts_demo_wallet_compare($expected,$observed);
        return $deny($diff===[]?'MATCHED_OBSERVED_BALANCES':'BALANCE_MISMATCH_REVIEW_REQUIRED')+
            ['checked_orders'=>count($rows),'asset_count'=>count(array_unique(array_merge(array_keys($expected),array_keys($observed)))),'differences'=>$diff,
            'account_activity_fully_verified'=>false];
    }catch(Throwable $e){return $deny('REVIEW_REQUIRED');}
    finally{try{mysqli_execute_query($db,'SELECT RELEASE_LOCK(?)',[$lock]);}catch(Throwable $ignored){}}
}
