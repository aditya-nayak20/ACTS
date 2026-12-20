<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { exit(64); }
require __DIR__ . '/../private/services/advanced_backtest.php';
try {
    if ($argc!==7 || !in_array($argv[2],['rsi','ema','compare'],true) ||
        !preg_match('/\A[0-9]{1,3}\z/',$argv[3]) ||
        !preg_match('/\A[0-9]{1,4}\z/',$argv[5]) || !preg_match('/\A[0-9]{1,4}\z/',$argv[6])) {
        throw new InvalidArgumentException('Usage: php scripts/advanced-backtest.php CSV rsi|ema|compare PERIOD CAPITAL FEE_BPS SLIPPAGE_BPS');
    }
    $capital=acts_risk_minor($argv[4]);
    if ($capital===null) { throw new InvalidArgumentException('Invalid fictional capital.'); }
    $bars=acts_backtest_read_csv($argv[1]);
    $report=$argv[2]==='compare'
        ? acts_advanced_backtest_compare($bars,(int)$argv[3],$capital,(int)$argv[5],(int)$argv[6])
        : acts_advanced_backtest_replay($bars,(int)$argv[3],$argv[2],$capital,(int)$argv[5],(int)$argv[6]);
    echo json_encode($report,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR,($e instanceof InvalidArgumentException ? $e->getMessage() : 'Advanced backtest failed.').PHP_EOL);
    exit(1);
}
