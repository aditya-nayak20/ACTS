<?php
declare(strict_types=1);
function CandleHistory($db,string $pair,string $interval,int $stamp,bool $lock=false): ?array
{
    return mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT pair,candle_interval,open_time_ms,open_price,high_price,low_price,close_price,volume,fetched_ms,source
        FROM app_candle_history WHERE user=0 AND status=1 AND pair=? AND candle_interval=? AND open_time_ms=?'.($lock?' FOR UPDATE':''),
        [$pair,$interval,$stamp])) ?: null;
}
function CandleHistories($db,array $filter): array
{
    $limit=$filter['limit']??100;
    if (!is_int($limit)||$limit<1||$limit>1000) { return []; }
    return mysqli_fetch_all(mysqli_execute_query($db,'SELECT pair,candle_interval,open_time_ms,open_price,high_price,low_price,close_price,volume,fetched_ms,source
        FROM app_candle_history WHERE user=0 AND status=1 AND pair=? AND candle_interval=? ORDER BY open_time_ms DESC LIMIT '.$limit,
        [$filter['pair'],$filter['interval']]),MYSQLI_ASSOC);
}
function CandleHistoryNew($db,array $f): bool
{
    mysqli_execute_query($db,"INSERT INTO app_candle_history (user,status,created,created_at,modified,modified_at,`by`,pair,candle_interval,open_time_ms,
        open_price,high_price,low_price,close_price,volume,fetched_ms,source)
        VALUES (0,1,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),0,?,?,?,?,?,?,?,?,?,'CoinDCX public')",
        [$f['pair'],$f['interval'],$f['open_time_ms'],$f['open'],$f['high'],$f['low'],$f['close'],$f['volume'],$f['fetched_ms']]);
    return mysqli_affected_rows($db)===1;
}
// History is immutable; no rewriting or permanent deletion.
function CandleHistoryUpdate($db,array $f): bool { return false; }
function CandleHistoryStat($db,int $id,int $status): bool { return false; }
