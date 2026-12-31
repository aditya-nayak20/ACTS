# ACTS — Pending Feature List

Last review: 30 Dec 2026, 23:20 IST. Main branch. Live Trading remains OFF.

| Order | Feature | Current evidence | Next completion condition |
|---|---|---|---|
| 1 | Automatic sampled paper equity monitoring | Code pushed `16af421`; PHP lint/pure checks and MySQL 8.0/8.4 foundation CI completed successfully (run 52728662371). | Windows owner-scoped task preview and local schedule acceptance, actual fresh candle samples and failure states. |
| 2 | Maximum drawdown entry enforcement | Implemented in migration 067 / main `48f04ffe`: all four priced BUY paths use the shared transactional gate. Both MySQL 8.0/8.4 synthetic CI passed incl. 180-minute gate-ON dual-quote soak (main `b8b39d3`) and independent enabled-gate backup/restore continuation to 720 virtual minutes (CI 52806055888). Default gate OFF. | Local backup/restore, explicit operator acceptance/enable and real-market paper soak; retain complete source verification. Legacy histories with missing proof fail closed when gate is ON; no historical retrofit. |
| 3 | Paper automation local acceptance | Code and previous CI synthetic timeline tested; real local acceptance pending. | Backup/restore, local verified data, approved strategy, scheduler, auto buys/sells only on valid signals, balance/fees/orders/reconciliation and protective exits, documented actual test. |
| 4 | External demo account setup | Binance Spot Testnet/Bybit Demo adapters and read-only readiness implemented; actual accounts unverified. | Local sandbox keys, account permissions, dynamic data/filters, opening wallet baseline; no real money. |
| 5 | Demo order lifecycle and pilot | Some code and fixture tests exist; actual virtual fills and sustained pilot unverified. | Verify sandbox-only automatic/manual orders and exact fills, fees, wallet/position reconciliation, risk caps, protective exits, recovery and audit; 10–15 day logged pilot. |
| 6 | Live safety preparation | Locked read-only diagnostics/fixture review exist; new per-provider dynamic demo pilot coverage, unresolved-order and fill/P&L evidence panel added. Real live release not implemented/authorized. | Independent paper/demo safety results, full risk/reconciliation and secure readiness review; no live activation or real-money order execution. |

## Drawdown enforcement safety requirements (historical design record)

- The existing 1,000 latest snapshot preview is a **diagnostic**, not proof of an all-time high-water mark. A rolling window must not cause a drawdown cap to reset.
- Use durable immutable verified equity evidence per owner and quote, including explicit funding/principal provenance and a peak that survives restarts. Treat any historical snapshot whose funding composition cannot be established as preview-only; do not guess or fabricate starting P&L.
- A verified baseline/bootstrap must exist before new risk is accepted. Existing paper users with missing history should remain pending or blocked; create a safe explicit paper wallet/baseline setup for new accounts rather than bypassing risk. An additional wallet/funding must not silently erase previous losses. Review cashflow-adjusted high-water design and migration compatibility.
- Read the actual current wallet/ledger, candle provenance, caps and risk evidence in the same locked transaction as the paper order. Unknown, stale, inconsistent, missing, overflow, or breached cap means no new buy/reservation/fill. Check projected costs, not just historical sample. Matching idempotent replays must not create another fill. New drawdown gate does not add a sell or cancel block; all earlier controls remain.
- Prove threshold boundary, rounding conservatism, stale data, funding change, long history, owner/quote isolation, replay, first wallet bootstrap, existing reserve fill, protective exit and scheduler behavior with isolated tests. Don't mark done only on a PHP syntax pass.

## Dynamic data follow-up

- Fixed-price DEMO writes restricted to isolated test DB; normal local route retains read-only legacy history and points to market-priced paper trading. Actual dynamic market values must come from verified provider data, never invented prices.
- Market worker and chart defaults now read saved active plans, open holdings and pending orders from DB, with optional explicit operator pair supplements; empty/over-capacity settings fail closed. Owner-scoped chart selection never defaults to another user. Actual MySQL 8.0/8.4 foundation and Windows preflight CI PASS (52733491962, 52733492019); local verification pending. Migration 059 adds append-only opening principal receipts for new priced wallets, atomic with wallet creation, plus an owner-scoped exact historical fill replay. Migrations 060–061 add future-only owner+quote capital settings; runtime reconciliation uses each wallet receipt. No fabricated legacy receipts or backfill. Existing unattested wallets remain explicitly review-required. Later migrations 062–067 implemented population proof, pristine consent and default-OFF drawdown settlement integration; see updates below. Local acceptance remains pending.

