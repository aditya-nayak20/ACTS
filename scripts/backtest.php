<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit; }
require __DIR__ . '/../private/services/backtest.php';

try {
    if ($argc !== 6 || !ctype_digit($argv[2]) || !ctype_digit($argv[4]) || !ctype_digit($argv[5])) {
        throw new InvalidArgumentException('Usage: php scripts/backtest.php CSV LOOKBACK CAPITAL FEE_BPS SLIPPAGE_BPS');
    }
    $capital=acts_risk_minor($argv[3]);
    if ($capital === null) { throw new InvalidArgumentException('Capital must be a decimal string with at most two decimals.'); }
    $report=acts_backtest_replay(acts_backtest_read_csv($argv[1]),(int)$argv[2],$capital,(int)$argv[4],(int)$argv[5]);
    echo json_encode($report,JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR,($e instanceof InvalidArgumentException ? $e->getMessage() : 'Backtest could not run.') . PHP_EOL);
    exit(1);
}
