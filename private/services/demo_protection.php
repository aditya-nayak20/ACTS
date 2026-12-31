<?php
declare(strict_types=1);
require_once __DIR__.'/demo_wallet_reconciliation.php';
require_once __DIR__.'/paper_risk_rules.php';
require_once __DIR__.'/demo_trailing_rule.php';

// Record validated current DB settings at new BUY admission, not at a later fill.
// No retrofit to earlier buys; never read current risk values for old position lots.
function acts_demo_protection_snapshot($db,int $owner,string $provider,string $digest,array $intent,array $instrument,array $rules):?array
{
    if($owner<1||!acts_demo_provider($provider)||!acts_demo_symbol($intent['symbol']??null)||
        !acts_demo_client_id($intent['client_id']??null)||($intent['side']??null)!=='buy'||
        !preg_match('/\A[a-f0-9]{64}\z/',$digest)||acts_paper_rule_validate($rules,'USDT')!==$rules){return null;}
    $current=acts_paper_rule_current($db,$owner,'USDT');
    $source=PaperRiskRule($db,$owner,'USDT')??PaperRiskRule($db,0,'USDT');
    if($current===null||$current!==$rules||$source===null||(int)$source['status']!==1||
        acts_paper_rule_validate($source,'USDT')!==$rules){return null;}
    $trailing=acts_demo_trailing_rule_chain($db,$owner,$provider,$intent['symbol']);
    if($trailing===null){return null;}
    $frozen=$trailing['latest'];
    // v1 remains unchanged when no explicit future rule was recorded. An
    // explicit OFF rule also remains frozen in v2, never auto-upgrades.
    $body=json_encode(['version'=>$frozen===null?'demo_buy_protection_v1':'demo_buy_protection_v2','owner'=>$owner,'provider'=>$provider,'key_digest'=>$digest,'quote'=>'USDT',
        'symbol'=>$intent['symbol'],'client_id'=>$intent['client_id'],'quantity'=>$intent['quantity'],'limit_price'=>$intent['limit_price'],
        'instrument_id'=>(int)$instrument['id'],'instrument_sha256'=>$instrument['evidence_sha256'],
        'risk_source_id'=>(int)$source['id'],'risk_source_owner'=>(int)$source['user'],'risk_source_modified_at'=>(int)$source['modified_at'],
        'rules'=>$rules]+($frozen===null?[]:['trailing'=>$frozen]),JSON_THROW_ON_ERROR);
    return ['body'=>$body,'sha'=>hash('sha256',$body)];
}
function acts_demo_protection_rule(array $row):?array
{
    $body=$row['protection_rule_body']??null;$sha=$row['protection_rule_sha256']??null;
    if(!is_string($body)||strlen($body)>8192||!is_string($sha)||!hash_equals($sha,hash('sha256',$body))){return null;}
    try{$r=json_decode($body,true,16,JSON_THROW_ON_ERROR);}catch(Throwable $e){return null;}
    if(!is_array($r)||!in_array($r['version']??null,['demo_buy_protection_v1','demo_buy_protection_v2'],true)||($r['quote']??null)!=='USDT'||($row['side']??null)!=='buy'||
        ($r['owner']??null)!==(int)$row['user']||($r['provider']??null)!==$row['provider']||($r['key_digest']??null)!==$row['key_digest']||
        ($r['symbol']??null)!==$row['symbol']||($r['client_id']??null)!==$row['client_id']||($r['quantity']??null)!==$row['quantity']||
        ($r['limit_price']??null)!==$row['limit_price']||($r['instrument_id']??null)!==(int)$row['instrument_evidence_id']||
        ($r['instrument_id']??0)<1||($r['instrument_sha256']??null)!==$row['instrument_evidence_sha256']||
        !is_int($r['risk_source_id']??null)||$r['risk_source_id']<1||!in_array($r['risk_source_owner']??null,[0,(int)$row['user']],true)||
        !is_int($r['risk_source_modified_at']??null)||$r['risk_source_modified_at']<1||
        !is_array($r['rules']??null)||acts_paper_rule_validate($r['rules'],'USDT')!==$r['rules']){return null;}
    $trailing=null;
    if($r['version']==='demo_buy_protection_v2'){
        $trailing=$r['trailing']??null;
        if(!is_array($trailing)||!is_int($trailing['rule_id']??null)||$trailing['rule_id']<1||
            !is_string($trailing['rule_sha256']??null)||!preg_match('/\A[a-f0-9]{64}\z/',$trailing['rule_sha256'])||
            !is_int($trailing['trailing_bps']??null)||$trailing['trailing_bps']<0||$trailing['trailing_bps']>=10000){return null;}
    }elseif(array_key_exists('trailing',$r)){return null;}
    return ['stop_loss_bps'=>$r['rules']['stop_loss_bps'],'take_profit_bps'=>$r['rules']['take_profit_bps'],
        'risk_source_id'=>$r['risk_source_id'],'risk_source_modified_at'=>$r['risk_source_modified_at']]+($trailing===null?[]:['trailing'=>$trailing]);
}