## Standing development rules
Procedural PHP, MySQLi/MySQL, dynamic DB-backed owner settings and data, no dummy trading prices at runtime, no paid dependencies/Ollama/AI self-learning. Preserve approved strategy and Risk Manager; do not force orders. Test fixtures are separate. Never touch existing local data without verified backup and authorized setup. Continue highest unblocked task one by one; if PC unavailable, complete cloud coding/testing and mark local acceptance honestly pending.

## Live readiness demo evidence (read-only)

The locked Live Trading page now shows the signed-in admin's saved enabled demo plans, exact DB-backed per-provider journal coverage over the previous 15 complete UTC days, longest continuous run, unresolved orders, missing terminal fill records and integrity of saved P&L evidence. No hardcoded traded pair, dummy balance, API credential loading or exchange requests. Even complete 10-day stored coverage and reconciled disposals require a separate review: current remote account identity, scheduler uptime, external activity, balance/fees, strategy revision provenance and actual paper/demo acceptance are not established by this local history. Test mode remains explicitly fixture-only, Live OFF and no order transport.

## Priced wallet funding provenance — historical implementation notes

The following earlier incremental notes describe status at each milestone, not the current top-level status.

Read-only diagnostic after verified backup/migration: `php scripts/check-paper-funding.php OWNER_ID`. New receipts bind owner, wallet ID, pair, quote, opening amount and creation epoch. The digest is a consistency check, not a privileged-DB signature. A missing receipt is **unattested** even if exact fills reproduce current balances using the historical contract; do not infer or backfill a trusted opening. The bounded audit does not modify balances, change risk, permit trading or claim all-history drawdown. Owner+quote prospective settings are saved under paused-account locking; next bind per-sample funding composition and preserve history/peak across new wallet funding.

Migration 062 adds append-only funding-bound equity evidence with verified sampled peak across growing wallet populations; old missing samples remain review-required. Paged audit now checks every saved sample (50-wallet/5,000-fill safeguards remain; no rolling cutoff) and never claims all-history readiness; guard stays OFF. Next: durable efficient verification, pristine bootstrap, explicit legacy transition and safe buy-only settlement gate.

Indexed all-history funded-equity scanning and pristine/legacy scope preflight are implemented. Repeated historical fill prefixes reuse proof only inside the current consistent read; batch exact historical marks remain verified. Any prior fill before the first proof remains baseline-review required. The entry gate is OFF pending authorized bootstrap and efficient buy-path integration.

Migration 063 adds explicit signed-in owner/quote pristine baseline approval under existing paused settlement locks, with no wallet/funding/sample/peak creation or historical retrofit. Current evidence status distinguishes approved empty and sampled scopes from legacy or preapproval history. Guard remains OFF; efficient verified buy-only transactional preflight/enforcement and explicit safe legacy transition remain pending.

Read-only locked BUY preflight now projects fresh verified equity, actual/pristine prospective principal, fees, reserved cash, pair/account exposure and dynamic drawdown cap. Saved owner pair and approved strategy mandatory; missing/stale data or baseline are explicit review reasons. Pending: integrate verified performant buy-only guard (immediate, reserved and automatic entry paths) and explicit legacy transition; preflight still monitor-only and no exits/cancels affected.

Transaction-local BUY candidate calculation now supports exact DB candle/close matching and partial reservation hold release, with independent rollback-only preview. Real reserved-fill comparison on isolated CI remains separate from actual runtime integration. The drawdown entry gate remains OFF; next implement/test performant buy-only enforcement across immediate, reserve-creation, partial reserved and automatic entry paths without changing exits/cancellation or falsely approving legacy history.

