<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit; }
require __DIR__ . '/../private/services/backtest.php';

try {
    if ($argc!==8 || !preg_match('/\A[1-9][0-9]{0,2}(?:,[1-9][0-9]{0,2}){1,7}\z/',$argv[2]) ||
        !ctype_digit($argv[4]) || !ctype_digit($argv[5]) || !ctype_digit($argv[6]) || !ctype_digit($argv[7])) {
        throw new InvalidArgumentException(
            'Usage: php scripts/backtest-walk-forward.php CSV LOOKBACKS CAPITAL FEE_BPS SLIPPAGE_BPS CALIBRATION_ROWS TEST_ROWS');
    }
    $capital=acts_risk_minor($argv[3]);
    if ($capital===null) { throw new InvalidArgumentException('Capital must be a decimal string with at most two decimals.'); }
    $report=acts_backtest_walk_forward(acts_backtest_read_csv($argv[1]),array_map('intval',explode(',',$argv[2])),
        $capital,(int)$argv[4],(int)$argv[5],(int)$argv[6],(int)$argv[7]);
    echo json_encode($report,JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR,($e instanceof InvalidArgumentException ? $e->getMessage() : 'Walk-forward backtest could not run.') . PHP_EOL);
    exit(1);
}
