<?php
declare(strict_types=1);
require_once __DIR__ . '/market_data.php';
require_once __DIR__ . '/priced_funding_setting.php';
require_once __DIR__ . '/paper_wallet.php';
require_once __DIR__ . '/../models/priced_paper.php';
require_once __DIR__ . '/../models/priced_order.php';
require_once __DIR__ . '/../models/auto_paper.php';
require_once __DIR__ . '/../models/auto_paper_event.php';
require_once __DIR__ . '/auto_feed_gate.php';
require_once __DIR__ . '/auto_paper_exit.php';
require_once __DIR__ . '/strategy_signal_rule.php';

function acts_priced_market_policy(string $pair): ?array
{
    if (!acts_market_pair_valid($pair)) { return null; }
    return acts_paper_quote_policy(str_ends_with($pair,'_INR') ? 'INR' : 'USDT');
}

function acts_priced_wallet_snapshot_issues(array $row,array $policy): array
{
    $cash=(int)$row['cash_minor']; $lots=(int)$row['lots'];
    $heldCash=(int)$row['cash_held']; $heldLots=(int)$row['lots_held'];
    $issues=[];
    if (($principal=acts_priced_wallet_opening($row))===null||$cash!==$principal+(int)$row['cash_delta']) { $issues[]='CASH_MISMATCH'; }
    if ($lots!==(int)$row['filled_lots']) { $issues[]='HOLDINGS_MISMATCH'; }
    if ($heldCash<0 || $heldCash>$cash || $heldLots<0 || $heldLots>$lots) { $issues[]='RESERVATION_MISMATCH'; }
    return $issues;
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

function acts_priced_order_holds($db,int $owner,string $pair): array
{
    $active=ACTS_PAPER_ORDER_ACTIVE;
    $r=mysqli_execute_query($db,"SELECT
        COALESCE(SUM(IF(side='buy',remaining_lots*hold_per_lot,0)),0) cash_held,
        COALESCE(SUM(IF(side='buy',remaining_lots,0)),0) buy_lots,
        COALESCE(SUM(IF(side='sell',remaining_lots,0)),0) sell_lots
        FROM app_priced_order WHERE user=? AND pair=? AND $active",[$owner,$pair]);
    return mysqli_fetch_assoc($r);
}

function acts_priced_order_fill($db,array $session,int $id,int $lots,string $key,
    ?callable $fixture=null,?int $fixtureNow=null): array
{
    if ($id<1 || !acts_can($db,$session,'strategy.enable')) {
        return ['filled'=>false,'reason'=>'ORDER_UNAVAILABLE','live'=>false];
    }
    $row=PricedOrder($db,$session['acts_user_id'],$id);
    return $row===null ? ['filled'=>false,'reason'=>'ORDER_UNAVAILABLE','live'=>false]
        : acts_priced_paper_trade($db,$session,(int)$row['strategy_id'],$row['pair'],$lots,$key,$row['side'],
            $fixture,$fixtureNow,$id);
}

function acts_priced_order_cancel($db,array $session,int $id): bool
{
    if ($id<1 || !acts_can($db,$session,'strategy.enable')) { return false; }
    $owner=$session['acts_user_id'];
    mysqli_begin_transaction($db);
    try {
        if (!acts_paper_lock_identity($db,$owner) || !acts_can($db,$session,'strategy.enable')) {
            mysqli_rollback($db); return false;
        }
        $order=PricedOrder($db,$owner,$id,true);
        // Releasing an open reservation is allowed even while execution is paused.
        if ($order===null || ((int)$order['status']!==6 && !PricedOrderStat($db,$id,6,$owner))) {
            mysqli_rollback($db); return false;
        }
        mysqli_commit($db);
        return true;
    } catch (Throwable $e) {
        mysqli_rollback($db);
        return false;
    }
}

function acts_priced_order_sweep($db): array
{
    if (PHP_SAPI!=='cli' || !in_array(getenv('ACTS_ENV'),['local','test'],true)) {
        throw new RuntimeException('Paper expiry sweep is CLI only.');
    }
    $expired=0;
    $rows=PricedOrders($db,['expire_due'=>true]);
    foreach ($rows as $row) {
        if (PricedOrderStat($db,(int)$row['id'],6,(int)$row['user'],true)) { $expired++; }
    }
    return ['checked'=>count($rows),'expired'=>$expired,'live'=>false];
}

function acts_priced_paper_trade($db,array $session,int $strategy,string $pair,int $lots,string $key,string $side,
    ?callable $fixture=null,?int $fixtureNow=null,?int $orderId=null,bool $reserve=false,?array $auto=null,int $ttl=60): array
{
    $deny=static fn(string $reason): array=>['filled'=>false,'reason'=>$reason,'live'=>false];
    $policy=acts_priced_market_policy($pair);
    if (($reserve && !in_array($ttl,[15,60,240],true)) || ($orderId!==null && ($orderId<1 || $reserve)) || !in_array($side,['buy','sell'],true) || $strategy<1 || $lots<1 || $lots>10000 || $policy===null || !preg_match('/\A[a-f0-9]{32}\z/',$key) ||
        !acts_can($db,$session,'strategy.enable')) { return $deny('INVALID_OR_UNAUTHORIZED'); }
    if (($fixture!==null || $fixtureNow!==null) && (PHP_SAPI!=='cli' || getenv('ACTS_ENV')!=='test')) {
        return $deny('INVALID_OR_UNAUTHORIZED');
    }
    $autoId=$auto['id']??null;
    $exit=$auto['exit']??null;
    if ($exit!==null && (!in_array($exit,['STOP_LOSS_THRESHOLD','TAKE_PROFIT_THRESHOLD'],true) || $side!=='sell')) { return $deny('AUTO_EXIT_INVALID'); }
    if ($auto!==null && (PHP_SAPI!=='cli' || getenv('ACTS_ENABLE_PAPER_AUTOMATION')!=='1' ||
        !in_array(getenv('ACTS_ENV'),['local','test'],true) || $orderId!==null || $reserve || $lots!==1 ||
        !is_int($autoId) || $autoId<1 || !is_int($auto['candle']??null) || !is_int($auto['close']??null) ||
        !is_array($auto['rule']??null) || acts_strategy_signal_rule($auto['rule'])===null)) {
        return $deny('AUTO_DISABLED_OR_INVALID');
    }
    $buy=$side==='buy';
    $quote=$policy['quote'];
    $owner=$session['acts_user_id'];
    $reserveReplay=static function(array $row) use ($pair,$strategy,$lots,$side,$reserve,$ttl,$deny): array {
        return $reserve && $row['pair']===$pair && (int)$row['strategy_id']===$strategy &&
            (int)$row['lots']===$lots && $row['side']===$side && (int)$row['ttl_minutes']===$ttl
            ? ['accepted'=>true,'filled'=>false,'reason'=>'ALREADY_RESERVED','id'=>(int)$row['id'],'live'=>false]
            : $deny('REQUEST_KEY_CONFLICT');
    };
    $replay=static function(array $row) use ($pair,$strategy,$lots,$side,$orderId,$reserve,$autoId,$deny): array {
        return !$reserve && $row['pair']===$pair && (int)$row['strategy_id']===$strategy && (int)$row['lots']===$lots &&
            $row['side']===$side && ($row['priced_order_id']===null ? null : (int)$row['priced_order_id'])===$orderId &&
            ($row['auto_plan_id']===null ? null : (int)$row['auto_plan_id'])===$autoId
            ? ['filled'=>true,'reason'=>'ALREADY_SIMULATED','id'=>(int)$row['id'],'live'=>false]
            : $deny('REQUEST_KEY_CONFLICT');
    };
    $reserved=PricedOrder($db,$owner,$key);
    if ($reserved!==null) { return $reserveReplay($reserved); }
    $prior=PricedFill($db,$owner,$key);
    if ($prior!==null) { return $replay($prior); }
    try { $market=acts_market_candles($pair,'1m',1,$fixture,$fixtureNow); }
    catch (Throwable $e) { return $deny('MARKET_UNAVAILABLE'); }
    $candle=$market['closed_candles'][0] ?? [];
    $close=acts_priced_micros($candle['close'] ?? null);
    if ($market['data_state']!=='fresh' || $close===null) { return $deny('MARKET_UNVERIFIED'); }
    if ($auto!==null && ($candle['open_time_ms']!==$auto['candle'] || $close!==$auto['close'])) {
        return $deny('AUTO_SIGNAL_PRICE_CHANGED');
    }
    // 1 lot = 0.0001 asset; round cash out up and cash in down to the smallest demo unit (0.01 INR/USDT).
    $amount=intdiv($close*$lots+($buy ? 99999999 : 0),100000000);
    if ($amount<1) { return $deny($quote==='INR' ? 'BELOW_ONE_PAISA' : 'BELOW_ONE_USDT_CENT'); }
    $fee=intdiv($amount*10+9999,10000); // fictional 10 bps rounded up.
    // A caller's session-level isolation must not weaken the historical
    // evidence view held under the settlement control and owner locks.
    mysqli_query($db,'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    mysqli_begin_transaction($db);
    try {
        $r=mysqli_execute_query($db,"SELECT status FROM app_risk_control WHERE user=0 AND control_key='paper_entries' FOR UPDATE");
        $stop=mysqli_fetch_assoc($r);
        if ($stop===null || (int)$stop['status']!==1 || !acts_paper_lock_identity($db,$owner) ||
            !acts_can($db,$session,'strategy.enable')) {
            mysqli_rollback($db); return $deny('STOPPED_OR_UNAUTHORIZED');
        }
        $reserved=PricedOrder($db,$owner,$key,true);
        if ($reserved!==null) { mysqli_rollback($db); return $reserveReplay($reserved); }
        $prior=PricedFill($db,$owner,$key);
        if ($prior!==null) { mysqli_rollback($db); return $replay($prior); }
        $now=$fixtureNow ?? (int)floor(microtime(true)*1000);
        if ($now-$candle['open_time_ms']-60000>120000) { mysqli_rollback($db); return $deny('MARKET_UNVERIFIED'); }
        $r=mysqli_execute_query($db,"SELECT LEAST(us.paper_max_notional,COALESCE(s.version_max_notional,us.paper_max_notional)) AS paper_max_notional,s.auto_paper_allowed,s.signal_rule,s.signal_min_move_bps FROM app_strategy s JOIN app_user_strategy us
            ON us.strategy_id=s.id AND us.user=? AND us.status=1
            WHERE s.id=? AND s.user=0 AND s.status=11 AND s.strategy_key=? AND s.quote_currency=? FOR UPDATE",
            [$owner,$strategy,$policy['strategy'],$quote]);
        $cfg=mysqli_fetch_assoc($r);
        if ($cfg===null) { mysqli_rollback($db); return $deny('STRATEGY_UNAPPROVED_OR_DISABLED'); }
        if ($auto!==null) {
            if (acts_strategy_signal_rule($cfg)!==$auto['rule']) { mysqli_rollback($db); return $deny('AUTO_RULE_CHANGED'); }
            $feedBlock=acts_auto_feed_reason($db,$pair,$now,true);
            if ($feedBlock!==null) { mysqli_rollback($db); return $deny($feedBlock); }
            $plan=AutoPaperPlan($db,$autoId,$owner,true);
            if ((int)$cfg['auto_paper_allowed']!==1 || $plan===null || (int)$plan['status']!==1 ||
                (int)$plan['strategy_id']!==$strategy || $plan['pair']!==$pair) {
                mysqli_rollback($db); return $deny('AUTO_NOT_APPROVED_OR_OPTED_IN');
            }
        }
        $order=$orderId===null ? null : PricedOrder($db,$owner,$orderId,true);
        if ($orderId!==null) {
            if ($order!==null && ($order['expired_ms']!==null || ((int)$order['status']===3 && (int)$order['due']===1))) {
                mysqli_rollback($db); return $deny('ORDER_EXPIRED');
            }
            if ($order===null || (int)$order['status']!==3 || $lots>(int)$order['remaining_lots'] ||
                $order['pair']!==$pair || $order['side']!==$side || (int)$order['strategy_id']!==$strategy) {
                mysqli_rollback($db); return $deny('ORDER_NOT_OPEN_OR_QUANTITY_EXCEEDED');
            }
            $limit=(int)$order['limit_micros'];
            if (($buy && $close>$limit) || (!$buy && $close<$limit)) {
                mysqli_rollback($db); return $deny('OUTSIDE_RESERVED_PRICE');
            }
            $r=mysqli_execute_query($db,"SELECT COALESCE(SUM(lots),0) qty
                FROM app_priced_fill WHERE user=? AND priced_order_id=? AND status=4",[$owner,$orderId]);
            $done=(int)mysqli_fetch_assoc($r)['qty'];
            if ($done+(int)$order['remaining_lots']!==(int)$order['lots']) {
                mysqli_rollback($db); return $deny('ORDER_BOOK_MISMATCH');
            }
        }
        $drawdownActive=false;
        if ($buy) {
            require_once __DIR__.'/paper_drawdown_entry_gate.php';
            $gate=acts_drawdown_entry_gate_state($db,true);
            if ($gate===null) { mysqli_rollback($db);return $deny('DRAWDOWN_CONTROL_UNVERIFIED'); }
            $drawdownActive=$gate===1;
            if ($drawdownActive&&$auto!==null&&!hash_equals(substr(hash('sha256','acts:paper:auto:'.$autoId.':'.$auto['candle']),0,32),$key)) {
                mysqli_rollback($db);return $deny('DRAWDOWN_AUTO_REQUEST_KEY_MISMATCH');
            }
            if ($drawdownActive&&($gateReason=acts_drawdown_entry_check_locked($db,$session,$strategy,$pair,$lots,$now,
                $candle['open_time_ms'],$close,$orderId,$reserve,$ttl,$auto,$fixtureNow))!==null) {
                mysqli_rollback($db);return $deny($gateReason);
            }
        }
        $w=PricedWallet($db,$owner,$pair,true);
        if ($w===null && !$buy) { mysqli_rollback($db); return $deny('INSUFFICIENT_PAPER_HOLDINGS'); }
        if ($w===null) {
            $opening=acts_priced_funding_current($db,$owner,$quote);
            if ($opening===null) { mysqli_rollback($db);return $deny('PAPER_FUNDING_UNVERIFIED'); }
            PricedWalletNew($db,['owner'=>$owner,'pair'=>$pair,'opening_cash'=>$opening]);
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
        if ($w===null || ($principal=acts_priced_wallet_opening($w))===null || (int)$w['cash_minor']!==$principal+(int)$book['cash_delta'] ||
            (int)$w['lots']!==(int)$book['lots'] || $cost<0 || $cost>4294967295 ||
            ((int)$w['lots']===0 && $cost!==0)) {
            mysqli_rollback($db); return $deny('PRICE_BOOK_MISMATCH');
        }
        if ($amount>$principal) { mysqli_rollback($db);return $deny('DEMO_CAP'); }
        $cash=(int)$w['cash_minor']; $held=(int)$w['lots'];
        $holds=acts_priced_order_holds($db,$owner,$pair);
        $cashHeld=(int)$holds['cash_held']; $sellHeld=(int)$holds['sell_lots'];
        if ($cashHeld>$cash || $sellHeld>$held) {
            mysqli_rollback($db); return $deny('RESERVATION_BOOK_MISMATCH');
        }
        $usableCash=$cash-$cashHeld+($order!==null && $buy ? (int)$order['hold_per_lot']*$lots : 0);
        $usableLots=$held-$sellHeld+($order!==null && !$buy ? $lots : 0);
        $exposedLots=$held+($buy ? (int)$holds['buy_lots']-($order!==null ? $lots : 0) : 0);
        if ($exposedLots<0 || $exposedLots>10000000 ||
            ($exposedLots>0 && $close>intdiv(PHP_INT_MAX-99999999,$exposedLots))) {
            mysqli_rollback($db); return $deny('EXPOSURE_UNVERIFIED');
        }
        $exposure=intdiv($exposedLots*$close+99999999,100000000);
        if (!$buy && $lots>$usableLots) { mysqli_rollback($db); return $deny('INSUFFICIENT_PAPER_HOLDINGS'); }
        // Reserve the maximum rounded cost including fees if the owner fills one lot at a time.
        $perLot=intdiv($close+99999999,100000000);
        $reservePerLot=$buy ? $perLot+intdiv($perLot*10+9999,10000) : 0;
        if (($reserve && $reservePerLot*$lots>$usableCash) ||
            ($order!==null && $buy && $amount+$fee>(int)$order['hold_per_lot']*$lots)) {
            mysqli_rollback($db); return $deny('INSUFFICIENT_UNRESERVED_PAPER_FUNDS');
        }
        // Weighted-average allocation: the final sell always releases all remaining cost.
        $released=$buy ? 0 : intdiv($cost*$lots,$held);
        $nextCash=$buy ? $cash-$amount-$fee : $cash+$amount-$fee;
        if ($nextCash>4294967295) { mysqli_rollback($db); return $deny('DEMO_CAP'); }
        $rules=acts_paper_rule_current($db,$owner,$quote);
        if ($rules===null) { mysqli_rollback($db); return $deny('ACCOUNT_RISK_UNVERIFIED'); }
        $fillReason='PRICED_PAPER_FILL';
        if ($auto!==null) {
            if ($exit!==null && (int)$plan['exit_enabled']!==1) {
                mysqli_rollback($db); return $deny('AUTO_EXIT_DISABLED');
            }
            if ((int)$plan['exit_enabled']===1) {
                $threshold=acts_auto_exit_threshold($rules,$held,$cost,$close);
                if ($threshold==='REVIEW_REQUIRED') { mysqli_rollback($db); return $deny('AUTO_EXIT_POSITION_UNVERIFIED'); }
                $hit=in_array($threshold,['STOP_LOSS_THRESHOLD','TAKE_PROFIT_THRESHOLD'],true);
                if (($exit!==null && $threshold!==$exit) || ($exit===null && $hit)) {
                    mysqli_rollback($db); return $deny('AUTO_EXIT_CHANGED');
                }
                if ($exit!==null) { $fillReason=$exit==='STOP_LOSS_THRESHOLD'?'PAPER_STOP_LOSS_FILL':'PAPER_TAKE_PROFIT_FILL'; }
            }
        }
        $risk=acts_risk_evaluate(['mode'=>'paper','quote'=>$quote,'notional'=>acts_demo_amount($amount),
            'side'=>$side,'units'=>$lots],[
            'entries_open'=>true,'approved_version'=>true,'enabled_for_user'=>true,'market_state'=>'fresh','order_state_known'=>true,
            'quote'=>$quote,'paper_available'=>acts_demo_amount($usableCash),'estimated_fee'=>acts_demo_amount($fee),'owned_units'=>$usableLots,
            'order_limit'=>$cfg['paper_max_notional'],'current_exposure'=>acts_demo_amount($exposure),'exposure_limit'=>acts_demo_amount($rules['pair_exposure_minor']),
            'daily_realized_loss'=>acts_demo_amount((int)$book['day_loss']+($buy ? $fee : max(0,$released+$fee-$amount))),'daily_loss_limit'=>acts_demo_amount($rules['pair_daily_loss_minor'])]);
        if ($risk['decision']!=='PAPER_CHECKS_PASSED') { mysqli_rollback($db); return $deny($risk['reason']); }
        $delta=$reserve ? $reservePerLot*$lots :
            ($buy ? $amount+$fee-($order!==null ? (int)$order['hold_per_lot']*$lots : 0) : -$released);
        $addedLoss=$reserve ? 0 : ($buy ? $fee : max(0,$released+$fee-$amount));
        $accountReason=acts_account_paper_gate($db,$owner,$quote,$delta,$addedLoss,$buy);
        if ($accountReason!==null) { mysqli_rollback($db); return $deny($accountReason); }
        if ($drawdownActive&&(!acts_drawdown_entry_clock_matches($now,$fixtureNow)||
            ($orderId!==null&&acts_paper_buy_reserved_slice($db,$owner,$strategy,$pair,$orderId,$lots,$close)['reason']!==null))) {
            mysqli_rollback($db);return $deny('DRAWDOWN_CANDLE_OR_RESERVATION_WINDOW_CHANGED');
        }
        if ($reserve) {
            $id=PricedOrderNew($db,['owner'=>$owner,'pair'=>$pair,'key'=>$key,'strategy'=>$strategy,'side'=>$side,
                'lots'=>$lots,'close'=>$close,'hold'=>$reservePerLot,'ttl'=>$ttl]);
            if ($id<1) { throw new RuntimeException('Priced order could not be reserved.'); }
            if ($drawdownActive&&!acts_drawdown_entry_clock_matches($now,$fixtureNow)) { mysqli_rollback($db);return $deny('DRAWDOWN_CANDLE_WINDOW_CHANGED'); }
            mysqli_commit($db);
            return ['accepted'=>true,'filled'=>false,'reason'=>'PAPER_ORDER_RESERVED','id'=>$id,'live'=>false];
        }
        $id=PricedFillNew($db,['owner'=>$owner,'pair'=>$pair,'key'=>$key,'strategy'=>$strategy,'lots'=>$lots,
            'close'=>$close,'time'=>$candle['open_time_ms'],'observed'=>$market['fetched_at_ms'],'notional'=>$amount,'fee'=>$fee,
            'side'=>$side,'released_cost'=>$released,'order_id'=>$orderId,'auto_plan_id'=>$autoId]);
        if ($id<1 || !PricedWalletUpdate($db,['owner'=>$owner,'pair'=>$pair,'cash'=>$nextCash,'lots'=>$held+($buy ? $lots : -$lots)])) {
            throw new RuntimeException('Priced simulation state mismatch.');
        }
        if ($order!==null && !PricedOrderUpdate($db,['owner'=>$owner,'id'=>$orderId,
            'before'=>(int)$order['remaining_lots'],'remaining'=>(int)$order['remaining_lots']-$lots])) {
            throw new RuntimeException('Priced order state mismatch.');
        }
        if ($auto!==null) {
            $decision=$auto['decision']??null;
            if(is_array($decision)){
                // Exact successful settlement evidence under existing locks;
                // failed settlement reasons are recorded without invented
                // risk inputs. This snapshot has no execution authority.
                $decision['settlement']=['checks'=>'PAPER_CHECKS_PASSED','close_micros'=>$close,'observed_ms'=>$market['fetched_at_ms'],
                    'notional_minor'=>$amount,'fee_minor'=>$fee,'order_limit'=>$cfg['paper_max_notional'],
                    'risk_rules'=>$rules,'drawdown_buy_gate_active'=>$buy?$drawdownActive:null];
            }
            if (!AutoPaperEventNew($db,['owner'=>$owner,'plan'=>$autoId,'strategy'=>$strategy,'pair'=>$pair,
                'kind'=>'candle','bucket'=>$auto['candle'],'outcome'=>'fill','reason'=>$fillReason,'side'=>$side,'fill'=>$id,'evidence'=>$decision])) {
                throw new RuntimeException('Automatic fill audit mismatch.');
            }
        }
        if ($drawdownActive&&!acts_drawdown_entry_clock_matches($now,$fixtureNow)) { mysqli_rollback($db);return $deny('DRAWDOWN_CANDLE_WINDOW_CHANGED'); }
        mysqli_commit($db);
        return ['filled'=>true,'reason'=>$fillReason,'id'=>$id,'live'=>false];
    } catch (Throwable $e) {
        mysqli_rollback($db);
        return $deny('SIMULATOR_UNAVAILABLE');
    }
}
