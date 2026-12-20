<?php
declare(strict_types=1);
require __DIR__ . '/../private/services/advanced_backtest.php';
function check_advanced(bool $ok,string $message): void
{
    if (!$ok) { fwrite(STDERR,$message.PHP_EOL); exit(1); }
}
function advanced_bars(array $prices): array
{
    return array_map(static fn($v,$i)=>['time'=>1800000000000+$i*60000,'open'=>$v,'high'=>$v,'low'=>$v,'close'=>$v],
        $prices,array_keys($prices));
}
$bars=advanced_bars([1000,900,800,700,600,700,800,900,1000,1100,1000,900]);
foreach (['rsi','ema'] as $strategy) {
    $signals=acts_advanced_backtest_signals($bars,3,$strategy);
    $short=array_slice($bars,0,8);
    check_advanced(array_slice($signals,0,8)===acts_advanced_backtest_signals($short,3,$strategy),'Future leakage.');
    check_advanced(array_slice($signals,0,3)===[null,null,null],'Signals before warmup.');
    $report=acts_advanced_backtest_replay($bars,3,$strategy,100000,100,100);
    check_advanced($report['execution_allowed']===false && $report['fills_count']>0,'Expected offline fills.');
    foreach ($report['fills'] as $fill) {
        check_advanced($fill['fill_time_ms']-$fill['signal_time_ms']===60000 && $fill['fee_minor']>0 &&
            $fill['slippage_minor']>0,'Non-next-open fill or missing costs.');
    }
    $poor=acts_advanced_backtest_replay($bars,3,$strategy,1,100,100);
    check_advanced($poor['fills_count']===0 && $poor['cash_rejections']>0,'Unaffordable fill.');
}
$rsi=acts_advanced_backtest_replay($bars,3,'rsi',100000,100,100);
check_advanced($rsi['fills'][0]['signal_time_ms']===$bars[3]['time'] &&
    $rsi['fills'][0]['price_minor']===606 && $rsi['fills'][0]['fee_minor']===7,'Incorrect exact RSI fill.');
$flat=advanced_bars(array_fill(0,8,1000));
check_advanced(acts_advanced_backtest_replay($flat,3,'rsi',10000,0,0)['fills_count']===0 &&
    acts_advanced_backtest_replay($flat,3,'ema',10000,0,0)['fills_count']===0,'Flat-series signal.');
$broken=$bars; $broken[5]['time']+=1;
try { acts_advanced_backtest_signals($broken,3,'ema'); check_advanced(false,'Invalid gaps accepted.'); }
catch (InvalidArgumentException $expected) {}
check_advanced(acts_backtest_drawdown_bps(8000000000000000000,4000000000000000000)===5000,'Large drawdown overflow.');
$compare=acts_advanced_backtest_compare($bars,3,100000,100,100);
check_advanced(array_keys($compare['results'])===['rsi','ema','sma'] && !$compare['execution_allowed'],'Comparison missing variants.');
echo "PASS: offline RSI/EMA/SMA, chronological signals, exact costs, affordability and flat/gap handling.\n";
