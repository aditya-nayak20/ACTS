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
/* New captures bind the owner and immutable cutoff to the credential-key
 * digest. Older v1 receipts remain review/read-only; no automatic rewrite. */
function acts_demo_wallet_owner_hash(int $owner,string $provider,string $digest,int $cutoff,array $balances):string
{
    ksort($balances,SORT_STRING);
    return hash('sha256',json_encode(['demo-wallet-owner-v2',$owner,$provider,$digest,$cutoff,(object)$balances],JSON_THROW_ON_ERROR));
}
function acts_demo_wallet_baseline_data(array $row,bool $requireOwnerBound=false):?array
{
    if(!is_string($row['balances']??null)||strlen($row['balances'])>65536||
        !is_string($row['provider']??null)||!acts_demo_provider($row['provider'])||
        !is_string($row['key_digest']??null)||!preg_match('/\A[a-f0-9]{64}\z/',$row['key_digest'])||
        !is_string($row['evidence_sha256']??null)||!preg_match('/\A[a-f0-9]{64}\z/',$row['evidence_sha256'])||
        (int)($row['user']??0)<1||(int)($row['by']??0)!==(int)$row['user']||
        (int)($row['status']??0)!==1||(int)($row['created_at']??0)<1||(int)($row['modified_at']??0)!==(int)$row['created_at']||
        (int)($row['cutoff_order_id']??-1)<0){return null;}
    try{$b=json_decode($row['balances'],true,8,JSON_THROW_ON_ERROR);}catch(Throwable $e){return null;}
    if(!is_array($b)||count($b)>500){return null;}
    foreach($b as $asset=>$v){
        $n=acts_demo_fill_units($v);
        if(!acts_demo_wallet_asset($asset)||$n===null||acts_live_u($n)==='0'||acts_demo_fill_decimal($n,8)!==$v){return null;}
    }
    ksort($b,SORT_STRING);
    $owner=(int)$row['user'];$cutoff=(int)$row['cutoff_order_id'];
    if($cutoff===0&&hash_equals($row['evidence_sha256'],acts_demo_wallet_owner_hash($owner,$row['provider'],$row['key_digest'],$cutoff,$b))){return $b;}
    // Legacy v1 baseline was not owner-bound. Never use it to admit a BUY.
    return !$requireOwnerBound&&hash_equals($row['evidence_sha256'],acts_demo_wallet_hash($row['provider'],$row['key_digest'],$cutoff,$b))?$b:null;
}

/* Provider named lock serializes captures and submissions across owners.
 * A key generation with any other owner's present or historical record is
 * review-required, even if inactive. Never disclose that owner's identity. */
