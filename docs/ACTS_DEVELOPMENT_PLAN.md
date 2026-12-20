# ACTS Complete Development Plan

**Recommendation:** Pehle ek chhota, end-to-end **paper-trading MVP** banao: 2 alag test users, CoinDCX ka read-only market data, 1 admin-approved strategy, aur simulated order se portfolio tak poora flow. Risk check ya data fail ho to **NO TRADE**. Isse exchange credentials aur real paisa use kiye bina sabse risky parts test honge.

**Status:** Development plan, team review ke liye. Source: ACTS Development Rulebook v1.3 (15 December 2026), pp. 1–12. Is plan se coding, live trading ya repo changes authorize nahi hote. ACTS ko My_TradingBrain se separate rakhein.

# 1. Scope aur v1.4 approvals

**v1.3 mein confirmed:** CoinDCX spot; INR aur USDT pairs; multi-user platform; 24/7 target; user, admin aur AI ke beech strategy control; procedural Core PHP, MySQL, har table ke exactly 5 model functions, singular `app_` names, common columns/statuses, no foreign keys, no hard delete, database versioning aur private in-software rulebook. Billing optional hai, decided nahi.

**MVP mein:** Login, roles, market catalog, candles, approved strategy, deterministic risk checks, backtest replay, paper orders/fills, simulated wallet/portfolio, audit, worker health aur read-only CCOS view. **MVP ke bahar:** Real orders, withdrawals, leverage/futures, billing, AI-initiated live trading aur scale-out infrastructure.

**Coding se pehle approve karo:** ACTS repo aur module owners; PHP/database engine aur exact versions (XAMPP label par rely na karein; server version check karein); UTC aur decimal precision; API response/error/pagination contract; role-permission matrix; migration naming, baseline aur update workflow; local/staging environments. Stale-data thresholds, order/exposure/loss limits, reconciliation rules aur any live pilot separately approve honge. HTML/CSS/JS, jQuery aur Redis ki exact choice abhi proposal hai. Meri pick: MVP mein vanilla JS aur MySQL-backed jobs; Redis tab jab measured load justify kare.

# 2. Architecture aur folder plan

**HTTP:** `API → Controller → Service → Model → MySQL`. **CLI worker:** `Worker → Service → Model → MySQL`. Controller login, permission aur request format check kare; service ownership, business rules, risk, transactions aur state changes enforce kare. Worker bhi wahi service checks follow kare. UI role-aware ho, lekin JavaScript ko security gate na samjhein.

```text
ACTS/
  httpdocs/             public UI, assets, API entry points
  private/
    config/             templates only; real secrets outside public root
    services/           auth, markets, strategy, risk, orders, wallet, audit
    models/             one file per table; 5 procedural functions each
    adapters/           CoinDCX read-only and simulated execution
    workers/            CLI market ingest, paper jobs, reconciliation
    migration/          runner, preflight, verification
  sql/                  schema.sql, default_data.sql, migrations/
  scripts/              local update and test commands
  tests/                unit, integration, fixtures, failure cases
  docs/                 rulebook.md, decisions, API and runbooks
```

**Screens:** User: login, dashboard, markets, strategy settings, paper wallet/portfolio, orders/trades, audit history. Admin: users and permissions, strategy review, emergency pause, system health. Developer CCOS: read-only rulebook, release history, applied/pending migrations and compatibility. Role examples are proposals until the team approves permissions.

# 3. Database aur API contract

**Proposed tables by module:** Identity: `app_user`, `app_permission`, `app_role_permission`, `app_module`. Market: `app_market`, `app_candle`. Strategy/risk: `app_strategy`, `app_strategy_version`, `app_user_strategy`, `app_risk_limit`, `app_signal`, `app_risk_decision`. Paper flow: `app_order`, `app_trade`, `app_balance`, `app_ledger_entry`. Operations: `app_job`, `app_audit_event`, `app_migration`. Naming and the exact column list beyond the common fields are design proposals.

**Har table:** `id, user, status, created, created_at, modified, modified_at, by`. Owner and last actor are separate. System actor/owner `0` normal users ko broad access nahi deta. Logical links service mein validate karo; indexes aur unique constraints DB mein rakho. INR aur USDT balances separate. Financial calculations mein approved decimal-safe PHP/SQL method use karo, floating-point nahi. Precision, rounding and decimal-string API representation review karo.

**Model examples:** `Order(id)`, `Orders(array)`, `OrderNew(array)`, `OrderUpdate(array)`, `OrderStat(id,status)`. List ka default 11 rows hai. Filter/sort fields allowlist karo, SQL values bind karo, aur financial/audit history ko normal update paths se editable mat banao. `status=100` soft delete hai; common registry ko overwrite mat karo. Exchange/simulation states separate field mein rakho (e.g. partially filled or unknown).

**API approval:** Request/response envelope, app error codes, limit/cursor, idempotency key aur correlation ID document karo. Har user-owned query mein authenticated ownership enforce karo; direct ID ya request body se owner trust mat karo. Rate limits, session security, CSRF for browser writes, audit redaction aur permission-denied behavior test karo.

# 4. Paper order ka end-to-end flow