New BUY reserve creation and automatic BUY candidate preflights now share locked verified arithmetic. New reserve projects actual max per-lot hold, no immediate fee, pessimistic future fill costs. Auto candidate requires runtime/owner plan, exact strategy rule and DB 3-candle signal, feed freshness/latch/price, duplicate journal prevention and protective-exit priority. Trusted candidates recheck DB close after evaluation. Monitor-only, no actual entry path invokes these adapters; next durable efficient history/opt-in gate and explicit legacy transition before fully tested BUY-only enforcement.

Migration 064 records durable append-only owner/quote full-history proof checkpoints under paused settlement locking. Complete replay validates all earlier anchor counts, proof-chain hashes, historic gain, and approved baseline; removal of an anchored sample plus its proof with a newer replacement cannot silently reset peak. No incremental-performance claim: the complete source audit remains mandatory. Next durable efficient/verifiable suffix advance, explicit opt-in/legacy transition and complete gated BUY path wiring; no active entry gate or exit/cancel change.


Migration 065 adds explicitly confirmed immutable owner/quote readiness opt-in
under paused settlement locks, only for a complete verified sampled
checkpoint and pristine authorization. Opt-in is permanently monitor-only;
it neither enables entries nor changes any funding/peak. Legacy or corrupted
history fails closed for readiness and has no synthetic transition. Next:
pristine pre-first-entry opt-in design, performant full-integrity history
verification and complete transactional BUY-only gate wiring/testing before
activation. No exit/cancel or live change.


Migration 066 adds separately authorized pre-first-entry pristine readiness,
with empty account proof under paused locks, no artificial capital/peak
or checkpoint, full post-consent evidence replay and explicit awaiting
first sample status. Readiness cannot be switched between pristine and
sampled paths or retroactively manufactured. No actual entry guard is ON.
Next: unified admission status and transactional guarded BUY wiring (all
four entry paths tested together), efficient historical audit, explicit
legacy execution policy, no exit/cancel restrictions.


Migration 067 integrates one DB-backed default-OFF additional drawdown
gate at the common priced BUY settlement entry point, covering manual
market, reserve creation, partial reserved fill and automatic BUY with
isolated ON/OFF tests. Explicit owner/quote readiness + full verified
source history and exact current-minute sample/marks mandatory when ON;
actual admission never bypasses current risk controls. Protective SELL
and cancellation unchanged. Existing auto BUY attempts an equity capture
before evaluation. Pending: local backup/migration acceptance and
separate deliberate enable, verified real-market scheduler soak, durable
efficient historical verification and performance evaluation, continuous
risk/legacy review (no historical retrofits), demo/live separate. Live OFF.

Gate-ON separate 180-virtual-minute dual-quote soak covers successive
auto BUY/capture, one outage, concurrent same-key settlement, old-source
tamper and independent quote/owner status, verified checkpoint reconnect.
Additional clock check before commit and explicit settlement transaction
isolation protect the exact-candle window; automatic key is checked against
the deterministic plan/candle key when gate ON. Actual real-market
scheduler soak, verified local deployment, deliberate gate-enable decision,
and efficient full-integrity history verification remain pending.

Gate-ON actual private dump/empty restore now retains enabled control,
paused entries, exact historical receipts/checkpoints, open INR reservation
and funded positions. Both isolated branches continue to 720 virtual
minutes with exact economic-state comparison and independent full proof
verification. Actual BUY reuses one complete source-backed report inside
the same settlement transaction (no integrity weakening or cross-call
cache). Pending: real local migration/backup verification, operator
deliberate enable and real-market paper soak; large-history latency and
durable suffix integrity remain separate. Prioritize remaining demo
exchange test execution readiness independently; Live OFF.

Demo BUY gateway now requires owner-bound v2 opening receipt on a pristine
credential generation, exclusive owner history, complete post-baseline
fill/fee reconstruction, a fresh matched unencumbered spot account response,
and exact verified free-USDT notional with positive remainder. No v1
retrofit or static balance; existing status/cancel unaffected. Profile
changes serialized with the provider lock. Dynamic exchange instrument
filters/precision, fee-rate buffer/fee-currency validation, actual remote
sandbox account identity, protective demo exit quantity/SL/TP, and 10–15 day
local demo pilot remain pending. No real request/order or Live activation
by the fixture tests.

