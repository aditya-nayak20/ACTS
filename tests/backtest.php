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
