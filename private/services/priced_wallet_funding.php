<?php
declare(strict_types=1);
require_once __DIR__.'/priced_funding_identity.php';
require_once __DIR__.'/../models/priced_wallet_funding.php';
require_once __DIR__.'/../models/user.php';
require_once __DIR__.'/rbac.php';

/* Replay exact, fee-inclusive priced fills in ledger ID order. This is a
 * bounded audit, never an opening receipt or an execution authorization. */
function acts_priced_funding_replay(array $wallet,array $fills,int $opening): bool
{
    if ($opening<1||$opening>4294967295||!array_is_list($fills)||count($fills)>5000) { return false; }
    $owner=acts_priced_funding_int($wallet['user']??null,1,PHP_INT_MAX);
    $pair=$wallet['pair']??null;
    $created=acts_priced_funding_int($wallet['wallet_created_at']??null,1,PHP_INT_MAX);
    $expectedCash=acts_priced_funding_int($wallet['cash_minor']??null,0,4294967295);
    $expectedLots=acts_priced_funding_int($wallet['lots']??null,0,10000000);
    if ($owner===null||!is_string($pair)||!acts_market_pair_valid($pair)||$created===null||$expectedCash===null||$expectedLots===null) { return false; }
    $cash=$opening;$held=0;$cost=0;$lastId=0;$lastCreated=$created;
    foreach ($fills as $fill) {
        if (!is_array($fill)) { return false; }
        $id=acts_priced_funding_int($fill['id']??null,1,PHP_INT_MAX);
        $stamp=acts_priced_funding_int($fill['created_at']??null,1,PHP_INT_MAX);
        $lots=acts_priced_funding_int($fill['lots']??null,1,10000);
        $price=acts_priced_funding_int($fill['close_micros']??null,1,99999999999999);
        $amount=acts_priced_funding_int($fill['notional_minor']??null,1,4294967295);
        $fee=acts_priced_funding_int($fill['fee_minor']??null,1,4294967295);
        $released=acts_priced_funding_int($fill['released_cost_minor']??null,0,4294967295);
        $side=$fill['side']??null;
        if ($id===null||$id<=$lastId||$stamp===null||$stamp<$lastCreated||$lots===null||$price===null||
            $amount===null||$fee===null||$released===null||!in_array($side,['buy','sell'],true)||
            acts_priced_funding_int($fill['user']??null,1,PHP_INT_MAX)!==$owner||($fill['pair']??null)!==$pair||
            acts_priced_funding_int($fill['status']??null,4,4)!==4) { return false; }
        $buy=$side==='buy';
        if ($amount!==intdiv($price*$lots+($buy?99999999:0),100000000)||$fee!==intdiv($amount*10+9999,10000)) { return false; }
        if ($buy) {
            if ($released!==0||$cash<$amount+$fee) { return false; }
            $cash-=$amount+$fee;$held+=$lots;$cost+=$amount+$fee;
        } else {
            if ($lots>$held||$held<1||$released!==intdiv($cost*$lots,$held)) { return false; }
            $cash+=$amount-$fee;$held-=$lots;$cost-=$released;
        }
        if ($cash<0||$cash>4294967295||$held<0||$held>10000000||$cost<0||$cost>4294967295||
            ($held===0&&$cost!==0)) { return false; }
        $lastId=$id;$lastCreated=$stamp;
    }
    return $cash===$expectedCash&&$held===$expectedLots;
}

