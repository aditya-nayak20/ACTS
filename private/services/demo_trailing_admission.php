<?php
declare(strict_types=1);
require_once __DIR__.'/demo_trailing_preview.php';

// A historical binding identifies one exact append-only sample and its
// source, with arithmetic independently checked. Current admission below
// additionally replays the complete chain and compares independent head.
function acts_demo_trailing_sample_binding($db,int $owner,string $provider,string $symbol,string $digest,array $observation,array $o,array $v,int $seq):?array
{
    if($seq<1||$v['state']!=='HOLD_THRESHOLD_NOT_REACHED'){return null;}
    $lot=$o['lot'];$rule=$lot['frozen_rule']['trailing']??null;
    if($rule===null||$rule['trailing_bps']<1){return null;}
    $s=DemoTrailingSample($db,$lot['buy_order_id'],$seq);
    if($s===null||(int)$s['user']!==$owner||(int)$s['by']!==$owner||(int)$s['status']!==1||$s['provider']!==$provider||
        $s['symbol']!==$symbol||$s['key_digest']!==$digest||(int)$s['observation_id']!==(int)$observation['id']||
        !hash_equals($s['evidence_sha256'],hash('sha256',$s['evidence_body']))){return null;}
    $x=json_decode($s['evidence_body'],true,32,JSON_THROW_ON_ERROR);
    $price=acts_live_u(acts_demo_fill_units($v['limit_price']));$peak=$s['peak_price_units'];
    if(!preg_match('/\A[1-9][0-9]{0,23}\z/',$peak)||acts_live_cmp($peak,$price)<0){return null;}
    $threshold=acts_live_mul($peak,(string)(10000-$rule['trailing_bps']));
    if(($x['version']??null)!=='demo_trailing_sample_v1'||($x['owner']??null)!==$owner||($x['provider']??null)!==$provider||
        ($x['symbol']??null)!==$symbol||($x['key_digest']??null)!==$digest||($x['buy_order_id']??null)!==$lot['buy_order_id']||
        ($x['source_fill_sha256']??null)!==$lot['source_fill_sha256']||($x['frozen_rule']??null)!==$lot['frozen_rule']||
        ($x['opening_sha256']??null)!==$o['opening_sha256']||($x['history_sha256']??null)!==$o['history_sha256']||
        ($x['sequence']??null)!==$seq||($x['observation_id']??null)!==(int)$observation['id']||($x['observation_sha256']??null)!==$observation['evidence_sha256']||
        ($x['price_units']??null)!==$price||($x['peak_price_units']??null)!==$peak||($x['threshold_scaled_units']??null)!==$threshold||
        ($x['decision']??null)!=='TRAILING_THRESHOLD'||acts_live_cmp(acts_live_mul($price,'10000'),$threshold)>0||
        !is_int($x['recorded_ms']??null)||$x['recorded_ms']<$o['book_ms']){return null;}
    $first=DemoTrailingSample($db,$lot['buy_order_id'],1);
    if($first===null||!hash_equals($first['evidence_sha256'],hash('sha256',$first['evidence_body']))){return null;}
    return ['sample_id'=>(int)$s['id'],'sequence'=>$seq,'sample_sha256'=>$s['evidence_sha256'],'first_sha256'=>$first['evidence_sha256'],
        'peak_price_units'=>$peak,'threshold_scaled_units'=>$threshold,'recorded_ms'=>$x['recorded_ms'],'rule'=>$rule];
}
function acts_demo_trailing_current_binding($db,int $owner,string $provider,string $symbol,string $digest,array $observation,array $o,array $v):?array
{
    $lot=$o['lot'];$rule=$lot['frozen_rule']['trailing']??null;
    if($v['state']!=='HOLD_THRESHOLD_NOT_REACHED'||$rule===null||$rule['trailing_bps']<1){return null;}
    $rules=acts_demo_trailing_rule_chain($db,$owner,$provider,$symbol);
    if($rules===null||($rules['events'][$rule['rule_id']]??null)!==$rule){return null;}
    $base=DemoWalletBaseline($db,$owner,$provider,$digest);
    if($base===null||$base['evidence_sha256']!==$o['opening_sha256']){return null;}
    $h=acts_demo_wallet_history($db,$owner,$provider,$digest,$base,true,$symbol,true);
    if($h['state']!=='EXPECTED_BALANCES_VERIFIED'||$h['history_sha256']!==$o['history_sha256']||
        acts_demo_wallet_compare($h['expected'],$o['balances'])!==[]){return null;}
    $chain=acts_demo_trailing_sample_chain($db,$owner,$provider,$symbol,$digest,$lot,$base,$h);
    if($chain===null||$chain['count']<1||$chain['last_observation']!==(int)$observation['id']){return null;}
    $b=acts_demo_trailing_sample_binding($db,$owner,$provider,$symbol,$digest,$observation,$o,$v,$chain['count']);
    return $b!==null&&$b['sample_sha256']===$chain['last_sha256']&&$b['first_sha256']===$chain['first_sha256']&&
        $b['peak_price_units']===$chain['peak']?$b:null;
}
function acts_demo_trailing_binding_continues(array $old,array $new):bool
{
    return $new['sequence']>$old['sequence']&&$new['recorded_ms']>$old['recorded_ms']&&
        $new['first_sha256']===$old['first_sha256']&&$new['rule']===$old['rule']&&
        $new['peak_price_units']===$old['peak_price_units']&&$new['threshold_scaled_units']===$old['threshold_scaled_units'];
}
// After atomic journal insertion, own pending row prevents full wallet
// replay. Still require exact sample and independent head unchanged under
// the same provider lock; full replay was performed before the insert.
function acts_demo_trailing_head_still_matches($db,int $owner,string $provider,string $symbol,string $digest,int $buy,array $binding):bool
{
    $head=DemoTrailingHead($db,$buy);$s=DemoTrailingSample($db,$buy,$binding['sequence']);
    return $head!==null&&$s!==null&&(int)$head['status']===1&&(int)$head['user']===$owner&&(int)$head['by']===$owner&&
        $head['provider']===$provider&&$head['symbol']===$symbol&&$head['key_digest']===$digest&&
        (int)$head['sample_count']===$binding['sequence']&&$head['first_sha256']===$binding['first_sha256']&&
        $head['last_sha256']===$binding['sample_sha256']&&$head['peak_price_units']===$binding['peak_price_units']&&
        (int)$s['id']===$binding['sample_id']&&$s['evidence_sha256']===$binding['sample_sha256']&&
        hash_equals($s['evidence_sha256'],hash('sha256',$s['evidence_body']));
}