Demo spot instrument evidence (068): read-only CLI capture for an enabled,
owner-scoped saved plan and v2 opening baseline. Fixed sandbox public GET
(no credentials on the GET), exact symbol/category/status, decimal steps,
price/quantity ranges when published, min/max notional when published,
response body and owner/provider/symbol/key-generation/time hash saved
append-only, 60-second local freshness and reparse on read. Bybit deprecated
bounds are optional and never fabricated; current maxLimitOrderQty required.
Fixture tests cover both providers. This is basic instrument preview only:
no dynamic percent-price bands/reference price, fees or account-specific
filters, no submit gate integration yet. Existing gateway behavior unchanged.
Source protocols: https://developers.binance.com/docs/binance-spot-api-docs/filters
and https://bybit-exchange.github.io/docs/v5/market/instrument and
https://bybit-exchange.github.io/docs/v5/demo . Actual local GET, migration,
order admission integration and 10–15 day demo pilot remain pending.

Demo BUY instrument admission (069): both manual and auto common gateway
require a newly fetched, saved, owner/key/symbol-bound receipt under the
provider lock; no fallback on unavailable or invalid refresh. Exact quantity
step/range, price tick/range and currently published notional bounds checked
before journal and rechecked before submit. Journal stores exact receipt ID
and hash; legacy rows unchanged. Existing matched free quote, account freshness,
stop and owner controls remain; auto rechecks approved strategy/plan/candle
after reads. Status/cancel and SELL unchanged. Fixture-only tests cover invalid
refresh despite a prior valid receipt, wrong symbol, off-step/tick, min/max
notional changes, stop during metadata read, and successful manual/auto
receipt-bound journal. Still pending: exchange-relative price bands/reference
price, dynamic fee rate/currency and account-specific filters, protective demo
exits/SL/TP, real local authorized demo account and 10–15 day pilot. No actual
exchange requests/order execution or live activation during CI.

Demo BUY price-band evidence (070): before common manual/automatic sandbox
BUY, fresh reference-price/price-limit public response must agree with the
same fixed sandbox symbol and timestamp (10-second source window; future
denied). Binance non-null reference multiplied exactly by intersection
of published percent and bid-specific multipliers; Bybit spot buyLmt
ceiling, no invented BUY floor. Unsupported/missing/null/stale or malformed
source denies, with no cached or candle fallback. New v2 hash binds the raw
instrument and band evidence plus observation time to journal link; prior
v1 receipts remain unchanged/readable for diagnostics only. Fixture-only
tests exercise source failures, better/worse dynamic bounds, stale/future,
tamper, owner/symbol scope, both actual manual/auto gateway flows. Existing
SELL/status/cancel unchanged. Official Binance Testnet reference and Bybit
market price-limit documents in README. Pending: explicitly absent Binance
reference official fallback only if exact window can be verified; genuine
account-specific fee/rate/currency and filters, protective demo SL/TP/exit
quantity, local demo acceptance/10–15 day pilot. No real remote requests,
orders, or live activation.

Demo BUY fee evidence (071): authenticated per-symbol provider fee response
on fixed sandbox host, no public tier, static rate or discount assumptions.
Binance full maker/taker+BUY standard/special/tax maximum; active
discount ambiguity blocks. Bybit spot fee-rate endpoint requires exact
fresh category/symbol/account response; official demo list does not explicitly
list this endpoint, so actual supported account acceptance remains a blocker
and unsupported response fails closed. V3 receipt binds raw fee response,
observation and matched free-USDT units to prior instrument/band source hash.
Full fee quote-equivalent and notional rounded up at 8 decimals; positive net
base and quote remainder required. Actual charged fee asset/rate comes from
fill record, not preflight assumption. Conservative reserve is not a
guarantee for exchange per-fill rounding. Pending: local authorized sandbox
fee endpoint acceptance, account-specific order/asset filters, exact Binance
absent-reference fallback only if independently verified, protective demo
exit quantities/SL/TP, 10–15 day local pilot. No real request/order, credentials,
PC changes or live enabling by CI.