function acts_demo_wallet_scope_exclusive($db,int $owner,string $provider,string $digest):bool
{
    if($owner<1||!acts_demo_provider($provider)||!preg_match('/\A[a-f0-9]{64}\z/',$digest)){return false;}
    foreach(['app_demo_wallet_baseline','app_demo_exchange_order'] as $table){
        $r=mysqli_fetch_row(mysqli_execute_query($db,"SELECT EXISTS(SELECT 1 FROM $table WHERE provider=? AND key_digest=? AND user<>?)",[$provider,$digest,$owner]));
        if((int)($r[0]??1)!==0){return false;}
    }
    return true;
}
function acts_demo_wallet_history($db,int $owner,string $provider,string $digest,array $baseline,bool $requireOwnerBound=false,?string $sellSymbol=null,bool $includePositionRows=false):array
{
    $deny=static fn(string $state):array=>['state'=>$state,'expected'=>null,'checked_orders'=>0];
    if((int)($baseline['user']??0)!==$owner||($baseline['provider']??null)!==$provider||($baseline['key_digest']??null)!==$digest||
        ($opening=acts_demo_wallet_baseline_data($baseline,$requireOwnerBound))===null){return $deny('BASELINE_REVIEW_REQUIRED');}
    $rows=mysqli_fetch_all(mysqli_execute_query($db,'SELECT o.id,o.user,o.`by`,o.provider,o.key_digest,o.client_id,o.symbol,o.side,o.state,o.status,o.quantity,o.limit_price,o.filled_quantity,
        o.instrument_evidence_id,o.instrument_evidence_sha256,
        CASE WHEN OCTET_LENGTH(o.creation_scope_body)<=4096 THEN o.creation_scope_body ELSE NULL END AS creation_scope_body,o.creation_scope_sha256,o.creation_transport_mode,
        CASE WHEN OCTET_LENGTH(o.protection_rule_body)<=8192 THEN o.protection_rule_body ELSE NULL END AS protection_rule_body,o.protection_rule_sha256,
        r.filled_quantity AS matched_quantity,r.quote_total,r.fill_count,
        CASE WHEN OCTET_LENGTH(r.fee_totals)<=4096 THEN r.fee_totals ELSE NULL END AS fee_totals,
        CASE WHEN OCTET_LENGTH(r.fill_evidence)<=32768 THEN r.fill_evidence ELSE NULL END AS fill_evidence,r.evidence_sha256
        FROM app_demo_exchange_order o LEFT JOIN app_demo_fill_reconciliation r ON r.order_id=o.id AND r.user=o.user AND r.provider=o.provider AND r.client_id=o.client_id AND r.status=1
        WHERE o.user=? AND o.provider=? AND o.key_digest=? AND o.id>? ORDER BY o.id LIMIT 501',[$owner,$provider,$digest,(int)$baseline['cutoff_order_id']]),MYSQLI_ASSOC);
    if(count($rows)>500){return $deny('HISTORY_LIMIT_REVIEW_REQUIRED');}
    foreach($rows as $row){
        if((int)$row['status']!==1||$row['state']!=='TERMINAL'){return $deny('FILL_OR_BALANCE_EVIDENCE_REVIEW_REQUIRED');}
        $qty=acts_demo_fill_units($row['quantity']);$filled=acts_demo_fill_units($row['filled_quantity']);
        $limit=acts_demo_fill_units($row['limit_price']);
        if($qty===null||$filled===null||$limit===null||acts_live_cmp($filled,$qty)>0){return $deny('FILL_OR_BALANCE_EVIDENCE_REVIEW_REQUIRED');}
        try{$fills=json_decode($row['fill_evidence']??'',true,16,JSON_THROW_ON_ERROR);}catch(Throwable $e){return $deny('FILL_OR_BALANCE_EVIDENCE_REVIEW_REQUIRED');}
        if(!is_array($fills)){return $deny('FILL_OR_BALANCE_EVIDENCE_REVIEW_REQUIRED');}
        foreach($fills as $f){
            $p=acts_demo_fill_units($f['price']??null);
            if($p===null||($row['side']==='buy'?acts_live_cmp($p,$limit)>0:acts_live_cmp($p,$limit)<0)){return $deny('FILL_OR_BALANCE_EVIDENCE_REVIEW_REQUIRED');}
        }
    }
    $expected=acts_demo_wallet_expected($opening,$rows);
    if($expected===null){return $deny('FILL_OR_BALANCE_EVIDENCE_REVIEW_REQUIRED');}
    $result=['state'=>'EXPECTED_BALANCES_VERIFIED','expected'=>$expected,'checked_orders'=>count($rows)];
    if($sellSymbol!==null){
        $tracked=acts_demo_wallet_sell_inventory($sellSymbol,$rows);
        if($tracked===null){return $deny('UNATTRIBUTED_SELL_HISTORY_REVIEW_REQUIRED');}
        $result+=$tracked;
    }
    if($includePositionRows){$result['position_rows']=$rows;}
    return $result;
}

// Inventory acquired only via this owner's current-generation ACTS fills.
// Opening native assets are excluded. Every fee charged in this base also
// reduces available tracked inventory, even on a different symbol.
function acts_demo_wallet_sell_inventory(string $symbol,array $orders):?array
{
    if(!acts_demo_symbol($symbol)){return null;}
    $asset=substr($symbol,0,-4);$units='0';$proof=[];$last=0;$seen=[];
    foreach($orders as $row){
        $id=(int)($row['id']??0);
        if($id<=$last||!acts_demo_symbol($row['symbol']??null)||!in_array($row['side']??null,['buy','sell'],true)){return null;}
        $last=$id;$e=acts_demo_pnl_check_record($row);if($e===null){return null;}
        $fills=json_decode($row['fill_evidence'],true,16,JSON_THROW_ON_ERROR);
        foreach($fills as $f){
            $key=$row['symbol'].':'.$f['execution_id'];
            if(isset($seen[$key])){return null;}$seen[$key]=true;
        }
        if($row['symbol']===$symbol){
            if($row['side']==='buy'){$units=acts_live_add($units,$e['quantity']);}
            else{$units=acts_live_sub($units,$e['quantity']);if($units===null){return null;}}
        }
        // A third-asset charge can consume inventory, but an opening holding
        // never increases the tracked quantity. A same-symbol SELL whose fee
        // would consume opening holdings is ambiguous historical evidence.
        $fee=$e['fees'][$asset]??'0';
        $left=acts_live_sub($units,$fee);
        if($left===null&&$row['symbol']===$symbol&&$row['side']==='sell'){return null;}
        $units=$left??'0';
        $proof[]=['id'=>$id,'symbol'=>$row['symbol'],'side'=>$row['side'],'quantity'=>$row['quantity'],'limit_price'=>$row['limit_price'],
            'filled_quantity'=>$row['filled_quantity'],'fill_sha256'=>$row['evidence_sha256']];
    }
    return ['tracked_base_units'=>$units,'history_sha256'=>hash('sha256',json_encode($proof,JSON_THROW_ON_ERROR))];
}
// Snapshot is a matched balance projection, not a remote account identity claim.
function acts_demo_sell_receipt(int $owner,string $provider,string $digest,array $intent,array $baseline,array $history,array $observed,int $at):?array
{
    if(($history['state']??null)!=='EXPECTED_BALANCES_VERIFIED'||acts_demo_wallet_compare($history['expected'],$observed)!==[]||
        !acts_demo_symbol($intent['symbol']??null)||!acts_demo_client_id($intent['client_id']??null)||($intent['side']??null)!=='sell'){return null;}
    $asset=substr($intent['symbol'],0,-4);$q=acts_demo_fill_units($intent['quantity']??null);$p=acts_demo_fill_units($intent['limit_price']??null);
    $free=acts_demo_fill_units($observed[$asset]??'0');$tracked=$history['tracked_base_units']??null;
    if($q===null||$p===null||$free===null||!is_string($tracked)||acts_live_u($q)==='0'||acts_live_u($p)==='0'||
        acts_live_cmp($q,$free)>0||acts_live_cmp($q,$tracked)>0||$at<1000000000000){return null;}
    $body=json_encode(['version'=>'demo_sell_v1','owner'=>$owner,'provider'=>$provider,'key_digest'=>$digest,'client_id'=>$intent['client_id'],
        'symbol'=>$intent['symbol'],'quantity'=>$intent['quantity'],'limit_price'=>$intent['limit_price'],'opening_sha256'=>$baseline['evidence_sha256'],
        'history_sha256'=>$history['history_sha256'],'checked_orders'=>$history['checked_orders'],'tracked_base_units'=>acts_live_u($tracked),
        'free_base_units'=>acts_live_u($free),'matched_balances'=>$observed,'observed_ms'=>$at],JSON_THROW_ON_ERROR);
    return ['body'=>$body,'sha'=>hash('sha256',$body)];
}
function acts_demo_sell_receipt_current(array $row,array $expected,int $nowMs):bool
{
    $body=$row['sell_admission_body']??null;$sha=$row['sell_admission_sha256']??null;
    if(!is_string($body)||!is_string($sha)||strlen($body)>65536||!hash_equals($expected['sha'],$sha)||
        !hash_equals($expected['body'],$body)||!hash_equals($sha,hash('sha256',$body))){return false;}
    try{$x=json_decode($body,true,16,JSON_THROW_ON_ERROR);}catch(Throwable $e){return false;}
    $at=$x['observed_ms']??null;
    return is_int($at)&&$at<=$nowMs&&$nowMs-$at<=15000&&($x['version']??null)==='demo_sell_v1'&&
        (int)$row['user']===($x['owner']??0)&&$row['provider']===($x['provider']??null)&&$row['key_digest']===($x['key_digest']??null)&&
        $row['client_id']===($x['client_id']??null)&&$row['symbol']===($x['symbol']??null)&&$row['side']==='sell'&&
        $row['quantity']===($x['quantity']??null)&&$row['limit_price']===($x['limit_price']??null);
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
        $digest=hash('sha256',$provider.':'.$keys['key']);
        if(!acts_demo_wallet_scope_exclusive($db,$owner,$provider,$digest)){return $deny('ACCOUNT_SCOPE_REVIEW_REQUIRED');}
        $baseline=DemoWalletBaseline($db,$owner,$provider,$digest);
        if($action==='baseline'&&$baseline!==null){return $deny('BASELINE_ALREADY_EXISTS');}
        if($action==='check'&&$baseline===null){return $deny('OPENING_BASELINE_REQUIRED');}
        // Check all owned current-generation journals; cannot capture/check mid-order.
        $open=(int)mysqli_fetch_row(mysqli_execute_query($db,"SELECT COUNT(*) FROM app_demo_exchange_order WHERE user=? AND provider=? AND key_digest=? AND status=1 AND state<>'TERMINAL'",[$owner,$provider,$digest]))[0];
        if($open!==0){return $deny('UNRESOLVED_ORDER_REVIEW_REQUIRED');}
        $cutoff=$action==='baseline'?(int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT COALESCE(MAX(id),0) FROM app_demo_exchange_order WHERE user=? AND provider=? AND key_digest=?',[$owner,$provider,$digest]))[0]:(int)$baseline['cutoff_order_id'];
        if($action==='baseline'){
            // New owner-bound receipt only before this credential generation
            // has any local activity. Do not attach a new opening to history.
            if($cutoff!==0){return $deny('EXISTING_HISTORY_REVIEW_REQUIRED');}
            $expected=null;
        }else{
            $history=acts_demo_wallet_history($db,$owner,$provider,$digest,$baseline);
            if($history['state']!=='EXPECTED_BALANCES_VERIFIED'){return $deny($history['state']);}
            $expected=$history['expected'];
        }
        // Only the fixed signed read-only demo account endpoint. The internal provider lock
        // serializes ACTS operations, not independent exchange-side changes or resets.
        $observed=acts_demo_wallet_snapshot($provider,($fixture??'acts_demo_http')($provider,'account',[],$keys));
        if($observed===null){return $deny('ACCOUNT_SNAPSHOT_REVIEW_REQUIRED');}
        $current=acts_api_credentials($provider);
        if($current===null||!hash_equals($keys['key'],$current['key'])||!hash_equals($keys['secret'],$current['secret'])){return $deny('PROFILE_CHANGED_REVIEW_REQUIRED');}
        if($action==='baseline'){
            if(!DemoWalletBaselineNew($db,$owner,$provider,$digest,$cutoff,$observed,acts_demo_wallet_owner_hash($owner,$provider,$digest,$cutoff,$observed))){return $deny('BASELINE_REVIEW_REQUIRED');}
            return $deny('OPENING_BASELINE_CAPTURED')+['asset_count'=>count($observed),'cutoff_order_id'=>$cutoff];
        }
        $diff=acts_demo_wallet_compare($expected,$observed);
        return $deny($diff===[]?'MATCHED_OBSERVED_BALANCES':'BALANCE_MISMATCH_REVIEW_REQUIRED')+
            ['checked_orders'=>$history['checked_orders'],'owner_bound'=>acts_demo_wallet_baseline_data($baseline,true)!==null,'asset_count'=>count(array_unique(array_merge(array_keys($expected),array_keys($observed)))),'differences'=>$diff,
            'account_activity_fully_verified'=>false];
    }catch(Throwable $e){return $deny('REVIEW_REQUIRED');}
    finally{try{mysqli_execute_query($db,'SELECT RELEASE_LOCK(?)',[$lock]);}catch(Throwable $ignored){}}
}
