<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit; }
require __DIR__ . '/../private/services/market_data.php';
try {
    $command = $argv[1] ?? '';
    if ($command === 'markets' && $argc === 2) {
        $result = ['source'=>'CoinDCX public','execution_allowed'=>false,'markets'=>array_values(acts_market_catalog())];
    } elseif ($command === 'candles' && ($argc === 4 || $argc === 5) && ctype_digit($argv[4] ?? '20')) {
        $result = acts_market_candles($argv[2], $argv[3], (int) ($argv[4] ?? 20));
    } else {
        fwrite(STDERR, "Use: php scripts/market-data.php markets | candles PAIR INTERVAL [LIMIT]\n");
        exit(2);
    }
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
    if (isset($result['data_state']) && $result['data_state'] !== 'fresh') {
        exit(1);
    }
} catch (Throwable $e) {
    fwrite(STDERR, "Market data unavailable or invalid. NO TRADE.\n");
    exit(1);
}