Demo SELL (072): common gateway reconstructs owner/key-scope exact ACTS
acquired base excluding opening holdings, subtracts reconciled prior sales
and actual base fees, rejects duplicate or unattributed history, and
requires both current verified matched free base and tracked base. New
SELL-specific receipt pins opening/trade history, exact intent and matched
balance/time in immutable journal; no historic retrofit. Entry pause and
BUY-only caps/fee/price checks do not block explicit risk-reducing SELL;
global order-enable switch still mandatory. Status and cancel work even
with global order enable OFF, and scheduled status recovery while entries
paused. Fixture-only actual gateway tests verify partial disposal and fee
deduction, unaffiliated/foreign/opening base denial, current mismatched/
locked account denial, exact remaining quantity and tamper/freshness.
Future fee asset and per-fill amount not guaranteed: actual fills still
must be reconciled; if a previous SELL used untracked base/fee, new SELL
requires review. Pending separately: automatic protective SL/TP/trailing
position lifecycle, SELL-specific price/quantity filter and fee allowances
without blocking legitimate exit, actual local demo pilot and account-
specific filters. No real exchange or orders/PC/live activity.

Demo protective lifecycle foundation (073): durable per-BUY current
validated DB risk snapshot (owner/default source ID/time and all active
rules; immutable intent/instrument hash) at admission. DB-only owner/key
scoped report requires reconciled terminal evidence and verified historical
source receipt, reconstructs fee-adjusted FIFO lot quantities/cost and exact
remaining cost after partial SELL, with each lot's fixed SL/TP quote-value
threshold derived from actual remaining cost. No current rule retrofit,
no invented fill/third-asset fee valuation. Legacy unknown protection and
tampered or incomplete evidence explicit review; actual account/market
freshness not inferred from report. Tests cover actual synthetic BUY and
partial SELL, old rule change, legacy, source tamper, owner scope. Pending:
fresh verified price/fee exit valuation and trigger evidence, demo SELL
filter/quantity safe rounding, durable high-water/trailing and protective
scheduler with idempotent intent/status/cancel/reconciliation. No automatic
protection execution activated, no real exchange orders or live enabling.

Demo protective exit observations (074): local read-only explicit preview
uses the oldest reconciled FIFO lot (never sell newer lot ahead of earlier),
same current owner/key baseline and immutable history, fresh matched
unencumbered base, fresh fixed sandbox bid and displayed full-lot depth,
signed dynamically verified SELL-side maker/taker fee, conservative gross
floor/net fee ceiling. SL/TP/HOLD exact against frozen thresholds recorded
as append-only evidence with owner/key/symbol/account/position/source/time
hash and recomputation. No fallback on thin/stale/invalid/unavailable data,
no market order or automatic execution, never use entry or candle price
as bid. Binance symbol bookTicker lacks source-time field, so local
synchronous observation only; Bybit spot orderbook ts/cts required.
Actual displayed depth is not guaranteed liquidity at submit.
Pending: current SELL-specific tick/quantity/min-max notional/price-band
and dust-safe rounding, actual fee currency execution and account-specific
filters, real demo endpoint acceptance, revalidated trigger intent and
idempotent scheduler/order status/cancel/reconciliation, durable trailing
high-water, 10–15 day demo pilot. No actual live/PC/remote order activity.

Protective SELL filter/rounding preview (observation v2, no new schema):
fresh dynamic sandbox metadata and SELL-side band (Binance percent + ask
multipliers, Bybit sellLmt floor), candidate limit floored to tick at/below
bid, candidate quantity limited by oldest lot/free base/bid depth/max
quantity/max notional and floored to step; exact min qty/notional/price
checks, partial proportional FIFO cost and net SELL fee-conservative
SL/TP/HOLD; residual quantity/cost separately retained and dust flagged.
Raw metadata/band + times pinned in append-only v2 observation and
recomputed on read. V1 historical preview remains readable, never
accepted as v2. No fallback, no rounding UP, no skipping oldest lot, no
authorization or actual execution. Pending: explicit opt-in protection
control, revalidated current v2 trigger -> stable one-time SELL-intent
journal under same provider lock, state/status/cancel/reconciliation and
scheduler lifecycle, account-specific exchange filters/actual fee currency,
trailing high-water, actual local demo/10–15 day pilot. No real calls,
orders, credentials, local PC or live enabling in CI.

