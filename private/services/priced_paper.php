<?php
declare(strict_types=1);
require_once __DIR__ . '/market_data.php';
require_once __DIR__ . '/paper_wallet.php';
require_once __DIR__ . '/../models/priced_paper.php';

function acts_priced_market_policy(string $pair): ?array
{
    if (!acts_market_pair_valid($pair)) { return null; }
    return str_ends_with($pair,'_INR')
        ? ['quote'=>'INR','strategy'=>'DEMO_PAPER','opening'=>1000000,'exposure'=>'5000.00','daily_loss'=>'100.00']
        : ['quote'=>'USDT','strategy'=>'DEMO_PRICED_USDT','opening'=>100000,'exposure'=>'500.00','daily_loss'=>'20.00'];
}

function acts_priced_micros(mixed $value): ?int
{
    if (!is_string($value) || !preg_match('/\A(0|[1-9][0-9]{0,7})(?:\.([0-9]{1,12}))?\z/',$value,$m)) { return null; }
    $fraction=rtrim($m[2] ?? '','0');
    if (strlen($fraction)>6) { return null; }
    $micros=(int)$m[1]*1000000+(int)str_pad($fraction,6,'0');
    return $micros>0 ? $micros : null;
}

function acts_priced_paper_buy($db,array $session,int $strategy,string $pair,int $lots,string $key,
    ?callable $fixture=null,?int $fixtureNow=null): array
{
    return acts_priced_paper_trade($db,$session,$strategy,$pair,$lots,$key,'buy',$fixture,$fixtureNow);
}

