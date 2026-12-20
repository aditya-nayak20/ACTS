<?php
declare(strict_types=1);
require_once __DIR__ . '/backtest.php';

/*
 * Historical research only. RSI uses a rolling simple average of up/down
 * moves (Cutler's RSI); EMA uses integer thousandths of a minor price unit.
 * Signals consume this close and earlier closes. Fills occur next open.
 */
function acts_advanced_backtest_signals(array $bars,int $period,string $strategy): array
{
    acts_backtest_validate($bars,$period);
    if ($period<3 || !in_array($strategy,['rsi','ema'],true)) {
        throw new InvalidArgumentException('Choose rsi or ema and a period from 3 to 200.');
    }
    $signals=[];
    $gains=0; $losses=0;
    $fastPeriod=max(2,intdiv($period,2));
    $fast=$slow=$bars[0]['close']*1000;
    foreach ($bars as $i=>$bar) {
        $signals[$i]=null;
        if ($i===0) { continue; }
        $close=$bar['close'];
        if ($strategy==='rsi') {
            $delta=$close-$bars[$i-1]['close'];
            $gains+=max(0,$delta);
            $losses+=max(0,-$delta);
            if ($i>$period) {
                $expired=$bars[$i-$period]['close']-$bars[$i-$period-1]['close'];
                $gains-=max(0,$expired);
                $losses-=max(0,-$expired);
            }
            if ($i>=$period && $gains+$losses>0) {
                // Compare exact rational RSI with 30/70, avoiding floating point.
                if (100*$gains<=30*($gains+$losses)) { $signals[$i]='buy'; }
                elseif (100*$gains>=70*($gains+$losses)) { $signals[$i]='sell'; }
            }
        } else {
            $price=$close*1000;
            $fast=intdiv(2*$price+($fastPeriod-1)*$fast+intdiv($fastPeriod+1,2),$fastPeriod+1);
            $slow=intdiv(2*$price+($period-1)*$slow+intdiv($period+1,2),$period+1);
            if ($i>=$period) {
                $signals[$i]=$fast>$slow?'buy':($fast<$slow?'sell':null);
            }
        }
    }
    return $signals;
}

function acts_advanced_backtest_replay(array $bars,int $period,string $strategy,int $capital,int $feeBps,int $slipBps): array
{
    if ($capital<1 || $capital>99999999999 || $feeBps<0 || $feeBps>1000 || $slipBps<0 || $slipBps>1000) {
        throw new InvalidArgumentException('Invalid fictional capital, fee or slippage.');
    }
    $signals=acts_advanced_backtest_signals($bars,$period,$strategy);
    $cash=$capital; $held=0; $peak=$capital; $drawdown=0; $fees=0; $skips=0;
    $pending=null; $fills=[]; $equity=$capital;
    foreach ($bars as $i=>$bar) {
        if ($pending!==null) {
            $buy=$pending['side']==='buy';
            [$price,$fee]=acts_backtest_fill_terms($bar['open'],$buy,$feeBps,$slipBps);
            if (!$buy || $cash >= $price+$fee) {
                $cash+=$buy ? -$price-$fee : $price-$fee;
                $held=$buy ? 1 : 0;
                $fees+=$fee;
                $fills[]=$pending+['fill_time_ms'=>$bar['time'],'price_minor'=>$price,'fee_minor'=>$fee,
                    'slippage_minor'=>abs($price-$bar['open'])];
            } else { $skips++; }
            $pending=null;
        }
        $side=$signals[$i];
        if (($side==='buy' && $held===0) || ($side==='sell' && $held===1)) {
            $pending=['side'=>$side,'signal_time_ms'=>$bar['time']];
        }
        $equity=$cash+$held*$bar['close'];
        $peak=max($peak,$equity);
        $drawdown=max($drawdown,acts_backtest_drawdown_bps($peak,$equity));
    }
    return ['mode'=>'offline_research','execution_allowed'=>false,'strategy'=>$strategy,'period'=>$period,
        'rows'=>count($bars),'capital_minor'=>$capital,'ending_cash_minor'=>$cash,'ending_equity_minor'=>$equity,
        'net_pnl_minor'=>$equity-$capital,'max_close_to_close_drawdown_bps'=>$drawdown,'fees_paid_minor'=>$fees,
        'open_units'=>$held,'fills_count'=>count($fills),'cash_rejections'=>$skips,'last_signal_not_filled'=>$pending,
        'fills'=>$fills];
}

function acts_advanced_backtest_compare(array $bars,int $period,int $capital,int $feeBps,int $slipBps): array
{
    return ['mode'=>'offline_strategy_comparison','execution_allowed'=>false,'period'=>$period,
        'results'=>[
            'rsi'=>acts_advanced_backtest_replay($bars,$period,'rsi',$capital,$feeBps,$slipBps),
            'ema'=>acts_advanced_backtest_replay($bars,$period,'ema',$capital,$feeBps,$slipBps),
            'sma'=>acts_backtest_replay($bars,$period,$capital,$feeBps,$slipBps),
        ]];
}