Protective reservation prerequisite (075–077): monotonic provider
profile revision (save/enable/disable even same key) and append-only
owner/provider/key/profile-generation/symbol control, default OFF,
explicit ON only with currently verified protected inventory. New v3
observation binds exact profile identity and must be after current ON.
Provider-lock/transaction reserve verifies fresh SL/TP and current
opening/history/oldest lot/matched balance, refuses HOLD/stale/foreign/
rotated/tampered/legacy evidence. Unique stable claim per unchanged
oldest lot+history and unique observation/client ID; durable
RESERVED_NOT_AUTHORIZED only, no orders, and reserved client ID cannot
enter ordinary manual submit. OFF/control revision does not remove
historical reservations or imply automatic retries. Existing manual
risk-reducing SELL/status/cancel preserved. Pending: explicit separate
execution authorization, fresh trigger+current account revalidation,
one-time reservation consumption and same-client status-only unknown/
partial/cancel/reconciliation, scheduler and recovery/expiry policy,
durable trailing high-water, actual local demo access/pilot. No real
endpoint requests, orders, credentials, PC or Live activation.

Protective consent/consumption preparation (078–079): separate owner/key/
profile-generation/symbol consent bound to the exact active reservation ON
event, default OFF; explicit confirmation for preparation only. Consume
once under provider lock and transaction with a fresh v3 observation after
consent AND reservation, same trigger, exact quantity/limit, verified same
oldest lot, opening/history/current matched balances. 60s reservation
lifetime upper bound plus source-specific 10/15s freshness. No automatic
extension, no order journal, no manual bypass, no transport; immutable
CONSUMED_NOT_SUBMITTED receipt. An unconsumed/unjournaled reservation may
be explicitly ABANDONED_NOT_SUBMITTED (even after expiry), but its unique
claim is never reassigned while lot/history remain unchanged. Actual
submission requires later separate explicit authorization and transaction-
local fresh revalidation, stable-client durable order journal and
status-only unknown/partial/cancel/reconciliation tests. Protective
scheduler, trailing high-water, real local demo access/pilot and provider
actual fee/filters remain pending. Live OFF.

Protective isolated fixture execution (080): separate explicit one-attempt
confirmation (no default/standing submit grant), strictly CLI test env +
actual acts_test DB and supplied fixture callback; no HTTP fallback, no
local/production path. Current consumed intent, current controls/profile,
same exact position/history and fresh v3 account/filter/fee/band/book
trigger rechecked under provider lock and transaction. Atomic UNKNOWN
order journal + immutable fixture-only consent/observation link before
fixture send; timeout/ack use same client ID and never resubmit. Existing
status/cancel/reconciliation only with fixture for these identities,
even if database copied. Actual demo execution remains unavailable: next
explicit operator authorization design, actual verified provider access,
unknown/partial reconciliation and scheduler integration, trailing
high-water and 10–15 day local pilot. No exchange API orders, user keys,
PC, or Live activation in fixture CI.

Protective fixture-only scheduler (081–082): one-shot explicitly scheduled
consumed reservation, persisted owner/profile/reservation/consumption
evidence and configurable delay/poll/cancel policy (no standing submit
grant, default empty queue). Bounded owner tick (max 8 jobs), provider lock,
append-only hash-linked START/RESULT events, exact revalidation through 080
before submit. Crash before journal ends in review, no retry; journal
UNKNOWN/OPEN yields status-only recovery, optional one-time cancel only
after verified OPEN and configured delay; terminal fill reconciliation
continues under order OFF. No local/prod scheduler or HTTP fallback. Actual
exchange operator authorization/credentials/account access, persistent
trailing high-water, full local schedules/pilot and Live readiness remain
pending; no live activation.

Demo sampled trailing high-water preview (083–085): explicit owner/provider/
symbol future-only DB trailing bps, default absent/OFF; setting changes
require entry pause and never rewrite a frozen BUY. Existing v1 snapshots
are not retrofitted. Dedicated DB-only preview consumes a fresh verified
v3 executable limit observation, uses exact price-based sampled peak per
original reconciled FIFO buy lot and immutable frozen rule (fees still
validated in existing fixed SL/TP source). Append-only source/peak samples
and independent CAS head prove count, first/latest hashes and monotonic
peak; historical fill prefixes replay after partial disposal, same-key
profile revision retains previous peak. Missing anchor for already-partial
lot requires review; stale/foreign/tamper/replay refuse. This is sampled
price high-water only, not continuous or historical-before-first-sample
coverage, no automatic SELL, no reservation trigger changes. Pending
trailing trigger/reservation integration and longer continuity/pilot,
actual demo operator authorization/provider access, local scheduler and
Live readiness. No actual orders/network/keys/PC/live changes in tests.

