# Master Trading Rules: implementation roadmap

The numbered register in `private/data/master_trading_rules.json` preserves the
150 requested rules across 13 categories. Admin Status → Master Trading Rules
displays it with five deliberately conservative labels. "Existing foundation"
means related code exists but not every requested behavior is enforced, not
that a particular test or real account has been verified. "Preview" means
read-only analytical output, not an entry or exit condition. The catalog is
documentation metadata, not a source of trade permissions or risk parameters.

## Development order

| Phase | Work to complete | Acceptance requirement |
|---|---|---|
| 1 | Rule register, closed-candle market-analysis preview | All IDs 1–150, 13 groups; authenticated non-mutating page; stale/gapped/invalid data produces Review Required. |
| 2 | Capital and risk guardrails: position sizing, risk/reward, daily/weekly/monthly losses, drawdown, open orders, portfolio and asset limits | Versioned and validated DB settings; separate quote assets and environments; atomic enforcement at paper and demo entry, conservative handling of unknown balance/exposure. |
| 3 | Technical indicators and market context: EMA/SMA, RSI, MACD, ATR, VWAP, bands, multi-timeframe alignment, candle/chart patterns, volume/order-book/liquidity and sentiment | Defined formula, timeframe and data source; no look-ahead or fabricated data; missing or stale inputs block signals. |
| 4 | Strategy entry/exit controls: approval, target, protective exits, trailing stops, partial profit, time exit, trend reversal and cooldown | Deterministic approved versions; audit, no duplicate submission, fail closed on new entries; protective exits separately reviewed. |
| 5 | Strategy research: costs, out-of-sample, walk-forward, regimes, win rate, profit factor, expected result and drawdown | Chronological data and tests; no claim of guaranteed profit; never activate unapproved strategies. |
| 6 | Order reconciliation and reliability: valid quote, precision, status, partial fills, retry handling, wallet evidence and restart recovery | Sandbox account testing and explicit reconciliation; ambiguous status requires review. |
| 7 | AI advisor and performance review: independent suggestions, explanations, journal, weekly/monthly reports, drift monitoring | OpenRouter Free only, no autonomous training or strategy edits, no risk override or execution authority. |
| 8 | Advanced research and live-readiness checks | Spot only; leverage/funding/liquidation and futures-position inputs are not required for spot. Live execution stays OFF; actual account checks, 10–15 day demo pilot and separate human decision remain required. |

## Market-analysis preview (phase 1)

Choose a saved CoinDCX pair, interval, lookback period (2–50) and trend tolerance
in basis points (1–10000). This is a temporary read-only input, not a database
strategy or financial recommendation. For example, a lookback of 14 requires
15 consecutive closed candles. The change from the first close to the last
close is classified up, down or sideways relative to the configured tolerance.
The prior high/low range excludes the latest candle. Simple ATR is the mean of
the period's true ranges; it is not Wilder ATR. Candle body direction is a
descriptive price-action measure, not a complete pattern library. All metrics
are approximate presentation values, never money calculations.

Missing, stale, gapped, future/unclosed, malformed or insufficient data returns
Review Required. The preview never generates a Buy/Sell order or approves
a strategy. It uses the existing authenticated candle history reader and
does not fetch an exchange or access secrets.

## Test boundary

`tests/master_trading_rules.php` checks all catalog IDs and evidence paths,
known up/down/sideways calculations, true range, rejection cases and the
non-executing result. `tests/account_smoke.sh` checks the real page permissions,
GET-only behavior, missing history and invalid input handling. Local setup,
actual demo trading and continuous pilot verification are separate.

### Additional technical preview

Rules 16, 18 and 19 now have read-only indicator calculations: MACD with
12/26-period SMA-seeded EMAs and a 9-period signal (minimum 34 closed candles),
rolling volume-weighted typical candle price (unavailable for zero volume),
and Bollinger bands using the selected period and two population standard
deviations. These display-only approximations are not trading signals. Tests
cover flat and linear histories, insufficient MACD data and zero volume.

The [rule folder](../rule/README.md) contains one note per category with every
original numbered requirement, its current conservative development status
and pointers to the relevant code.
