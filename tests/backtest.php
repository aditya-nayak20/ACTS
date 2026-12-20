<?php
declare(strict_types=1);
require __DIR__ . '/../private/services/backtest.php';

function verify_backtest(bool $ok,string $message): void
{
    if (!$ok) { fwrite(STDERR,$message . PHP_EOL); exit(1); }
}
$bars=acts_backtest_read_csv(__DIR__.'/fixtures/backtest_demo.csv');
$got=acts_backtest_replay($bars,2,10000,100,100);
verify_backtest($got['fills_count']===3 && $got['execution_allowed']===false,'Unexpected simulated fill count.');
verify_backtest($got['fills'][0]['signal_time_ms']===$bars[2]['time'] &&
    $got['fills'][0]['fill_time_ms']===$bars[3]['time'] && $got['fills'][0]['price_minor']===2020 &&
    $got['fills'][0]['fee_minor']===21,'Look-ahead or cost model regression.');
verify_backtest($got['fills'][1]['side']==='sell' && $got['fills'][1]['price_minor']===594 &&
    $got['ending_cash_minor']===8036 && $got['ending_equity_minor']===8936 &&
    $got['net_pnl_minor']===-1064 && $got['max_close_to_close_drawdown_bps']===1453,'PnL or drawdown regression.');
verify_backtest($got===acts_backtest_replay($bars,2,10000,100,100),'Same input should produce the same report.');
$short=acts_backtest_replay(array_slice($bars,0,4),2,10000,100,100);
verify_backtest($short['fills_count']===1 && $short['last_signal_not_filled']['side']==='sell',
    'Last signal filled without a following bar.');
$low=acts_backtest_replay($bars,2,400,100,100);
verify_backtest($low['fills_count']===0 && $low['cash_rejections']>0,'Insufficient paper capital accepted.');
foreach (['duplicate','gap','wrong_ohlc'] as $case) {
    $bad=$bars;
    if ($case==='duplicate') { $bad[3]['time']=$bad[2]['time']; }
    elseif ($case==='gap') { $bad[3]['time']+=1000; }
    else { $bad[3]['high']=1; }
    $refused=false;
    try { acts_backtest_replay($bad,2,10000,100,100); }
    catch (InvalidArgumentException $e) { $refused=true; }
    verify_backtest($refused,'Bad input accepted: '.$case);
}
echo "PASS: chronological replay, next-open fills, fee/slippage, drawdown, cash and bad data.\n";

$comparison=acts_backtest_compare($bars,[2,3],10000,100,100);
verify_backtest($comparison['execution_allowed']===false && $comparison['warmup_rows']===3 &&
    $comparison['first_signal_candle_open_ms']===$bars[3]['time'] && $comparison['evaluation_rows']===4,
    'Comparison lacks one shared evaluation window.');
foreach ($comparison['results'] as $i=>$summary) {
    $isolated=acts_backtest_replay($bars,$i+2,10000,100,100,3);
    foreach ($summary as $key=>$value) {
        verify_backtest($value===$isolated[$key],'Comparison summary differs from isolated replay: '.$key);
    }
    foreach ($isolated['fills'] as $fill) {
        verify_backtest($fill['signal_time_ms'] >= $bars[3]['time'] &&
            $fill['fill_time_ms'] > $fill['signal_time_ms'],'Comparison traded during warm-up or looked ahead.');
    }
}
verify_backtest($got['fills_count']!==$comparison['results'][0]['fills_count'],'Earlier start changed neither result nor fills.');
$reverse=acts_backtest_compare($bars,[3,2],10000,100,100);
verify_backtest($reverse['results']===array_reverse($comparison['results']),'Comparison depends on input order.');
foreach ([[2,2],[2,6],[1,3],[2,201]] as $settings) {
    $refused=false;
    try { acts_backtest_compare($bars,$settings,10000,100,100); }
    catch (InvalidArgumentException $e) { $refused=true; }
    verify_backtest($refused,'Invalid lookback comparison was accepted.');
}
echo "PASS: same-window offline comparison, independent runs, no warm-up fills, and invalid settings.\n";

$holdout=acts_backtest_holdout($bars,[3,2],10000,100,100,72);
$later=$holdout['validation'];
verify_backtest($holdout['execution_allowed']===false && $holdout['selected_lookback']===2 &&
    $holdout['calibration']['last_candle_open_ms']===$bars[4]['time'] &&
    $holdout['first_validation_candle_open_ms']===$bars[5]['time'] &&
    $later['fills_count']===1 && $later['fills'][0]['signal_time_ms']===$bars[5]['time'] &&
    $later['fills'][0]['fill_time_ms']===$bars[6]['time'],
    'Validation traded on a warm-up candle or did not start on the later period.');
