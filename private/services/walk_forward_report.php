<?php
declare(strict_types=1);

function acts_walk_amount(int $minor): string
{
    $value=abs($minor);
    return ($minor<0 ? '-' : '').sprintf('%d.%02d',intdiv($value,100),$value%100);
}

/* Export computed values only; never copy CSV contents or a user-supplied filename. */
function acts_walk_forward_csv(array $report): string
{
    $out=fopen('php://temp','w+b');
    if ($out===false) { throw new RuntimeException('Report could not be opened.'); }
    try {
        $write=static function (array $row) use ($out): void {
            if (fputcsv($out,$row,',','"','',"\r\n")===false) { throw new RuntimeException('Report could not be written.'); }
        };
        $write(['window','calibration_start_utc','calibration_end_utc','test_start_utc','test_end_utc',
            'lookback','fictional_starting_cash','fee_bps','slippage_bps','net_pnl','fees_paid','drawdown_percent',
            'demo_fills','unused_trailing_candles','buy_hold_net_pnl','strategy_minus_buy_hold']);
        $utc=static fn(int $ms): string => gmdate('Y-m-d H:i:s',intdiv($ms,1000));
        foreach ($report['windows'] as $i=>$w) {
            $write([$i+1,$utc($w['calibration_first_open_ms']),$utc($w['calibration_last_open_ms']),
                $utc($w['validation_first_open_ms']),$utc($w['validation_last_open_ms']),
                $w['selected_lookback'],acts_walk_amount($report['capital_per_window_minor']),
                $report['fee_bps'],$report['slippage_bps'],acts_walk_amount($w['net_pnl_minor']),
                acts_walk_amount($w['fees_paid_minor']),acts_walk_amount($w['max_close_to_close_drawdown_bps']),
                $w['fills_count'],$report['unused_trailing_rows'],
                $w['buy_hold_pnl_minor']===null ? '' : acts_walk_amount($w['buy_hold_pnl_minor']),
                $w['strategy_minus_buy_hold_minor']===null ? '' : acts_walk_amount($w['strategy_minus_buy_hold_minor'])]);
        }
        rewind($out);
        $contents=stream_get_contents($out);
        if ($contents===false) { throw new RuntimeException('Report could not be read.'); }
        return $contents;
    } finally { fclose($out); }
}
