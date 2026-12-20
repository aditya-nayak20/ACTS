<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit; }
require __DIR__ . '/../private/services/backtest.php';

try {
    if (($argc !== 6 && $argc !== 7) || !preg_match('/\A[1-9][0-9]{0,2}(?:,[1-9][0-9]{0,2}){0,7}\z/',$argv[2]) ||
        !ctype_digit($argv[4]) || !ctype_digit($argv[5]) || ($argc===7 && !preg_match('/\A[0-9]{2}\z/',$argv[6]))) {
        throw new InvalidArgumentException('Usage: php scripts/backtest.php CSV LOOKBACK[,LOOKBACK...] CAPITAL FEE_BPS SLIPPAGE_BPS [CALIBRATION_PERCENT]');
    }
    $capital=acts_risk_minor($argv[3]);
    if ($capital === null) { throw new InvalidArgumentException('Capital must be a decimal string with at most two decimals.'); }
    $lookbacks=array_map('intval',explode(',',$argv[2]));
    $bars=acts_backtest_read_csv($argv[1]);
    if ($argc===7) {
        $report=acts_backtest_holdout($bars,$lookbacks,$capital,(int)$argv[4],(int)$argv[5],(int)$argv[6]);
    } else {
        $report=count($lookbacks)===1
            ? acts_backtest_replay($bars,$lookbacks[0],$capital,(int)$argv[4],(int)$argv[5])
            : acts_backtest_compare($bars,$lookbacks,$capital,(int)$argv[4],(int)$argv[5]);
    }
    echo json_encode($report,JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR,($e instanceof InvalidArgumentException ? $e->getMessage() : 'Backtest could not run.') . PHP_EOL);
    exit(1);
}