1. Public market feed read karo. Market identity, quote currency, timestamp aur data freshness validate karo. Invalid, missing ya stale data par new orders block.
2. Admin approved strategy version ko user enable kare aur apni limits set kare. AI aaye to sirf approved version choose ya recommend kare; AI raw secrets, wallets, risk settings aur order execution access na le. First MVP mein AI optional rakho.
3. Deterministic risk service approved version, user opt-in, balance, order size/exposure, loss limits, market rules aur kill switch check kare. Missing limit or unknown required state means **NO TRADE**; reason record karo.
4. Paper adapter simulated order banaye. User + mode + intent ka unique key duplicate submission roke. Balance reservation, order state, fill aur ledger writes ko suitable transactions/locks se consistent rakho. Fees, slippage, partial fills, cancel/release aur restart first-class test cases hain.
5. Unknown outcome ko blindly retry na karo. Pehle state reconcile karo, duplicates discard karo, aur resolved state se hi resume karo. Kill switch/stale feed par new entries stop; safe exit monitoring where possible preserve karo. UI ko PAPER badge, latest sync, pending/unknown status aur stop reasons dikhane chahiye.

Paper aur future live adapters isolated rahenge. MVP mein live credentials na configure karein aur real order route/worker default se unavailable ho. Future boundary ke liye encrypted secrets, separate keys, no withdrawal scope, no AI access aur redacted logs plan karo. [CoinDCX API reference](https://docs.coindcx.com/) spot market data, order status and rate-limit documentation deta hai. Supported pairs, precision, order behavior, account permissions aur integration terms production se pehle verify karne honge.

# 5. Migration aur team workflow

**Meri pick:** First version mein explicit local update command, hidden post-merge hook nahi. Git pull SQL execute nahi karta. Fresh DB ke liye ya to full replay, ya baseline snapshot + included-migrations manifest; dono se same migration apply mat karo. Reviewed SQL files immutable rahen. `app_migration` applied ID, checksum aur verified result rakhe. Runner DB identity, versions, checksums aur exclusive lock verify kare; pending changes ke baad actual schema verify karke hi completed mark kare. [MySQL atomic DDL reference](https://dev.mysql.com/doc/refman/8.4/en/atomic-ddl.html): ek supported DDL statement atomic ho sakta hai, lekin poori multiple-statement migration ko transactional assume mat karo.

**Pehla acceptance test:** Disposable DB A blank ho, B previous baseline + sample row. Ek nullable column wali migration se dono ka schema aur applied IDs/checksums match karein; B ki sample row bachi rahe. Rerun no-op. Edited historical migration, wrong database aur concurrent runner write se pehle refuse hon. DDL ke baad history entry se pehle interruption ho to repair review maange, blindly replay na kare. Production mein backup restore test, staging rehearsal aur explicit release approval required.

**Team split:** Project lead scope aur exceptions approve kare; DB maintainer schema/migration review kare; backend services/APIs owner; trading reviewer risk and simulation check kare; frontend owner UI/CCOS; QA/release reviewer permissions, failure tests aur rollout approve kare. Chhoti team mein roles combine ho sakte hain; financial/migration changes ka second review rakhein. Protected main where supported, feature branches and PRs; secrets and live-data dumps repo mein nahi. Canonical `docs/rulebook.md` se matching CCOS view aur approved PDF snapshot nikle; rulebook edit se SQL ya trading permissions automatically change na hon.

# 6. Build phases aur exit gates

1. **Phase 0 · v1.4 design approval:** Repo, versions, data/API conventions, role matrix, release owner aur migration review approve. No app code until explicit go-ahead.
2. **Phase 1 · Foundation:** Directory structure, procedural CRUD, auth/RBAC, audit and migration runner. Gate: fresh + upgrade + rerun + partial-failure tests pass; User A never reads User B data.
3. **Phase 2 · Market data + paper flow:** Read-only CoinDCX feed, one approved strategy, deterministic risk, paper wallet, order/fill/ledger and basic screens. Gate: one approved intent produces one simulated order; stale data and failed risk produce zero; no live network write.
4. **Phase 3 · Backtest + optional AI:** Reproducible historical replay, fees/slippage and time-separated evaluation; no future data in past decisions. Add explainable AI recommendations only after rule-based baseline. Gate: unapproved strategy cannot execute; AI unavailable → no new AI-driven order.
5. **Phase 4 · Staging and operations:** Worker heartbeat, alerts, queue replay, backups/restore drill, load and long-running paper test. Gate: restart does not duplicate orders, ledger remains consistent, restore passes, kill switch verified. Capacity targets based on observed active users and request load, not signups.
6. **Phase 5 · Optional live review:** Verify exchange permissions/terms and applicable compliance with responsible reviewers, qualify real request/reconciliation behavior, approve limits, pilot scope, stop criteria and rollback. **Not approved by this plan.** Paper results do not guarantee live performance.

# 7. Definition of Done aur pehla decision

Har feature ko Done tabhi mark karo jab reviewed code, migration evidence (if applicable), unit/integration results, ownership and fail-closed tests, docs and recovery notes available hon. Suggested CI blocks: style/schema check, two-user security tests, fresh and upgrade DB runs, deterministic paper lifecycle and crash/retry scenarios. “Implemented,” “local verified,” and “staging verified” ko separate rakho.

**Aaj ka next action:** Team se v1.4 ke liye teen decisions lo: **(1)** ACTS repo + DB reviewer, **(2)** exact PHP/MySQL versions + common columns/decimal contract, **(3)** one migration workflow + disposable DB acceptance test. Iske baad pehla coding milestone migration verification aur user isolation hona chahiye, AI strategy nahi.
