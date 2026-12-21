<?php
declare(strict_types=1);
require_once __DIR__.'/live_risk_plan.php';
require_once __DIR__.'/live_fixture_risk.php';

// The preview accepts hypothetical values, not trusted balances or a trade request.
// Never an execution authorization; no provider, transport or journal mutation.
function acts_live_preview_q16(string $n):string
{
    $n=str_pad(acts_live_u($n),17,'0',STR_PAD_LEFT);
    return substr($n,0,-16).'.'.substr($n,-16);
}
function acts_live_preview_result(string $reason,array $details=[]):array
{
    return ['reason'=>$reason,'draft_checks_match'=>$reason==='DRAFT_LIMITS_MATCH',
        'hypothetical'=>true,'execution_allowed'=>false,'live'=>false]+$details;
}
function acts_live_preview_compare(array $draft,array $f):array
{
    $draft=acts_live_risk_plan_validate($draft);
    if($draft===null){return acts_live_preview_result('MISSING_DRAFT');}
    $side=$f['side']??null;
    if(!in_array($side,['buy','sell'],true)){return acts_live_preview_result('INVALID_INPUT');}
    $u=[];
    foreach(['quantity','price','available_base','available_quote','exposure','daily_loss'] as $k){
        $u[$k]=acts_live_contract_quantity($f[$k]??null);
        if($u[$k]===null){return acts_live_preview_result('INVALID_INPUT');}
    }
    if(acts_live_u($u['quantity'])==='0'||acts_live_u($u['price'])==='0'){return acts_live_preview_result('INVALID_INPUT');}
    $cap=static fn(string $key):string=>acts_live_u((string)$draft[$key].str_repeat('0',14));
    $gross=acts_live_mul($u['quantity'],$u['price']);
    $cost=acts_live_add($gross,$cap('max_fee_minor'));
    $details=['gross_quote'=>acts_live_preview_q16($gross),'gross_plus_fee_cap'=>acts_live_preview_q16($cost),
        'max_order_quote'=>acts_live_preview_q16($cap('max_order_minor'))];
    if(acts_live_cmp($cost,$cap('max_order_minor'))>0){return acts_live_preview_result('ORDER_LIMIT',$details);}
    if(acts_live_cmp(acts_live_q16($u['daily_loss']),$cap('max_daily_loss_minor'))>=0){return acts_live_preview_result('DAILY_LOSS_LIMIT',$details);}
    if($side==='buy'){
        if(acts_live_cmp(acts_live_add(acts_live_q16($u['exposure']),$cost),$cap('max_exposure_minor'))>0){return acts_live_preview_result('EXPOSURE_LIMIT',$details);}
        if(acts_live_cmp($cost,acts_live_q16($u['available_quote']))>0){return acts_live_preview_result('INSUFFICIENT_HYPOTHETICAL_QUOTE',$details);}
    }elseif(acts_live_cmp($u['quantity'],$u['available_base'])>0||acts_live_cmp($gross,$cap('max_fee_minor'))<=0){
        return acts_live_preview_result('INSUFFICIENT_HYPOTHETICAL_BASE_OR_FEE',$details);
    }
    return acts_live_preview_result('DRAFT_LIMITS_MATCH',$details);
}
function acts_live_order_preview($db,array $session,array $f):array
{
    $drafts=acts_live_risk_plan_view($db,$session);
    if($drafts===null){return acts_live_preview_result('ACCESS_DENIED');}
    $symbol=$f['symbol']??null;$market=is_string($symbol)?acts_live_fixture_market($symbol):null;
    if($market===null){return acts_live_preview_result('INVALID_INPUT');}
    $draft=$drafts[$market['quote']]??null;
    return ($draft===null?acts_live_preview_result('MISSING_DRAFT'):acts_live_preview_compare($draft,$f))+['symbol'=>$symbol,'quote'=>$market['quote']];
}