Trailing trigger admission integration (no schema change): explicit
`reserve-trailing` of a fresh v3 HOLD observation whose recorded trailing
sample is exactly the independent current head and actual FIFO history;
fixed SL/TP always has priority. Same unchanged-lot claim across all
reasons, no duplicate. Immutable v2 reservation/consumption bind the
current head, exact price/quantity and frozen rule; consumption needs
fresh, newer sample with the same anchored peak, not old fallback.
Fixture-only execution re-samples inside its existing transaction, rejects
changed trigger or peak and commits sample+head+UNKNOWN order+v2 journal
atomically before its fixture callback. Fixed v1 paths and independent
status/cancel remain unchanged. Actual runtime order execution still not
authorized; continuous sampling/longer continuity and actual provider
access/local scheduler/pilot remain pending. No Live activation.

Finite protective fixture monitor (086–087): explicit owner/profile-bound
test-only monitor plan, dynamic interval/lag/cycle budget/poll/cancel,
default no plan. Provider-lock, immutable START/RESULT/STOP chain records
source observation and sampled peak evidence, finite cycle count, no
catch-up or inferred peak during source/cadence gaps. A separate explicit
fixture-only grant can prepare/queue at most ONE newly verified unchanged-
lot claim, with two fresh observations and existing reservation/consumption
controls, never submit from monitor itself; any observed gap prevents
queueing for the rest of that plan. Profile/control generation change
stops before reading. Interrupted START ends in review rather than retry.
Existing fixture scheduler handles pending recovery (no real transport).
Actual local/provider access, operator authorization, real demo pilot,
unbounded/continuous sampling and live readiness remain pending.

Protective operator audit (no schema change): authenticated read-only
`demo-protection-readiness.php`, linked from Demo Exchanges and Demo
Readiness, and local diagnostic CLI `check-demo-protection-readiness.php`.
Shows only current owner's saved dynamic pairs, frozen lot/rules, sampled
peak continuity, current/earlier credential generation, reservation,
monitor/gap/queue/unknown status without exposing keys or raw balances.
Explicit fixture-only vs actual-account/scheduler/pilot blocker; IST
then UTC, no actions or external requests. CI protected demo checkpoint
private dump/restore compares exact persisted evidence and verified
owner-scoped audit; restored worker remains disabled, never submits.
Actual local operator/account/provider verification and protective demo
execution authorization remain pending, Live OFF.

Metadata-only local demo preflight: new session-scoped
`demo-local-preflight.php` / CLI `check-demo-local-preflight.php` and
`docs/ACTS_DEMO_OPERATOR_CHECKLIST_HINGLISH.md`. Verifies exact migration
history, pause/process flags and owner's saved plans; re-parses historical
instrument/fee/band/exit evidence, compares only public profile revision
metadata (never decrypts or selects encrypted profile credentials),
distinguishes legacy/current-unattested evidence. Dynamic read-only
operator commands for actual owner/plan/provider, no submit action or
network calls. Actual credential-bound full read-only fee/band capability
attestation remains a concrete blocker before attempting actual demo order;
Bybit demo fee support unverified. Local authorized account/filters,
protective scheduler/pilot still pending; fixture evidence does not imply
actual provider capability. Live OFF.

Explicit local read-only capability attempt (088): one operator-confirmed
CLI only, paused paper entries and demo order/automation OFF, owner enabled
approved plan and exclusive verified opening/terminal history; fixed
sandbox GET account, symbol metadata, signed fee (BUY/SELL), directional
bands, best bid. Bounded source freshness and exact profile revision/seal,
matched account projection (no raw account/credential leakage), latest
immutable success or failed attempt with mode LOCAL_READ_ONLY vs
TEST_FIXTURE_ONLY. No order authorization, no scheduler, no paid/mainnet
fallback. Preflight displays latest historical/current revision receipt
without decrypting key. Actual PC/provider read-only run and capability
support still unverified; CI fixtures only, local pilot and Live OFF.
