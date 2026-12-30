# ACTS — Pending Feature List

Last review: 30 Dec 2026, 16:58 IST. Main branch. Live Trading remains OFF.

| Order | Feature | Current evidence | Next completion condition |
|---|---|---|---|
| 1 | Automatic sampled paper equity monitoring | Code pushed `16af421`; PHP lint/pure checks and MySQL 8.0/8.4 foundation CI completed successfully (run 52728662371). | Windows owner-scoped task preview and local schedule acceptance, actual fresh candle samples and failure states. |
| 2 | Maximum drawdown entry enforcement | Pure conservative drawdown calculation and test foundation added; migration 059 records new priced-wallet opening receipts and provides a bounded, read-only historical replay. DB-backed prospective capital adoption added in migrations 060–061; Migration 062 binds new priced equity samples to verified immutable funding and exact historical fill prefixes; indexed full-history sampled proof verification added; migration 063 adds explicit immutable authorized pristine baseline consent; legacy transition and efficient buy-only settlement enforcement still pending. Current cap is monitoring-only. | Durable account-level high-water calculation, validated current equity and fee projection, owner/quote isolation, no silent reset due to new wallet or rolling-window truncation, new buy/reservation/fill blocked on breach or missing evidence; exits/cancel unchanged by new gate. |
| 3 | Paper automation local acceptance | Code and previous CI synthetic timeline tested; real local acceptance pending. | Backup/restore, local verified data, approved strategy, scheduler, auto buys/sells only on valid signals, balance/fees/orders/reconciliation and protective exits, documented actual test. |
| 4 | External demo account setup | Binance Spot Testnet/Bybit Demo adapters and read-only readiness implemented; actual accounts unverified. | Local sandbox keys, account permissions, dynamic data/filters, opening wallet baseline; no real money. |
| 5 | Demo order lifecycle and pilot | Some code and fixture tests exist; actual virtual fills and sustained pilot unverified. | Verify sandbox-only automatic/manual orders and exact fills, fees, wallet/position reconciliation, risk caps, protective exits, recovery and audit; 10–15 day logged pilot. |
| 6 | Live safety preparation | Locked read-only diagnostics/fixture review exist; new per-provider dynamic demo pilot coverage, unresolved-order and fill/P&L evidence panel added. Real live release not implemented/authorized. | Independent paper/demo safety results, full risk/reconciliation and secure readiness review; no live activation or real-money order execution. |

## Drawdown enforcement design requirements (before changing execution)

- The existing 1,000 latest snapshot preview is a **diagnostic**, not proof of an all-time high-water mark. A rolling window must not cause a drawdown cap to reset.
- Use durable immutable verified equity evidence per owner and quote, including explicit funding/principal provenance and a peak that survives restarts. Treat any historical snapshot whose funding composition cannot be established as preview-only; do not guess or fabricate starting P&L.
- A verified baseline/bootstrap must exist before new risk is accepted. Existing paper users with missing history should remain pending or blocked; create a safe explicit paper wallet/baseline setup for new accounts rather than bypassing risk. An additional wallet/funding must not silently erase previous losses. Review cashflow-adjusted high-water design and migration compatibility.
- Read the actual current wallet/ledger, candle provenance, caps and risk evidence in the same locked transaction as the paper order. Unknown, stale, inconsistent, missing, overflow, or breached cap means no new buy/reservation/fill. Check projected costs, not just historical sample. Matching idempotent replays must not create another fill. New drawdown gate does not add a sell or cancel block; all earlier controls remain.
- Prove threshold boundary, rounding conservatism, stale data, funding change, long history, owner/quote isolation, replay, first wallet bootstrap, existing reserve fill, protective exit and scheduler behavior with isolated tests. Don't mark done only on a PHP syntax pass.

## Dynamic data follow-up

- Fixed-price DEMO writes restricted to isolated test DB; normal local route retains read-only legacy history and points to market-priced paper trading. Actual dynamic market values must come from verified provider data, never invented prices.
- Market worker and chart defaults now read saved active plans, open holdings and pending orders from DB, with optional explicit operator pair supplements; empty/over-capacity settings fail closed. Owner-scoped chart selection never defaults to another user. Actual MySQL 8.0/8.4 foundation and Windows preflight CI PASS (52733491962, 52733492019); local verification pending. Migration 059 adds append-only opening principal receipts for new priced wallets, atomic with wallet creation, plus an owner-scoped exact historical fill replay. Migrations 060–061 add future-only owner+quote capital settings; runtime reconciliation uses each wallet receipt. No fabricated legacy receipts, backfill or drawdown enforcement. Existing unattested wallets remain explicitly review-required for a future baseline. Still pending: population-bound verified historical principal/equity snapshots, legacy review/transition and drawdown settlement integration. Local acceptance and new migration CI remain pending until verified.

## Standing development rules
Procedural PHP, MySQLi/MySQL, dynamic DB-backed owner settings and data, no dummy trading prices at runtime, no paid dependencies/Ollama/AI self-learning. Preserve approved strategy and Risk Manager; do not force orders. Test fixtures are separate. Never touch existing local data without verified backup and authorized setup. Continue highest unblocked task one by one; if PC unavailable, complete cloud coding/testing and mark local acceptance honestly pending.

## Live readiness demo evidence (read-only)

The locked Live Trading page now shows the signed-in admin's saved enabled demo plans, exact DB-backed per-provider journal coverage over the previous 15 complete UTC days, longest continuous run, unresolved orders, missing terminal fill records and integrity of saved P&L evidence. No hardcoded traded pair, dummy balance, API credential loading or exchange requests. Even complete 10-day stored coverage and reconciled disposals require a separate review: current remote account identity, scheduler uptime, external activity, balance/fees, strategy revision provenance and actual paper/demo acceptance are not established by this local history. Test mode remains explicitly fixture-only, Live OFF and no order transport.

## Priced wallet funding provenance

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