$changed=$bars;
$changed[6]=['time'=>$bars[6]['time'],'open'=>1800,'close'=>1800,'high'=>1800,'low'=>1800];
$alternative=acts_backtest_holdout($changed,[3,2],10000,100,100,72);
verify_backtest($alternative['calibration']===$holdout['calibration'] &&
    $alternative['selected_lookback']===$holdout['selected_lookback'] &&
    $alternative['validation']['net_pnl_minor']!==$later['net_pnl_minor'],
    'Later prices influenced calibration, or validation ignored them.');
$pendingAtSplit=$bars;
$pendingAtSplit[4]=['time'=>$bars[4]['time'],'open'=>1400,'close'=>1400,'high'=>1400,'low'=>1400];
$trainOnly=acts_backtest_replay(array_slice($pendingAtSplit,0,5),2,10000,100,100,3);
$splitCheck=acts_backtest_holdout($pendingAtSplit,[2,3],10000,100,100,72);
verify_backtest($trainOnly['last_signal_not_filled']['side']==='buy' &&
    $splitCheck['validation']['fills_count']===0,'Last calibration signal crossed the split.');
$gap=$bars;
$gap[5]['time']+=1000;
foreach ([[$bars,49],[$bars,90],[$gap,72]] as [$sample,$percent]) {
    $refused=false;
    try { acts_backtest_holdout($sample,[2,3],10000,100,100,$percent); }
    catch (InvalidArgumentException $e) { $refused=true; }
    verify_backtest($refused,'Invalid split or a gap at the boundary was accepted.');
}
echo "PASS: offline holdout uses later candles without influencing selection or carrying warm-up trades.\n";

$walkBars=acts_backtest_read_csv(__DIR__.'/fixtures/walk_forward_demo.csv');
$walk=acts_backtest_walk_forward($walkBars,[2,3],10000,100,100,5,2);
$windows=$walk['windows'];
verify_backtest($walk['execution_allowed']===false && $walk['test_window_count']===2 &&
    $walk['unused_trailing_rows']===0 &&
    $walk['positive_windows']+$walk['negative_windows']+$walk['flat_windows']===2,
    'Incorrect walk-forward summary.');
foreach ($windows as $i=>$window) {
    $start=5+2*$i;
    verify_backtest($window['calibration_first_open_ms']===$walkBars[2*$i]['time'] &&
        $window['calibration_last_open_ms']===$walkBars[$start-1]['time'] &&
        $window['validation_first_open_ms']===$walkBars[$start]['time'] &&
        $window['validation_last_open_ms']===$walkBars[$start+1]['time'],
        'Calibration or validation windows overlap incorrectly.');
}
$future=$walkBars;
$future[8]=['time'=>$walkBars[8]['time'],'open'=>1500,'close'=>1500,'high'=>1500,'low'=>1500];
$other=acts_backtest_walk_forward($future,[2,3],10000,100,100,5,2)['windows'];
verify_backtest($other[0]===$windows[0] && $other[1]['selected_lookback']===$windows[1]['selected_lookback'] &&
    $other[1]['net_pnl_minor']!==$windows[1]['net_pnl_minor'],'Future data changed selection or was ignored by evaluation.');
$tail=$walkBars;
$tail[]=['time'=>$walkBars[8]['time']+60000,'open'=>1500,'close'=>1500,'high'=>1500,'low'=>1500];
$withTail=acts_backtest_walk_forward($tail,[2,3],10000,100,100,5,2);
verify_backtest($withTail['unused_trailing_rows']===1 && $withTail['windows']===$windows,
    'An incomplete validation window was executed.');
$refused=false;
try { acts_backtest_walk_forward($walkBars,[2,3],10000,100,100,5,3); }
catch (InvalidArgumentException $e) { $refused=true; }
verify_backtest($refused,'A single validation window was accepted as walk-forward.');
echo "PASS: walk-forward independent windows, no future leakage and explicit incomplete tail.\n";

verify_backtest($windows[0]['buy_hold_pnl_minor']===389 && $windows[1]['buy_hold_pnl_minor']===-23 &&
    $windows[0]['strategy_minus_buy_hold_minor']===0 && $windows[1]['strategy_minus_buy_hold_minor']===0,
    'Buy-and-hold used the wrong entry, fees or final price.');
$flatBars=array_map(static fn(array $bar): array =>
    ['time'=>$bar['time'],'open'=>1000,'high'=>1000,'low'=>1000,'close'=>1000],$walkBars);
$flatBench=acts_backtest_walk_forward($flatBars,[2,3],10000,100,100,5,2)['windows'][0];
verify_backtest($flatBench['net_pnl_minor']===0 && $flatBench['buy_hold_pnl_minor']===-21 &&
    $flatBench['strategy_minus_buy_hold_minor']===21,'Benchmark was incorrectly tied to strategy entries.');
$lowBench=acts_backtest_walk_forward($walkBars,[2,3],450,100,100,5,2)['windows'][0];
verify_backtest($lowBench['buy_hold_pnl_minor']===null && $lowBench['strategy_minus_buy_hold_minor']===null,
    'Unaffordable benchmark was counted as a valid comparison.');
echo "PASS: buy-and-hold next-open entry, matching costs, and unaffordable benchmark.\n";
