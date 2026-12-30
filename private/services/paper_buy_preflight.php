<?php
declare(strict_types=1);
require_once __DIR__.'/paper_drawdown.php';

/* Hypothetical market BUY or one existing reserved BUY slice. The released
 * lots/cash are verified by the caller against the actual owner order. No
 * execution wrapper. Same exact lot arithmetic as priced paper settlement. */
function acts_paper_buy_projection(int $price,int $lots,int $held,int $pending,int $equity,int $peak,int $newPrincipal,int $cap,int $releasedLots=0,int $releasedCash=0,bool $reserveCreation=false): ?array
{
    if ($price<1||$price>99999999999999||$lots<1||$lots>10000||$held<0||$held>10000000||
        $pending<0||$pending>10000000||!in_array($releasedLots,[0,$lots],true)||$releasedLots>$pending||
        $releasedCash<0||$releasedCash>4294967295||($reserveCreation&&$releasedLots!==0)||($releasedLots===0&&$releasedCash!==0)||($releasedLots>0&&$releasedCash===0)||
        $held+$pending+$lots-$releasedLots>10000000||
        $price>intdiv(PHP_INT_MAX-99999999,max($held+$pending,$held+$pending+$lots-$releasedLots))||
        $equity<0||$equity>1000000000000||$peak<0||$peak>1000000000000||
        $newPrincipal<0||$newPrincipal>4294967295||$cap<1||$cap>1000) { return null; }
    $amount=intdiv($price*$lots+99999999,100000000);
    if ($amount<1||$amount>4294967295) { return null; }
    $fee=intdiv($amount*10+9999,10000);
    if ($releasedLots>0&&$amount+$fee>$releasedCash) { return null; }
    // Current valuation uses floor, while a new buy pays ceil. The projected
    // mark delta is exact even where combining fractional lots changes rounding.
    $priorMark=intdiv($held*$price,100000000);$nextMark=intdiv(($held+$lots)*$price,100000000);
    $perLot=intdiv($price+99999999,100000000);
    $perLotFee=intdiv($perLot*10+9999,10000);
    $newHold=$reserveCreation?($perLot+$perLotFee)*$lots:0;
    if ($newHold>4294967295) { return null; }
    // Reserving does not spend cash or charge a fee. Evaluate the possible
    // later fill pessimistically: one-lot-at-a-time rounded cash and fees.
    $loss=($reserveCreation?$newHold:$amount+$fee)-($nextMark-$priorMark);
    $before=$equity+$newPrincipal;$adjustedPeak=max($peak+$newPrincipal,$before);
    if ($loss<0||$before<$loss||$adjustedPeak<1||$adjustedPeak>1000000000000) { return null; }
    $after=$before-$loss;
    $bps=intdiv(($adjustedPeak-$after)*10000+$adjustedPeak-1,$adjustedPeak);
    $exposure=intdiv(($held+$pending)*$price+99999999,100000000);
    $riskBase=intdiv(($held+$pending-$releasedLots)*$price+99999999,100000000);
    return ['notional_minor'=>$amount,'fee_minor'=>$fee,'mark_loss_minor'=>$loss,
        'current_equity_minor'=>$equity,'prospective_principal_minor'=>$newPrincipal,'equity_before_buy_minor'=>$before,
        'projected_equity_minor'=>$after,'adjusted_peak_minor'=>$adjustedPeak,'projected_drawdown_bps'=>$bps,
        'drawdown_cap_bps'=>$cap,'drawdown_reason'=>$bps>=$cap?'DRAW_DOWN_LIMIT_AT_PREVIEW':'DRAW_DOWN_BELOW_CAP_AT_PREVIEW',
        'released_reserved_lots'=>$releasedLots,'released_reserved_cash_minor'=>$releasedCash,
        'new_reservation_hold_minor'=>$newHold,'reserved_worst_case_fee_minor'=>$reserveCreation?$perLotFee*$lots:0,
        'reservation_equity_after_minor'=>$reserveCreation?$before:null,'account_fee_charged_at_creation_minor'=>$reserveCreation?0:null,
        'account_exposure_delta_minor'=>$reserveCreation?$newHold:$amount+$fee-$releasedCash,
        'pair_exposure_before_minor'=>$exposure,'pair_exposure_risk_base_minor'=>$riskBase,'pair_exposure_after_minor'=>$riskBase+$amount];
}