function acts_priced_funding_evidence(array $wallet,array $fills): array
{
    $result=static fn(string $state,?int $opening=null):array=>['state'=>$state,'opening_minor'=>$opening,
        'fills_checked'=>count($fills),'execution_allowed'=>false,'live'=>false];
    $owner=acts_priced_funding_int($wallet['user']??null,1,PHP_INT_MAX);
    $id=acts_priced_funding_int($wallet['wallet_id']??null,1,PHP_INT_MAX);
    $created=acts_priced_funding_int($wallet['wallet_created_at']??null,1,PHP_INT_MAX);
    $pair=$wallet['pair']??null;
    if ($owner===null||$id===null||$created===null||!is_string($pair)||!acts_market_pair_valid($pair)) { return $result('WALLET_IDENTITY_UNVERIFIED'); }
    $quote=str_ends_with($pair,'_INR')?'INR':'USDT';
    if (($wallet['receipt_wallet_id']??null)===null) {
        foreach (['receipt_user','receipt_status','receipt_pair','receipt_quote','opening_minor','receipt_created_at','receipt_sha256'] as $k) {
            if (($wallet[$k]??null)!==null) { return $result('OPENING_RECEIPT_MISMATCH'); }
        }
        // Historical contract for diagnosis ONLY. A mathematically reconciled
        // legacy wallet is not proof that funds were recorded at its creation.
        // No amount is exposed as attested and never infer/backfill a receipt.
        $historical=$quote==='INR'?1000000:100000;
        return $result(acts_priced_funding_replay($wallet,$fills,$historical)?
            'UNATTESTED_HISTORY_MATCHES_LEGACY_POLICY':'UNATTESTED_HISTORY_REVIEW_REQUIRED');
    }
    $opening=acts_priced_funding_int($wallet['opening_minor']??null,1,4294967295);
    if (acts_priced_funding_int($wallet['receipt_wallet_id'],1,PHP_INT_MAX)!==$id||
        acts_priced_funding_int($wallet['receipt_user']??null,1,PHP_INT_MAX)!==$owner||
        acts_priced_funding_int($wallet['receipt_status']??null,1,1)!==1||($wallet['receipt_pair']??null)!==$pair||
        ($wallet['receipt_quote']??null)!==$quote||acts_priced_funding_int($wallet['receipt_created_at']??null,1,PHP_INT_MAX)!==$created||
        $opening===null||($sha=acts_priced_funding_digest($owner,$id,$pair,$quote,$opening,$created))===null||
        !is_string($wallet['receipt_sha256']??null)||!hash_equals($sha,$wallet['receipt_sha256'])) { return $result('OPENING_RECEIPT_MISMATCH'); }
    if (!acts_priced_funding_replay($wallet,$fills,$opening)) { return $result('RECORDED_OPENING_LEDGER_MISMATCH'); }
    return $result('RECORDED_OPENING_RECONCILED',$opening);
}

/* Private read-only account audit; caller must be signed-in owner or local CLI.
 * No writes, credentials, network, order, transfer or drawdown enforcement.
 * Fixed synthetic-wallet history is explicitly outside this priced-wallet report. */
function acts_priced_funding_report($db,int $owner,?array $session=null): array
{
    if ($owner<1||($session===null&&PHP_SAPI!=='cli')) { throw new InvalidArgumentException('Access denied.'); }
    mysqli_query($db,'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    mysqli_begin_transaction($db,MYSQLI_TRANS_START_READ_ONLY|MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
    try {
        if (($session!==null&&(($session['acts_user_id']??null)!==$owner||!acts_can($db,$session,'strategy.enable')))||User($db,$owner)===null) {
            throw new InvalidArgumentException('Access denied.');
        }
        $rows=PricedWalletFundings($db,['owner'=>$owner]);
        $fills=mysqli_fetch_all(mysqli_execute_query($db,'SELECT id,user,pair,status,created_at,side,lots,close_micros,
            notional_minor,fee_minor,released_cost_minor FROM app_priced_fill WHERE user=? ORDER BY id LIMIT 5001',[$owner]),MYSQLI_ASSOC);
        $issues=[];$scopes=[];
        if (count($rows)>50||count($fills)>5000) {
            $issues[]='AUDIT_LIMIT_EXCEEDED';
        } else {
            $byPair=[];foreach ($fills as $f) { $byPair[$f['pair']][]=$f; }
            foreach ($rows as $row) {
                $pair=$row['pair'];
                $scopes[]=['pair'=>$pair]+acts_priced_funding_evidence($row,$byPair[$pair]??[]);
                unset($byPair[$pair]);
            }
            if ($byPair!==[]) { $issues[]='FILLS_WITHOUT_ACTIVE_WALLET'; }
            $orphan=mysqli_fetch_row(mysqli_execute_query($db,"SELECT EXISTS(SELECT 1 FROM app_priced_wallet_funding r
                WHERE r.user=? AND NOT EXISTS(SELECT 1 FROM app_priced_wallet w WHERE w.id=r.wallet_id
                AND w.user=r.user AND w.status=1 AND w.pair=r.pair))",[$owner]));
            if ((int)($orphan[0]??1)!==0) { $issues[]='FUNDING_RECEIPT_WITHOUT_ACTIVE_WALLET'; }
        }
        mysqli_commit($db);
        $review=$issues!==[]||array_filter($scopes,static fn(array $r):bool=>$r['state']!=='RECORDED_OPENING_RECONCILED')!==[];
        return ['state'=>$review?'REVIEW_REQUIRED':($scopes===[]?'NO_PRICED_WALLETS':'RECORDED_AND_RECONCILED'),
            'wallets'=>$scopes,'issues'=>$issues,'scope'=>'PRICED_PAPER_ONLY','drawdown_enforced'=>false,
            'execution_allowed'=>false,'live'=>false];
    } catch (Throwable $e) { mysqli_rollback($db);throw $e; }
}
