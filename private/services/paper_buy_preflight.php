<?php
declare(strict_types=1);
require_once __DIR__.'/paper_drawdown.php';

/* Hypothetical immediate market BUY only; no reserve, fill ID, order key or
 * execution wrapper. Same lot arithmetic as priced paper settlement. */
function acts_paper_buy_projection(int $price,int $lots,int $held,int $pending,int $equity,int $peak,int $newPrincipal,int $cap): ?array
{
    if ($price<1||$price>99999999999999||$lots<1||$lots>10000||$held<0||$held>10000000||
        $pending<0||$pending>10000000||$held+$pending+$lots>10000000||
        $price>intdiv(PHP_INT_MAX-99999999,$held+$pending+$lots)||
        $equity<0||$equity>1000000000000||$peak<0||$peak>1000000000000||
        $newPrincipal<0||$newPrincipal>4294967295||$cap<1||$cap>1000) { return null; }
    $amount=intdiv($price*$lots+99999999,100000000);
    if ($amount<1||$amount>4294967295) { return null; }
    $fee=intdiv($amount*10+9999,10000);
    // Current valuation uses floor, while a new buy pays ceil. The projected
    // mark delta is exact even where combining fractional lots changes rounding.
    $priorMark=intdiv($held*$price,100000000);$nextMark=intdiv(($held+$lots)*$price,100000000);
    $loss=$amount+$fee-($nextMark-$priorMark);
    $before=$equity+$newPrincipal;$adjustedPeak=max($peak+$newPrincipal,$before);
    if ($loss<0||$before<$loss||$adjustedPeak<1||$adjustedPeak>1000000000000) { return null; }
    $after=$before-$loss;
    $bps=intdiv(($adjustedPeak-$after)*10000+$adjustedPeak-1,$adjustedPeak);
    $exposure=intdiv(($held+$pending)*$price+99999999,100000000);
    return ['notional_minor'=>$amount,'fee_minor'=>$fee,'mark_loss_minor'=>$loss,
        'current_equity_minor'=>$equity,'prospective_principal_minor'=>$newPrincipal,'equity_before_buy_minor'=>$before,
        'projected_equity_minor'=>$after,'adjusted_peak_minor'=>$adjustedPeak,'projected_drawdown_bps'=>$bps,
        'drawdown_cap_bps'=>$cap,'drawdown_reason'=>$bps>=$cap?'DRAW_DOWN_LIMIT_AT_PREVIEW':'DRAW_DOWN_BELOW_CAP_AT_PREVIEW',
        'pair_exposure_before_minor'=>$exposure,'pair_exposure_after_minor'=>$exposure+$amount];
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
function acts_paper_buy_mark($db,string $pair,int $now): array
{
    $result=static fn(string $state,?int $price=null):array=>['state'=>$state,'price'=>$price];
    $bucket=intdiv($now,60000)*60000;
    $bar=CandleHistory($db,$pair,'1m',$bucket-60000);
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

/* Preview under the same control->owner lock order as the settlement path.
 * Always rollback, including on success. No calls to priced settlement,
 * exchange API, workers, funding creation, AI or write functions. */
function acts_paper_buy_preflight($db,array $session,int $strategy,string $pair,int $lots,?int $fixtureNow=null): array
{
    $deny=static fn(string $reason,?string $pair=null):array=>['state'=>'REVIEW_REQUIRED','reason'=>$reason,'affected_pair'=>$pair,
        'projection'=>null,'guard_ready'=>false,'execution_allowed'=>false,'live'=>false];
    $owner=$session['acts_user_id']??null;$policy=acts_priced_market_policy($pair);
    if (!is_int($owner)||$owner<1||$strategy<1||$policy===null||$lots<1||$lots>10000||
        ($fixtureNow!==null&&(PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='test'))||!acts_can($db,$session,'strategy.enable')) { return $deny('INVALID_OR_UNAUTHORIZED'); }
    $quote=$policy['quote'];
    mysqli_query($db,'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    mysqli_begin_transaction($db);
    try {
        $control=mysqli_fetch_assoc(mysqli_query($db,"SELECT status FROM app_risk_control WHERE user=0 AND control_key='paper_entries' FOR UPDATE"));
        if ($control===null||!acts_paper_lock_identity($db,$owner)||!acts_can($db,$session,'strategy.enable')) { return $deny('CONTROL_OR_OWNER_UNVERIFIED'); }
        $cfg=mysqli_fetch_assoc(mysqli_execute_query($db,"SELECT LEAST(us.paper_max_notional,COALESCE(s.version_max_notional,us.paper_max_notional)) paper_max_notional
            FROM app_strategy s JOIN app_user_strategy us ON us.strategy_id=s.id AND us.user=? AND us.status=1
            WHERE s.id=? AND s.user=0 AND s.status=11 AND s.strategy_key=? AND s.quote_currency=? FOR UPDATE",
            [$owner,$strategy,$policy['strategy'],$quote]));
        if ($cfg===null) { return $deny('STRATEGY_UNAPPROVED_OR_DISABLED'); }
        $choices=acts_paper_buy_choices($db,$owner);
        if (count($choices)>100||!array_filter($choices,static fn(array $r):bool=>$r['pair']===$pair&&(int)$r['strategy_id']===$strategy)) {
            return $deny('PAIR_NOT_CONFIGURED_FOR_OWNER'); }
        $now=$fixtureNow??(int)floor(microtime(true)*1000);$bucket=intdiv($now,60000)*60000;
        if ($now<1000000000000) { return $deny('MARKET_TIME_UNVERIFIED'); }
        $mark=acts_paper_buy_mark($db,$pair,$now);
        if ($mark['state']!=='FRESH') { return $deny($mark['state'],$pair); }
        $price=$mark['price'];
        $rules=acts_paper_rule_current($db,$owner,$quote);$account=acts_account_paper_risk($db,$owner,$quote);
        if ($rules===null||$account===null) { return $deny('ACCOUNT_RISK_UNVERIFIED'); }
        $funded=acts_funded_equity_report($db,$owner,$quote);
        if ($funded['state']==='PRISTINE_SCOPE_UNFUNDED'&&$funded['baseline_state']==='AUTHORIZED_PRISTINE_UNFUNDED') {
            $equity=0;$peak=0;$principal=0;
        } elseif ($funded['state']==='RECORDED_SAMPLES_VERIFIED'&&$funded['baseline_state']==='AUTHORIZED_PRISTINE_BASELINE_SAMPLED_ONLY') {
            $latest=acts_priced_funding_int(mysqli_fetch_row(mysqli_execute_query($db,
                'SELECT MAX(bucket_ms) FROM app_paper_equity_evidence WHERE user=? AND quote=?',[$owner,$quote]))[0]??null,1000000000000,PHP_INT_MAX);
            if ($latest===null||$latest<$bucket-60000||$latest>$bucket) { return $deny('HISTORICAL_SAMPLE_STALE_OR_UNVERIFIED'); }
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
        if ($new===null||$opening===null||($wallet!==null&&$wallet['receipt_wallet_id']===null)) { return $deny('PAPER_FUNDING_UNVERIFIED'); }
        $cash=$wallet===null?$new:(int)$wallet['cash_minor'];$held=$wallet===null?0:(int)$wallet['lots'];
        $holds=acts_priced_order_holds($db,$owner,$pair);
        $cashHeld=(int)$holds['cash_held'];$sellHeld=(int)$holds['sell_lots'];$pending=(int)$holds['buy_lots'];
        if ($cashHeld<0||$cashHeld>$cash||$sellHeld<0||$sellHeld>$held||$pending<0) { return $deny('RESERVATION_BOOK_MISMATCH'); }
        $p=acts_paper_buy_projection($price,$lots,$held,$pending,$equity,$peak,$new,$rules['max_drawdown_bps']);
        if ($p===null) { return $deny('PROJECTION_UNVERIFIED'); }
        $amount=$p['notional_minor'];$fee=$p['fee_minor'];$usable=$cash-$cashHeld;
        $day=(int)mysqli_fetch_row(mysqli_execute_query($db,"SELECT COALESCE(SUM(CASE WHEN DATE(created)=UTC_DATE() THEN IF(side='buy',fee_minor,
            GREATEST(0,CAST(released_cost_minor AS SIGNED)+CAST(fee_minor AS SIGNED)-CAST(notional_minor AS SIGNED))) ELSE 0 END),0)
            FROM app_priced_fill WHERE user=? AND pair=? AND status=4",[$owner,$pair]))[0];
        $paperOpen=(int)$control['status']===1;
        $risk=acts_risk_evaluate(['mode'=>'paper','quote'=>$quote,'notional'=>acts_demo_amount($amount),'side'=>'buy','units'=>$lots],[
            'entries_open'=>$paperOpen,'approved_version'=>true,'enabled_for_user'=>true,'market_state'=>'fresh',
            'order_state_known'=>true,'quote'=>$quote,'paper_available'=>acts_demo_amount($usable),'estimated_fee'=>acts_demo_amount($fee),
            'order_limit'=>$cfg['paper_max_notional'],'current_exposure'=>acts_demo_amount($p['pair_exposure_before_minor']),
            'exposure_limit'=>acts_demo_amount($rules['pair_exposure_minor']),'daily_realized_loss'=>acts_demo_amount($day+$fee),
            'daily_loss_limit'=>acts_demo_amount($rules['pair_daily_loss_minor'])]);
        $ordinary=$amount>$opening?'DEMO_CAP':$risk['reason'];
        $accountReason=acts_paper_period_gate($account,$amount+$fee,$fee,true);
        $p+=['price_micros'=>$price,'lots'=>$lots,'candle_open_ms'=>$bucket-60000,'quote'=>$quote,'wallet_opening_minor'=>$opening,
            'current_principal_minor'=>$principal,'available_cash_minor'=>$usable,'reserved_cash_minor'=>$cashHeld,
            'pair_exposure_cap_minor'=>$rules['pair_exposure_minor'],'account_exposure_before_minor'=>$account['exposure'],
            'account_exposure_after_minor'=>$account['exposure']+$amount+$fee,'account_exposure_cap_minor'=>$account['exposure_cap'],
            'paper_open'=>$paperOpen,'ordinary_risk_reason'=>$ordinary,'account_risk_reason'=>$accountReason??'ACCOUNT_LIMITS_BELOW_CAP'];
        return ['state'=>'BUY_PREFLIGHT_MONITOR_ONLY','reason'=>'PREVIEW_NOT_TRADE_PERMISSION','affected_pair'=>$pair,'projection'=>$p,
            'guard_ready'=>false,'execution_allowed'=>false,'live'=>false];
    } catch(Throwable $e) { return $deny('PREFLIGHT_UNAVAILABLE'); }
    finally { mysqli_rollback($db); }
}
