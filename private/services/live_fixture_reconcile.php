<?php
declare(strict_types=1);
require_once __DIR__.'/live_fixture_risk.php';

/* Independent normalized synthetic fills and before/after total balances.
   Only quote-denominated fees are supported. Never updates the journal or authorizes placement. */
function acts_live_fixture_reconcile($db,int $owner,string $client,array $trades,array $before,array $after): array
{
    $deny=static fn(string $reason):array=>acts_live_fixture_result($reason);
    if (!acts_live_journal_fixture_allowed($db)||!acts_live_journal_owner_exists($db,$owner)) { return $deny('FIXTURE_ONLY'); }
    $intent=LiveOrderIntent($db,$owner,$client);
    if ($intent===null||$intent['recovery_state']!=='TERMINAL_NEEDS_LEDGER_REVIEW') { return $deny('TERMINAL_EVIDENCE_REQUIRED'); }
    try { $o=json_decode($intent['observation_json']??'',true,16,JSON_THROW_ON_ERROR); }
    catch (Throwable $e) { return $deny('INVALID_ORDER_EVIDENCE'); }
    $market=acts_live_fixture_market($intent['market']);
    $total=acts_live_contract_quantity($intent['total_quantity']);$limit=acts_live_contract_quantity($intent['price_per_unit']);
    if ($market===null||!is_array($o)||$total===null||$limit===null||($o['client_order_id']??null)!==$client||
        ($o['market']??null)!==$intent['market']||($o['side']??null)!==$intent['side']||
        ($o['total']??null)!==$total||($o['limit_price']??null)!==$limit||
        !is_string($o['remaining']??null)||preg_match('/\A[0-9]{24}\z/',$o['remaining'])!==1||
        !is_string($o['id']??null)||!in_array($o['status']??null,['filled','cancelled','partially_cancelled','rejected'],true)) {
        return $deny('INVALID_ORDER_EVIDENCE');
    }
    $wanted=acts_live_sub($total,$o['remaining']);
    if ($wanted===null||!array_is_list($trades)||count($trades)>1000) { return $deny('INVALID_TRADE_EVIDENCE'); }
    $seen=[];$quantity='0';$gross='0';$fees='0';
    foreach ($trades as $trade) {
        if (!is_array($trade)||!is_string($trade['trade_id']??null)||preg_match('/\A[1-9][0-9]{0,30}\z/',$trade['trade_id'])!==1||
            isset($seen[$trade['trade_id']])||($trade['order_id']??null)!==$o['id']||($trade['market']??null)!==$intent['market']||
            ($trade['side']??null)!==$intent['side']||($trade['fee_currency']??null)!==$market['quote']) { return $deny('TRADE_IDENTITY_OR_FEE_CURRENCY'); }
        $seen[$trade['trade_id']]=true;
        $q=acts_live_contract_quantity($trade['quantity']??null);$p=acts_live_contract_quantity($trade['price']??null);
        $f=acts_live_contract_quantity($trade['fee']??null);
        if ($q===null||$p===null||$f===null||acts_live_u($q)==='0'||acts_live_u($p)==='0'||
            ($intent['side']==='buy'?acts_live_cmp($p,$limit)>0:acts_live_cmp($p,$limit)<0)) { return $deny('TRADE_AMOUNT_OR_LIMIT'); }
        $quantity=acts_live_add($quantity,$q);$gross=acts_live_add($gross,acts_live_mul($q,$p));$fees=acts_live_add($fees,acts_live_q16($f));
    }
    if (acts_live_cmp($quantity,$wanted)!==0||acts_live_cmp($fees,$gross)>0) { return $deny('FILL_OR_FEE_MISMATCH'); }
    if (($before['isolated']??null)!==true||($after['isolated']??null)!==true||
        !is_int($before['as_of_ms']??null)||!is_int($after['as_of_ms']??null)||!is_int($o['updated_at']??null)||
        $before['as_of_ms']>=$o['updated_at']||$after['as_of_ms']<$o['updated_at']) { return $deny('BALANCE_WINDOW_UNVERIFIED'); }
    $b=[];$a=[];
    foreach (['before'=>$before,'after'=>$after] as $name=>$row) {
        if (($row['verified']??null)!==true||($row['owner']??null)!==$owner||
            ($row['base_currency']??null)!==$market['base']||($row['quote_currency']??null)!==$market['quote']) { return $deny('BALANCE_IDENTITY'); }
        $base=acts_live_contract_quantity($row['base_total']??null);$quote=acts_live_contract_quantity($row['quote_total']??null);
        if ($base===null||$quote===null) { return $deny('BALANCE_AMOUNT'); }
        if ($name==='before') { $b=[$base,acts_live_q16($quote)]; } else { $a=[$base,acts_live_q16($quote)]; }
    }
    if ($intent['side']==='buy') {
        $base=acts_live_add($b[0],$quantity);$quote=acts_live_sub($b[1],acts_live_add($gross,$fees));
    } else {
        $base=acts_live_sub($b[0],$quantity);$quote=acts_live_add($b[1],acts_live_sub($gross,$fees));
    }
    if ($base===null||$quote===null||acts_live_cmp($base,$a[0])!==0||acts_live_cmp($quote,$a[1])!==0) { return $deny('BALANCE_DELTA_MISMATCH'); }
    return acts_live_fixture_result('TRADES_FEES_BALANCES_MATCHED_FIXTURE_ONLY',true);
}