/* Saved owner pairs only: existing active wallets, open orders or an enabled
 * plan for the selected strategy. No global pair list or hardcoded symbol. */
function acts_paper_buy_choices($db,int $owner): array
{
    if ($owner<1) { return []; }
    $active=ACTS_PAPER_ORDER_ACTIVE;
    return mysqli_fetch_all(mysqli_execute_query($db,"SELECT p.pair,s.id strategy_id,s.title,s.quote_currency
        FROM (SELECT pair,NULL strategy_id FROM app_priced_wallet WHERE user=? AND status=1
            UNION SELECT pair,NULL strategy_id FROM app_priced_order WHERE user=? AND $active
            UNION SELECT pair,strategy_id FROM app_auto_paper_plan WHERE user=? AND status=1) p
        JOIN app_user_strategy us ON us.user=? AND us.status=1 AND (p.strategy_id IS NULL OR us.strategy_id=p.strategy_id)
        JOIN app_strategy s ON s.id=us.strategy_id AND s.user=0 AND s.status=11 AND s.quote_currency=SUBSTRING_INDEX(p.pair,'_',-1)
        WHERE ((s.quote_currency='INR' AND s.strategy_key='DEMO_PAPER') OR
               (s.quote_currency='USDT' AND s.strategy_key='DEMO_PRICED_USDT'))
        GROUP BY p.pair,s.id,s.title,s.quote_currency ORDER BY p.pair,s.id LIMIT 101",[$owner,$owner,$owner,$owner]),MYSQLI_ASSOC);
}
function acts_paper_buy_mark($db,string $pair,int $now,bool $lock=false): array
{
    $result=static fn(string $state,?int $price=null):array=>['state'=>$state,'price'=>$price];
    $bucket=intdiv($now,60000)*60000;
    $bar=CandleHistory($db,$pair,'1m',$bucket-60000,$lock);
    if ($bar===null) {
        $last=CandleHistories($db,['pair'=>$pair,'interval'=>'1m','limit'=>1])[0]??null;
        if ($last===null) { return $result('MARKET_DATA_MISSING'); }
        return $result((int)$last['open_time_ms']<$bucket-60000?'MARKET_DATA_STALE':'MARKET_DATA_UNVERIFIED');
    }
    $fetched=(int)$bar['fetched_ms'];
    if ($bar['source']!=='CoinDCX public'||$fetched<$bucket||$fetched>$now||
        acts_history_bar($pair,'1m',['open_time_ms'=>(int)$bar['open_time_ms'],'open'=>$bar['open_price'],
            'high'=>$bar['high_price'],'low'=>$bar['low_price'],'close'=>$bar['close_price'],'volume'=>$bar['volume']],$fetched)===null||
        ($price=acts_paper_equity_price($bar['close_price']))===null) { return $result('MARKET_DATA_UNVERIFIED'); }
    return $result('FRESH',$price);
}

/* Common structured denial: this entire service is monitor-only. */
function acts_paper_buy_preflight_deny(string $reason,?string $pair=null): array
{
    return ['state'=>'REVIEW_REQUIRED','reason'=>$reason,'affected_pair'=>$pair,
        'projection'=>null,'guard_ready'=>false,'execution_allowed'=>false,'live'=>false];
}

/* Validates an existing reserved BUY slice. The caller holds settlement
 * control -> owner -> strategy locks. This function locks the order row, and
 * never modifies, cancels or fills it. No caller-supplied hold is trusted. */
function acts_paper_buy_reserved_slice($db,int $owner,int $strategy,string $pair,int $orderId,int $lots,int $price): array
{
    $deny=static fn(string $reason):array=>['reason'=>$reason,'slice_hold'=>null,'remaining'=>null,'all_hold'=>null];
    $o=PricedOrder($db,$owner,$orderId,true);
    if ($o===null) { return $deny('ORDER_UNAVAILABLE'); }
    if ($o['expired_ms']!==null||((int)$o['status']===3&&(int)$o['due']===1)) { return $deny('ORDER_EXPIRED'); }
    $remaining=acts_priced_funding_int($o['remaining_lots']??null,1,10000);
    $total=acts_priced_funding_int($o['lots']??null,1,10000);
    if ((int)$o['status']!==3||$o['side']!=='buy'||$o['pair']!==$pair||(int)$o['strategy_id']!==$strategy||
        $remaining===null||$total===null||$remaining>$total||$lots<1||$lots>$remaining) {
        return $deny('ORDER_NOT_OPEN_OR_QUANTITY_EXCEEDED');
    }
    $limit=acts_priced_funding_int($o['limit_micros']??null,1,99999999999999);
    $hold=acts_priced_funding_int($o['hold_per_lot']??null,1,4294967295);
    if ($limit===null||$hold===null) { return $deny('RESERVATION_BOOK_MISMATCH'); }
    if ($price>$limit) { return $deny('OUTSIDE_RESERVED_PRICE'); }
    $per=intdiv($limit+99999999,100000000);
    $expected=$per+intdiv($per*10+9999,10000);
    if ($hold!==$expected||$hold*$remaining>4294967295) { return $deny('RESERVATION_BOOK_MISMATCH'); }
    $book=mysqli_fetch_assoc(mysqli_execute_query($db,"SELECT COALESCE(SUM(lots),0) qty,
        COALESCE(SUM(status<>4 OR pair<>? OR strategy_id<>? OR side<>'buy'),0) bad
        FROM app_priced_fill WHERE user=? AND priced_order_id=?",[$pair,$strategy,$owner,$orderId]));
    if ((int)$book['bad']!==0||(int)$book['qty']+$remaining!==$total) { return $deny('ORDER_BOOK_MISMATCH'); }
    return ['reason'=>null,'slice_hold'=>$hold*$lots,'remaining'=>$remaining,'all_hold'=>$hold*$remaining];
}

/* Trusted future execution-side caller supplies the candidate's integer close
 * and candle open timestamp AFTER its existing control/owner locks and BEFORE
 * any new-wallet, order or fill changes. Exact mismatch is a conservative
 * advisory denial. Caller must own a repeatable-read transaction. This
 * function never begins, commits, rolls back, or writes to that transaction.
 * Re-taking the same lock order is harmless; this is not active enforcement. */
function acts_paper_buy_settlement_preflight_locked($db,array $session,int $strategy,string $pair,int $lots,
    int $now,int $settlementCandle,int $settlementClose,?int $orderId=null): array
{
    return acts_paper_buy_preflight_locked($db,$session,$strategy,$pair,$lots,$now,$orderId,$settlementCandle,$settlementClose);
}

/* New reservation candidate uses the exact stored candle/limit and the real
 * one-lot-at-a-time hold formula. No actual reservation or wallet is created. */
function acts_paper_buy_reservation_preflight_locked($db,array $session,int $strategy,string $pair,int $lots,
    int $now,int $settlementCandle,int $settlementClose,int $ttl): array
{
    return acts_paper_buy_preflight_locked($db,$session,$strategy,$pair,$lots,$now,null,$settlementCandle,$settlementClose,$ttl);
}

/* Build automatic BUY evidence from the actual saved contiguous 3-candle
 * series, never trust a supplied BUY label or reconstruct a missing bar. */
function acts_paper_buy_auto_db_signal($db,string $pair,int $now,array $rule): array
{
    $bucket=intdiv($now,60000)*60000;$prices=[];
    foreach ([3,2,1] as $distance) {
        $stamp=$bucket-$distance*60000;$bar=CandleHistory($db,$pair,'1m',$stamp,true);
        if ($bar===null||$bar['source']!=='CoinDCX public'||(int)$bar['fetched_ms']>$now||
            (int)$bar['fetched_ms']<$stamp+60000||acts_history_bar($pair,'1m',[
                'open_time_ms'=>(int)$bar['open_time_ms'],'open'=>$bar['open_price'],'high'=>$bar['high_price'],
                'low'=>$bar['low_price'],'close'=>$bar['close_price'],'volume'=>$bar['volume']],(int)$bar['fetched_ms'])===null||
            ($price=acts_paper_equity_price($bar['close_price']))===null) {
            return ['reason'=>'AUTO_SIGNAL_HISTORY_UNVERIFIED','side'=>null,'close'=>null];
        }
        $prices[]=$price;
    }
    return ['reason'=>null,'side'=>acts_strategy_signal_side($rule,$prices[0],$prices[1],$prices[2]),'close'=>$prices[2]];
}

/* Internal automatic candidate, never called by a request or actual worker
 * in this release. Exact existing plan/rule/feed eligibility plus independent
 * DB signal validation. Caller owns the same settlement transaction. */
function acts_paper_buy_auto_preflight_locked($db,array $session,int $strategy,string $pair,int $now,
    int $settlementCandle,int $settlementClose,int $planId,array $observedRule): array
{
    if (PHP_SAPI!=='cli'||getenv('ACTS_ENABLE_PAPER_AUTOMATION')!=='1'||
        !in_array(getenv('ACTS_ENV'),['local','test'],true)||$planId<1||acts_strategy_signal_rule($observedRule)!==$observedRule) {
        return acts_paper_buy_preflight_deny('AUTO_DISABLED_OR_INVALID');
    }
    return acts_paper_buy_preflight_locked($db,$session,$strategy,$pair,1,$now,null,$settlementCandle,$settlementClose,
        null,['id'=>$planId,'rule'=>$observedRule]);
}

/* Internal calculation shared by the independent preview and settlement
 * candidate adapter. Caller owns the transaction, and this function only
 * acquires/reacquires existing locks. It must not be called after settlement
 * mutation. Settlement candidate arguments either both present or absent. */
function acts_paper_buy_preflight_locked($db,array $session,int $strategy,string $pair,int $lots,int $now,
    ?int $orderId=null,?int $settlementCandle=null,?int $settlementClose=null,?int $reserveTtl=null,?array $auto=null,bool $admissionGate=false): array
{
    $deny='acts_paper_buy_preflight_deny';
    $owner=$session['acts_user_id']??null;$policy=acts_priced_market_policy($pair);
    if (!is_int($owner)||$owner<1||$strategy<1||$policy===null||$lots<1||$lots>10000||
        ($orderId!==null&&$orderId<1)||($reserveTtl!==null&&(!in_array($reserveTtl,[15,60,240],true)||$orderId!==null||$auto!==null))||
        ($auto!==null&&($orderId!==null||$lots!==1||$settlementCandle===null||$settlementClose===null||
            !is_int($auto['id']??null)||$auto['id']<1||!is_array($auto['rule']??null)||
            acts_strategy_signal_rule($auto['rule'])!==$auto['rule']||PHP_SAPI!=='cli'||getenv('ACTS_ENABLE_PAPER_AUTOMATION')!=='1'||
            !in_array(getenv('ACTS_ENV'),['local','test'],true)))||(($settlementCandle===null)!==($settlementClose===null))||
        ($settlementClose!==null&&($settlementClose<1||$settlementClose>99999999999999))||
        !acts_can($db,$session,'strategy.enable')) { return $deny('INVALID_OR_UNAUTHORIZED'); }
    $quote=$policy['quote'];
    try {
        $control=mysqli_fetch_assoc(mysqli_query($db,"SELECT status FROM app_risk_control WHERE user=0 AND control_key='paper_entries' FOR UPDATE"));
        if ($control===null||!acts_paper_lock_identity($db,$owner)||!acts_can($db,$session,'strategy.enable')) { return $deny('CONTROL_OR_OWNER_UNVERIFIED'); }
        $cfg=mysqli_fetch_assoc(mysqli_execute_query($db,"SELECT LEAST(us.paper_max_notional,COALESCE(s.version_max_notional,us.paper_max_notional)) paper_max_notional,s.auto_paper_allowed,s.signal_rule,s.signal_min_move_bps
            FROM app_strategy s JOIN app_user_strategy us ON us.strategy_id=s.id AND us.user=? AND us.status=1
            WHERE s.id=? AND s.user=0 AND s.status=11 AND s.strategy_key=? AND s.quote_currency=? FOR UPDATE",
            [$owner,$strategy,$policy['strategy'],$quote]));
        if ($cfg===null) { return $deny('STRATEGY_UNAPPROVED_OR_DISABLED'); }
        // The guarded execution path verifies the owner consent AND every
        // source sample once inside this same locked, consistent transaction.
        // Reuse only that internally obtained report; no cache or caller
        // supplied evidence is accepted. Preview independently replays.
        $funded=null;
        if ($admissionGate) {
            require_once __DIR__.'/paper_drawdown_entry_gate.php';
            $admit=acts_drawdown_entry_admission($db,$owner,$quote,$funded);
            if ($admit!==null||$funded===null) { return $deny($admit??'OPTIN_REVIEW_REQUIRED'); }
        }
        $choices=acts_paper_buy_choices($db,$owner);
        if (count($choices)>100||!array_filter($choices,static fn(array $r):bool=>$r['pair']===$pair&&(int)$r['strategy_id']===$strategy)) {
            return $deny('PAIR_NOT_CONFIGURED_FOR_OWNER'); }
        $bucket=intdiv($now,60000)*60000;
        if ($now<1000000000000) { return $deny('MARKET_TIME_UNVERIFIED'); }
        $mark=acts_paper_buy_mark($db,$pair,$now);
        if ($mark['state']!=='FRESH') { return $deny($mark['state'],$pair); }
        $price=$mark['price'];
        if ($settlementCandle!==null&&$settlementCandle!==$bucket-60000) { return $deny('SETTLEMENT_CANDLE_MISMATCH',$pair); }
        if ($settlementClose!==null&&$settlementClose!==$price) { return $deny('SETTLEMENT_PRICE_MISMATCH',$pair); }
        $plan=null;
        if ($auto!==null) {
            if ((int)$cfg['auto_paper_allowed']!==1||acts_strategy_signal_rule($cfg)!==$auto['rule']) { return $deny('AUTO_RULE_CHANGED',$pair); }
            // Existing worker lock order: market snapshot, gate, worker, then
            // verified immutable history. Never enable or clear a latch.
            $feed=acts_auto_feed_reason($db,$pair,$now,true);
            if ($feed!==null) { return $deny($feed,$pair); }
            $snapshot=MarketSnapshot($db,$pair,true);
            if ($snapshot===null||(int)$snapshot['candle_open_ms']!==$settlementCandle||
                acts_priced_micros($snapshot['last_close'])!==$settlementClose) { return $deny('AUTO_FEED_CANDLE_MISMATCH',$pair); }
            $plan=AutoPaperPlan($db,$auto['id'],$owner,true);
            if ($plan===null||(int)$plan['status']!==1||$plan['pair']!==$pair||(int)$plan['strategy_id']!==$strategy) {
                return $deny('AUTO_NOT_APPROVED_OR_OPTED_IN',$pair);
            }
            $signal=acts_paper_buy_auto_db_signal($db,$pair,$now,$auto['rule']);
            if ($signal['reason']!==null) { return $deny($signal['reason'],$pair); }
            if ($signal['close']!==$price||$signal['side']!=='buy') { return $deny('AUTO_DB_SIGNAL_NOT_BUY',$pair); }
            $key=substr(hash('sha256','acts:paper:auto:'.$auto['id'].':'.$settlementCandle),0,32);
            $used=mysqli_fetch_row(mysqli_execute_query($db,"SELECT EXISTS(SELECT 1 FROM app_auto_paper_event
                WHERE user=? AND plan_id=? AND bucket_kind='candle' AND bucket_ms=?)",[$owner,$auto['id'],$settlementCandle]));
            if (PricedFill($db,$owner,$key)!==null||PricedOrder($db,$owner,$key,true)!==null||(int)($used[0]??1)!==0) {
                return $deny('AUTO_CANDIDATE_ALREADY_RECORDED',$pair);
            }
            if ((int)$plan['exit_enabled']===1) {
                $exit=acts_auto_exit_candidate($db,$owner,$pair,$price);
                if ($exit==='REVIEW_REQUIRED') { return $deny('AUTO_EXIT_POSITION_UNVERIFIED',$pair); }
                if (in_array($exit,['STOP_LOSS_THRESHOLD','TAKE_PROFIT_THRESHOLD'],true)) { return $deny('AUTO_PROTECTIVE_EXIT_PRIORITY',$pair); }
            }
        }
        $slice=$orderId===null?null:acts_paper_buy_reserved_slice($db,$owner,$strategy,$pair,$orderId,$lots,$price);
        if ($slice!==null&&$slice['reason']!==null) { return $deny($slice['reason'],$pair); }
        $rules=acts_paper_rule_current($db,$owner,$quote);$account=acts_account_paper_risk($db,$owner,$quote);
        if ($rules===null||$account===null) { return $deny('ACCOUNT_RISK_UNVERIFIED'); }
        if (!$admissionGate) { $funded=acts_funded_equity_report($db,$owner,$quote); }
        $scope=null;
        if ($funded['state']==='PRISTINE_SCOPE_UNFUNDED'&&$funded['baseline_state']==='AUTHORIZED_PRISTINE_UNFUNDED') {
            $equity=0;$peak=0;$principal=0;
        } elseif ($funded['state']==='RECORDED_SAMPLES_VERIFIED'&&$funded['baseline_state']==='AUTHORIZED_PRISTINE_BASELINE_SAMPLED_ONLY') {
            $latest=acts_priced_funding_int(mysqli_fetch_row(mysqli_execute_query($db,
                'SELECT MAX(bucket_ms) FROM app_paper_equity_evidence WHERE user=? AND quote=?',[$owner,$quote]))[0]??null,1000000000000,PHP_INT_MAX);
            if ($latest===null||$latest<($admissionGate?$bucket:$bucket-60000)||$latest>$bucket) { return $deny('HISTORICAL_SAMPLE_STALE_OR_UNVERIFIED'); }
            // Distinguish stale/missing marks of every other held wallet.
            $wallets=PricedWallets($db,['owner'=>$owner,'summary'=>true]);
            if (count($wallets)>50) { return $deny('ACCOUNT_EQUITY_UNVERIFIED'); }
            foreach ($wallets as $w) {
                if (!str_ends_with($w['pair'],'_'.$quote)||(int)$w['lots']===0||$w['pair']===$pair) { continue; }
                $other=acts_paper_buy_mark($db,$w['pair'],$now);
                if ($other['state']!=='FRESH') { return $deny('ACCOUNT_EQUITY_'.$other['state'],$w['pair']); }
            }
            $scope=acts_paper_equity_scope($db,$owner,$quote,$now);
            if ($scope===null) { return $deny('ACCOUNT_EQUITY_UNVERIFIED'); }
            $equity=$scope['equity_minor'];$peak=$funded['adjusted_sampled_peak_minor'];$principal=$funded['current_principal_minor'];
        } else { return $deny('BASELINE_OR_HISTORY_REVIEW_REQUIRED'); }
        $wallet=PricedWallet($db,$owner,$pair,true);
        $new=$wallet===null?acts_priced_funding_current($db,$owner,$quote):0;
        $opening=$wallet===null?$new:acts_priced_wallet_opening($wallet);
        if ($new===null||$opening===null||($orderId!==null&&$wallet===null)||($wallet!==null&&$wallet['receipt_wallet_id']===null)) { return $deny('PAPER_FUNDING_UNVERIFIED'); }
        $cash=$wallet===null?$new:(int)$wallet['cash_minor'];$held=$wallet===null?0:(int)$wallet['lots'];
        $holds=acts_priced_order_holds($db,$owner,$pair);
        $cashHeld=(int)$holds['cash_held'];$sellHeld=(int)$holds['sell_lots'];$pending=(int)$holds['buy_lots'];
        if ($cashHeld<0||$cashHeld>$cash||$sellHeld<0||$sellHeld>$held||$pending<0) { return $deny('RESERVATION_BOOK_MISMATCH'); }
        // Expiry is time-dependent even while the row is locked; a long
        // evidence scan must not make an expired slice's hold available.
        if ($slice!==null) {
            $currentSlice=acts_paper_buy_reserved_slice($db,$owner,$strategy,$pair,$orderId,$lots,$price);
            if ($currentSlice['reason']!==null) { return $deny($currentSlice['reason'],$pair); }
            if ($currentSlice!==$slice) { return $deny('RESERVATION_BOOK_MISMATCH',$pair); }
        }
        $releasedLots=$slice===null?0:$lots;$releasedCash=$slice===null?0:$slice['slice_hold'];
        if ($slice!==null&&($slice['remaining']>$pending||$slice['all_hold']>$cashHeld)) { return $deny('RESERVATION_BOOK_MISMATCH'); }
        $p=acts_paper_buy_projection($price,$lots,$held,$pending,$equity,$peak,$new,$rules['max_drawdown_bps'],$releasedLots,$releasedCash,$reserveTtl!==null);
        if ($p===null) { return $deny('PROJECTION_UNVERIFIED'); }
        $amount=$p['notional_minor'];$fee=$p['fee_minor'];$usable=$cash-$cashHeld+$releasedCash;
        $day=(int)mysqli_fetch_row(mysqli_execute_query($db,"SELECT COALESCE(SUM(CASE WHEN DATE(created)=UTC_DATE() THEN IF(side='buy',fee_minor,
            GREATEST(0,CAST(released_cost_minor AS SIGNED)+CAST(fee_minor AS SIGNED)-CAST(notional_minor AS SIGNED))) ELSE 0 END),0)
            FROM app_priced_fill WHERE user=? AND pair=? AND status=4",[$owner,$pair]))[0];
        $paperOpen=(int)$control['status']===1;
        $risk=acts_risk_evaluate(['mode'=>'paper','quote'=>$quote,'notional'=>acts_demo_amount($amount),'side'=>'buy','units'=>$lots],[
            'entries_open'=>$paperOpen,'approved_version'=>true,'enabled_for_user'=>true,'market_state'=>'fresh',
            'order_state_known'=>true,'quote'=>$quote,'paper_available'=>acts_demo_amount($usable),'estimated_fee'=>acts_demo_amount($fee),
            'order_limit'=>$cfg['paper_max_notional'],'current_exposure'=>acts_demo_amount($p['pair_exposure_risk_base_minor']),
            'exposure_limit'=>acts_demo_amount($rules['pair_exposure_minor']),'daily_realized_loss'=>acts_demo_amount($day+$fee),
            'daily_loss_limit'=>acts_demo_amount($rules['pair_daily_loss_minor'])]);
        $ordinary=$amount>$opening?'DEMO_CAP':$risk['reason'];
        if ($reserveTtl!==null&&$p['new_reservation_hold_minor']>$usable) { $ordinary='INSUFFICIENT_UNRESERVED_PAPER_FUNDS'; }
        $accountReason=acts_paper_period_gate($account,$p['account_exposure_delta_minor'],$reserveTtl===null?$fee:0,true);
        // Trusted candidate re-checks the actual DB row under lock after the
        // potentially long history scan. Standalone previews remain advisory.
        if ($settlementCandle!==null) {
            $lastMark=acts_paper_buy_mark($db,$pair,$now,true);
            if ($lastMark['state']!=='FRESH'||$lastMark['price']!==$settlementClose) { return $deny('SETTLEMENT_MARK_CHANGED',$pair); }
        }
        if ($admissionGate&&$scope!==null) {
            // All held current marks, not just the target, must still match
            // the consistent equity read after full history replay. History
            // rows are append-only in application; locks prevent current mark
            // changes before settlement.
            foreach ($scope['marks'] as $heldPair=>$used) {
                if ($used['lots']===0) { continue; }
                $check=acts_paper_buy_mark($db,$heldPair,$now,true);
                $locked=CandleHistory($db,$heldPair,'1m',$bucket-60000,true);
                if ($check['state']!=='FRESH'||$check['price']!==$used['price']||$locked===null||
                    (int)$locked['fetched_ms']!==$used['fetched']) { return $deny('ACCOUNT_EQUITY_MARK_CHANGED',$heldPair); }
            }
        }
        $p+=['price_micros'=>$price,'lots'=>$lots,'candle_open_ms'=>$bucket-60000,'quote'=>$quote,'wallet_opening_minor'=>$opening,
            'current_principal_minor'=>$principal,'available_cash_minor'=>$usable,'reserved_cash_minor'=>$cashHeld,
            'pair_exposure_cap_minor'=>$rules['pair_exposure_minor'],'account_exposure_before_minor'=>$account['exposure'],
            'account_exposure_after_minor'=>$account['exposure']+$p['account_exposure_delta_minor'],'account_exposure_cap_minor'=>$account['exposure_cap'],
            'order_id'=>$orderId,'reservation_ttl_minutes'=>$reserveTtl,'auto_plan_id'=>$auto['id']??null,
            'preview_kind'=>$auto!==null?'AUTOMATIC_BUY':($reserveTtl!==null?'NEW_BUY_RESERVATION':($orderId===null?'MARKET_BUY':'RESERVED_BUY_FILL')),
            'settlement_price_matched'=>$settlementCandle!==null,'paper_open'=>$paperOpen,'ordinary_risk_reason'=>$ordinary,'account_risk_reason'=>$accountReason??'ACCOUNT_LIMITS_BELOW_CAP'];
        return ['state'=>'BUY_PREFLIGHT_MONITOR_ONLY','reason'=>'PREVIEW_NOT_TRADE_PERMISSION','affected_pair'=>$pair,'projection'=>$p,
            'guard_ready'=>false,'execution_allowed'=>false,'live'=>false];
    } catch(Throwable $e) { return $deny('PREFLIGHT_UNAVAILABLE'); }
}

/* Independent read-only UI preview always owns and rolls back its transaction.
 * A reserved slice may be selected from the owner's active order list. This
 * caller has no exchange settlement candidate, so it never claims a match. */
function acts_paper_buy_preflight($db,array $session,int $strategy,string $pair,int $lots,?int $fixtureNow=null,?int $orderId=null,?int $reserveTtl=null): array
{
    if (($fixtureNow!==null&&(PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='test'))||
        !acts_can($db,$session,'strategy.enable')) { return acts_paper_buy_preflight_deny('INVALID_OR_UNAUTHORIZED'); }
    mysqli_query($db,'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    mysqli_begin_transaction($db);
    try { return acts_paper_buy_preflight_locked($db,$session,$strategy,$pair,$lots,$fixtureNow??(int)floor(microtime(true)*1000),$orderId,null,null,$reserveTtl); }
    catch(Throwable $e) { return acts_paper_buy_preflight_deny('PREFLIGHT_UNAVAILABLE'); }
    finally { mysqli_rollback($db); }
}
