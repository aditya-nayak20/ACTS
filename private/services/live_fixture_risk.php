<?php
declare(strict_types=1);
require_once __DIR__.'/live_order_journal.php';

// Exact unsigned decimal-unit arithmetic for offline evidence; no float money calculations.
function acts_live_u(string $n): string { return ltrim($n,'0')?:'0'; }
function acts_live_cmp(string $a,string $b): int
{
    $a=acts_live_u($a);$b=acts_live_u($b);
    return strlen($a)<=>strlen($b) ?: strcmp($a,$b);
}
function acts_live_add(string $a,string $b): string
{
    $i=strlen($a)-1;$j=strlen($b)-1;$carry=0;$out='';
    while ($i>=0||$j>=0||$carry) {
        $v=($i>=0?(int)$a[$i--]:0)+($j>=0?(int)$b[$j--]:0)+$carry;
        $out=(string)($v%10).$out;$carry=intdiv($v,10);
    }
    return acts_live_u($out);
}
function acts_live_sub(string $a,string $b): ?string
{
    if (acts_live_cmp($a,$b)<0) { return null; }
    $i=strlen($a)-1;$j=strlen($b)-1;$borrow=0;$out='';
    while ($i>=0) {
        $v=(int)$a[$i--]-($j>=0?(int)$b[$j--]:0)-$borrow;
        $borrow=$v<0?1:0;$out=(string)($v+10*$borrow).$out;
    }
    return acts_live_u($out);
}
function acts_live_mul(string $a,string $b): string
{
    $a=acts_live_u($a);$b=acts_live_u($b);
    $out=array_fill(0,strlen($a)+strlen($b),0);
    for ($i=strlen($a)-1;$i>=0;$i--) {
        for ($j=strlen($b)-1;$j>=0;$j--) { $out[$i+$j+1]+=(int)$a[$i]*(int)$b[$j]; }
    }
    for ($i=count($out)-1;$i>0;$i--) { $out[$i-1]+=intdiv($out[$i],10);$out[$i]%=10; }
    return acts_live_u(implode('',$out));
}
function acts_live_q16(string $u8): string { return acts_live_u($u8.'00000000'); }
function acts_live_fixture_market(string $market): ?array
{
    if (preg_match('/\A([A-Z0-9]{2,30})(INR|USDT)\z/',$market,$m)!==1||$m[1]===$m[2]) { return null; }
    return ['base'=>$m[1],'quote'=>$m[2]];
}
function acts_live_fixture_result(string $reason,bool $matched=false): array
{
    return ['state'=>$matched?'FIXTURE_CHECK_PASSED':'REVIEW_REQUIRED','reason'=>$reason,'matched'=>$matched,
        'execution_allowed'=>false,'retry_allowed'=>false,'live'=>false];
}
function acts_live_fixture_risk($db,int $owner,array $intent,array $rules,array $snapshot,int $now): array
{
    $deny=static fn(string $reason):array=>acts_live_fixture_result($reason);
    if (!acts_live_journal_fixture_allowed($db)||!acts_live_journal_owner_exists($db,$owner)) { return $deny('FIXTURE_ONLY'); }
    $market=acts_live_fixture_market(is_string($intent['market']??null)?$intent['market']:'');
    $q=acts_live_contract_quantity($intent['total_quantity']??null);$p=acts_live_contract_quantity($intent['price_per_unit']??null);
    if ($market===null||$q===null||$p===null||acts_live_u($q)==='0'||acts_live_u($p)==='0'||
        !in_array($intent['side']??null,['buy','sell'],true)||!acts_live_contract_client_id($intent['client_order_id']??null)) { return $deny('INVALID_INTENT'); }
    if (($rules['approved']??null)!==true||($rules['emergency_stop']??null)!==false||
        ($rules['quote']??null)!==$market['quote']) { return $deny('RULES_BLOCKED'); }
    if (($snapshot['verified']??null)!==true||($snapshot['owner']??null)!==$owner||
        ($snapshot['market']??null)!==$intent['market']||!is_int($snapshot['as_of_ms']??null)||
        $snapshot['as_of_ms']>$now||$now-$snapshot['as_of_ms']>30000) { return $deny('STALE_OR_UNVERIFIED_ACCOUNT'); }
    // A fixture without independent resolution is never safe to repeat. This does not clear any journal state.
    $pending=(int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT COUNT(*) FROM app_live_order_intent WHERE user=? AND status=1',[$owner]))[0];
    if ($pending>0) { return $deny('UNRESOLVED_JOURNAL'); }
    $r=[];$s=[];
    foreach (['max_order_quote','max_exposure_quote','max_daily_loss','max_fee_quote'] as $name) {
        $r[$name]=acts_live_contract_quantity($rules[$name]??null);
        if ($r[$name]===null||acts_live_u($r[$name])==='0') { return $deny('INVALID_RISK_LIMIT'); }
    }
    foreach (['available_base','available_quote','exposure_quote','daily_loss_quote'] as $name) {
        $s[$name]=acts_live_contract_quantity($snapshot[$name]??null);
        if ($s[$name]===null) { return $deny('INVALID_BALANCE_EVIDENCE'); }
    }
    $notional=acts_live_mul($q,$p);$withFee=acts_live_add($notional,acts_live_q16($r['max_fee_quote']));
    if (acts_live_cmp($withFee,acts_live_q16($r['max_order_quote']))>0) { return $deny('ORDER_LIMIT'); }
    if (acts_live_cmp($s['daily_loss_quote'],$r['max_daily_loss'])>=0) { return $deny('DAILY_LOSS_LIMIT'); }
    if ($intent['side']==='buy') {
        if (acts_live_cmp(acts_live_add(acts_live_q16($s['exposure_quote']),$withFee),acts_live_q16($r['max_exposure_quote']))>0) {
            return $deny('EXPOSURE_LIMIT');
        }
        if (acts_live_cmp($withFee,acts_live_q16($s['available_quote']))>0) { return $deny('INSUFFICIENT_QUOTE'); }
    } elseif (acts_live_cmp($q,$s['available_base'])>0||acts_live_cmp($notional,acts_live_q16($r['max_fee_quote']))<=0) {
        return $deny('INSUFFICIENT_BASE_OR_FEE');
    }
    return acts_live_fixture_result('LIMITS_MATCHED_FIXTURE_ONLY',true);
}