function acts_priced_paper_trade($db,array $session,int $strategy,string $pair,int $lots,string $key,string $side,
    ?callable $fixture=null,?int $fixtureNow=null): array
{
    $deny=static fn(string $reason): array=>['filled'=>false,'reason'=>$reason,'live'=>false];
    $policy=acts_priced_market_policy($pair);
    if (!in_array($side,['buy','sell'],true) || $strategy<1 || $lots<1 || $lots>10000 || $policy===null || !preg_match('/\A[a-f0-9]{32}\z/',$key) ||
        !acts_can($db,$session,'strategy.enable')) { return $deny('INVALID_OR_UNAUTHORIZED'); }
    if (($fixture!==null || $fixtureNow!==null) && (PHP_SAPI!=='cli' || getenv('ACTS_ENV')!=='test')) {
        return $deny('INVALID_OR_UNAUTHORIZED');
    }
    $buy=$side==='buy';
    $quote=$policy['quote'];
    $owner=$session['acts_user_id'];
    $replay=static function(array $row) use ($pair,$strategy,$lots,$side,$deny): array {
        return $row['pair']===$pair && (int)$row['strategy_id']===$strategy && (int)$row['lots']===$lots && $row['side']===$side
            ? ['filled'=>true,'reason'=>'ALREADY_SIMULATED','id'=>(int)$row['id'],'live'=>false]
            : $deny('REQUEST_KEY_CONFLICT');
    };
    $prior=PricedFill($db,$owner,$key);
    if ($prior!==null) { return $replay($prior); }
    try { $market=acts_market_candles($pair,'1m',1,$fixture,$fixtureNow); }
    catch (Throwable $e) { return $deny('MARKET_UNAVAILABLE'); }
    $candle=$market['closed_candles'][0] ?? [];
    $close=acts_priced_micros($candle['close'] ?? null);
    if ($market['data_state']!=='fresh' || $close===null) { return $deny('MARKET_UNVERIFIED'); }
    // 1 lot = 0.0001 asset; round cash out up and cash in down to the smallest demo unit (0.01 INR/USDT).
    $amount=intdiv($close*$lots+($buy ? 99999999 : 0),100000000);
    if ($amount<1) { return $deny($quote==='INR' ? 'BELOW_ONE_PAISA' : 'BELOW_ONE_USDT_CENT'); }
    if ($amount>$policy['opening']) { return $deny('DEMO_CAP'); }
    $fee=intdiv($amount*10+9999,10000); // fictional 10 bps rounded up.
    mysqli_begin_transaction($db);
    try {
        $r=mysqli_execute_query($db,"SELECT status FROM app_risk_control WHERE user=0 AND control_key='paper_entries' FOR UPDATE");
        $stop=mysqli_fetch_assoc($r);
        if ($stop===null || (int)$stop['status']!==1 || !acts_paper_lock_identity($db,$owner) ||
            !acts_can($db,$session,'strategy.enable')) {
            mysqli_rollback($db); return $deny('STOPPED_OR_UNAUTHORIZED');
        }
        $prior=PricedFill($db,$owner,$key);
        if ($prior!==null) { mysqli_rollback($db); return $replay($prior); }
        $now=$fixtureNow ?? (int)floor(microtime(true)*1000);
        if ($now-$candle['open_time_ms']-60000>120000) { mysqli_rollback($db); return $deny('MARKET_UNVERIFIED'); }
        $r=mysqli_execute_query($db,"SELECT us.paper_max_notional FROM app_strategy s JOIN app_user_strategy us
            ON us.strategy_id=s.id AND us.user=? AND us.status=1
            WHERE s.id=? AND s.user=0 AND s.status=11 AND s.strategy_key=? AND s.quote_currency=? FOR UPDATE",
            [$owner,$strategy,$policy['strategy'],$quote]);
        $cfg=mysqli_fetch_assoc($r);
        if ($cfg===null) { mysqli_rollback($db); return $deny('STRATEGY_UNAPPROVED_OR_DISABLED'); }
        $w=PricedWallet($db,$owner,$pair,true);
        if ($w===null && !$buy) { mysqli_rollback($db); return $deny('INSUFFICIENT_PAPER_HOLDINGS'); }
        if ($w===null) {
            PricedWalletNew($db,['owner'=>$owner,'pair'=>$pair,'opening_cash'=>$policy['opening']]);
            $w=PricedWallet($db,$owner,$pair,true);
        }
        $r=mysqli_execute_query($db,"SELECT
            COALESCE(SUM(IF(side='buy',-CAST(notional_minor AS SIGNED)-CAST(fee_minor AS SIGNED),
                CAST(notional_minor AS SIGNED)-CAST(fee_minor AS SIGNED))),0) cash_delta,
            COALESCE(SUM(IF(side='buy',CAST(lots AS SIGNED),-CAST(lots AS SIGNED))),0) lots,
            COALESCE(SUM(IF(side='buy',CAST(notional_minor AS SIGNED)+fee_minor,
                -CAST(released_cost_minor AS SIGNED))),0) position_cost,
            COALESCE(SUM(CASE WHEN DATE(created)=UTC_DATE() THEN IF(side='buy',fee_minor,
                GREATEST(0,CAST(released_cost_minor AS SIGNED)+CAST(fee_minor AS SIGNED)-CAST(notional_minor AS SIGNED))) ELSE 0 END),0) day_loss
            FROM app_priced_fill WHERE user=? AND pair=? AND status=4",[$owner,$pair]);
        $book=mysqli_fetch_assoc($r);
        $cost=(int)$book['position_cost'];
        if ($w===null || (int)$w['cash_minor']!==$policy['opening']+(int)$book['cash_delta'] ||
            (int)$w['lots']!==(int)$book['lots'] || $cost<0 || $cost>4294967295 ||
            ((int)$w['lots']===0 && $cost!==0)) {
            mysqli_rollback($db); return $deny('PRICE_BOOK_MISMATCH');
        }
        $cash=(int)$w['cash_minor']; $held=(int)$w['lots'];
        if ($held>10000000 || ($held>0 && $close>intdiv(PHP_INT_MAX-99999999,$held))) {
            mysqli_rollback($db); return $deny('EXPOSURE_UNVERIFIED');
        }
        $exposure=intdiv($held*$close+99999999,100000000);
        if (!$buy && $lots>$held) { mysqli_rollback($db); return $deny('INSUFFICIENT_PAPER_HOLDINGS'); }
        // Weighted-average allocation: the final sell always releases all remaining cost.
        $released=$buy ? 0 : intdiv($cost*$lots,$held);
        $nextCash=$buy ? $cash-$amount-$fee : $cash+$amount-$fee;
        if ($nextCash>4294967295) { mysqli_rollback($db); return $deny('DEMO_CAP'); }
        $risk=acts_risk_evaluate(['mode'=>'paper','quote'=>$quote,'notional'=>acts_demo_amount($amount),
            'side'=>$side,'units'=>$lots],[
            'entries_open'=>true,'approved_version'=>true,'enabled_for_user'=>true,'market_state'=>'fresh','order_state_known'=>true,
            'quote'=>$quote,'paper_available'=>acts_demo_amount($cash),'estimated_fee'=>acts_demo_amount($fee),'owned_units'=>$held,
            'order_limit'=>$cfg['paper_max_notional'],'current_exposure'=>acts_demo_amount($exposure),'exposure_limit'=>$policy['exposure'],
            'daily_realized_loss'=>acts_demo_amount((int)$book['day_loss']+($buy ? $fee : max(0,$released+$fee-$amount))),'daily_loss_limit'=>$policy['daily_loss']]);
        if ($risk['decision']!=='PAPER_CHECKS_PASSED') { mysqli_rollback($db); return $deny($risk['reason']); }
        $id=PricedFillNew($db,['owner'=>$owner,'pair'=>$pair,'key'=>$key,'strategy'=>$strategy,'lots'=>$lots,
            'close'=>$close,'time'=>$candle['open_time_ms'],'observed'=>$market['fetched_at_ms'],'notional'=>$amount,'fee'=>$fee,
            'side'=>$side,'released_cost'=>$released]);
        if ($id<1 || !PricedWalletUpdate($db,['owner'=>$owner,'pair'=>$pair,'cash'=>$nextCash,'lots'=>$held+($buy ? $lots : -$lots)])) {
            throw new RuntimeException('Priced simulation state mismatch.');
        }
        mysqli_commit($db);
        return ['filled'=>true,'reason'=>'PRICED_PAPER_FILL','id'=>$id,'live'=>false];
    } catch (Throwable $e) {
        mysqli_rollback($db);
        return $deny('SIMULATOR_UNAVAILABLE');
    }
}