// Exact FIFO protection lots retain their own frozen rules. Partial disposal
// allocates floor-proportional 8dp cost, with all residual cost on final exit.
// A third asset fee requires valuation evidence; never price it from a guess.
function acts_demo_protection_lots(string $symbol,array $history):array
{
    $deny=static fn(string $state):array=>['state'=>$state,'lots'=>[],'execution_allowed'=>false,'live'=>false];
    if(!acts_demo_symbol($symbol)||($history['state']??null)!=='EXPECTED_BALANCES_VERIFIED'||
        !is_array($history['position_rows']??null)||!is_string($history['tracked_base_units']??null)){return $deny('POSITION_EVIDENCE_REVIEW_REQUIRED');}
    $asset=substr($symbol,0,-4);$lots=[];
    foreach($history['position_rows'] as $row){
        if(($row['symbol']??null)!==$symbol){continue;}
        $e=acts_demo_pnl_check_record($row);if($e===null){return $deny('POSITION_EVIDENCE_REVIEW_REQUIRED');}
        foreach($e['fees'] as $coin=>$fee){if(acts_live_u($fee)!=='0'&&!in_array($coin,[$asset,'USDT'],true)){return $deny('THIRD_ASSET_FEE_REVIEW_REQUIRED');}}
        $baseFee=$e['fees'][$asset]??'0';$quoteFee=$e['fees']['USDT']??'0';
        if(acts_live_u($e['quantity'])==='0'){if(acts_live_u($e['quote'])!=='0'||acts_live_u($baseFee)!=='0'||acts_live_u($quoteFee)!=='0'){return $deny('ZERO_FILL_REVIEW_REQUIRED');}continue;}
        if($row['side']==='buy'){
            $qty=acts_live_sub($e['quantity'],$baseFee);$cost=acts_live_add($e['quote'],$quoteFee);
            if($qty===null||$qty==='0'||$cost==='0'){return $deny('POSITION_EVIDENCE_REVIEW_REQUIRED');}
            $rule=acts_demo_protection_rule($row);
            // Distinguish truly legacy missing from corrupt or mismatched snapshot.
            if($rule===null&&(($row['protection_rule_body']??null)!==null||($row['protection_rule_sha256']??null)!==null)){return $deny('PROTECTION_SNAPSHOT_REVIEW_REQUIRED');}
            $lots[]=['buy_order_id'=>(int)$row['id'],'source_fill_sha256'=>$row['evidence_sha256'],
                'qty'=>$qty,'cost'=>$cost,'rule'=>$rule];continue;
        }
        if($row['side']!=='sell'){return $deny('POSITION_EVIDENCE_REVIEW_REQUIRED');}
        $remove=acts_live_add($e['quantity'],$baseFee);
        if(acts_live_sub($e['quote'],$quoteFee)===null){return $deny('POSITION_EVIDENCE_REVIEW_REQUIRED');}
        foreach($lots as &$lot){
            if($remove==='0'){break;}if($lot['qty']==='0'){continue;}
            $take=acts_live_cmp($remove,$lot['qty'])>=0?$lot['qty']:$remove;
            $cost=acts_demo_pnl_div(acts_live_mul($lot['cost'],$take),$lot['qty']);
            if($cost===null){unset($lot);return $deny('POSITION_EVIDENCE_REVIEW_REQUIRED');}
            $lot['qty']=acts_live_sub($lot['qty'],$take);$lot['cost']=acts_live_sub($lot['cost'],$cost);$remove=acts_live_sub($remove,$take);
        }unset($lot);
        if($remove!=='0'){return $deny('UNATTRIBUTED_SELL_HISTORY_REVIEW_REQUIRED');}
    }
    $out=[];$totalQty='0';$totalCost='0';$legacy=false;
    foreach($lots as $lot){
        if($lot['qty']==='0'){continue;}
        $totalQty=acts_live_add($totalQty,$lot['qty']);$totalCost=acts_live_add($totalCost,$lot['cost']);
        $r=$lot['rule'];$legacy=$legacy||$r===null;
        $out[]=['buy_order_id'=>$lot['buy_order_id'],'source_fill_sha256'=>$lot['source_fill_sha256'],
            'open_quantity'=>acts_demo_fill_decimal($lot['qty'],8),'open_cost'=>acts_demo_fill_decimal($lot['cost'],8),
            'frozen_rule'=>$r,
            // Quote-value thresholds at exact scale 12, NOT a current mark/fee estimate.
            'stop_value'=>$r===null?null:acts_demo_fill_decimal(acts_live_mul($lot['cost'],(string)(10000-$r['stop_loss_bps'])),12),
            'target_value'=>$r===null?null:acts_demo_fill_decimal(acts_live_mul($lot['cost'],(string)(10000+$r['take_profit_bps'])),12)];
    }
    if(acts_live_cmp($totalQty,$history['tracked_base_units'])!==0){return $deny('INVENTORY_COST_MISMATCH_REVIEW_REQUIRED');}
    return ['state'=>$legacy?'LEGACY_POSITION_REVIEW_REQUIRED':($out?'PROTECTION_LOTS_VERIFIED':'NO_POSITION'),
        'open_quantity'=>acts_demo_fill_decimal($totalQty,8),'open_cost'=>acts_demo_fill_decimal($totalCost,8),
        'lots'=>$out,'execution_allowed'=>false,'live'=>false];
}
// DB-only view, no exchange/account request and no order. Profile selected
// from active local DB settings, never caller-supplied digest or other owner.
function acts_demo_protection_positions($db,array $session,string $provider,string $symbol):array
{
    $deny=static fn(string $state):array=>['state'=>$state,'lots'=>[],'execution_allowed'=>false,'live'=>false];
    if(!acts_demo_provider($provider)||!acts_demo_symbol($symbol)||!acts_can($db,$session,'admin.status.view')||
        !acts_can($db,$session,'risk.control')||acts_api_source()!=='database'||!in_array(getenv('ACTS_ENV'),['local','test'],true)){return $deny('DISABLED_OR_DENIED');}
    $owner=$session['acts_user_id'];$name=(string)mysqli_fetch_row(mysqli_query($db,'SELECT DATABASE()'))[0];
    $lock='acts_demo_'.substr(hash('sha256',$name.':'.$provider),0,40);
    if((int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT GET_LOCK(?,0)',[$lock]))[0]!==1){return $deny('BUSY');}
    try{
        $keys=acts_api_credentials($provider);if($keys===null){return $deny('DEMO_PROFILE_NOT_CONFIGURED');}
        $digest=hash('sha256',$provider.':'.$keys['key']);
        if(!acts_demo_wallet_scope_exclusive($db,$owner,$provider,$digest)){return $deny('ACCOUNT_SCOPE_REVIEW_REQUIRED');}
        $b=DemoWalletBaseline($db,$owner,$provider,$digest);
        if($b===null){return $deny('OPENING_BASELINE_REQUIRED');}
        $h=acts_demo_wallet_history($db,$owner,$provider,$digest,$b,true,$symbol,true);
        if($h['state']!=='EXPECTED_BALANCES_VERIFIED'){return $deny($h['state']);}
        // Validate historical instrument/fee source at its original observation,
        // not against current market time. No new market/account read.
        require_once __DIR__.'/demo_instrument.php';
        foreach($h['position_rows'] as $row){
            if($row['symbol']!==$symbol||$row['side']!=='buy'||acts_demo_fill_units($row['filled_quantity'])===str_repeat('0',24)||
                $row['protection_rule_sha256']===null){continue;}
            $i=mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT * FROM app_demo_instrument_evidence WHERE id=? AND user=? AND provider=? AND symbol=? AND key_digest=?',
                [$row['instrument_evidence_id'],$owner,$provider,$symbol,$digest]));
            if($i===null||!hash_equals($row['instrument_evidence_sha256']??'',$i['evidence_sha256'])||
                acts_demo_instrument_verified($i,$owner,$provider,$symbol,$digest,(int)$i['observed_at'])===null||
                acts_demo_instrument_band_verified($i,(int)$i['band_observed_ms'])===null||
                acts_demo_instrument_fee_verified($i,(int)$i['fee_observed_ms'])===null){return $deny('PROTECTION_SOURCE_REVIEW_REQUIRED');}
        }
        return acts_demo_protection_lots($symbol,$h)+['opening_sha256'=>$b['evidence_sha256'],'history_sha256'=>$h['history_sha256']];
    }catch(Throwable $e){return $deny('POSITION_EVIDENCE_REVIEW_REQUIRED');}
    finally{mysqli_execute_query($db,'SELECT RELEASE_LOCK(?)',[$lock]);}
}
