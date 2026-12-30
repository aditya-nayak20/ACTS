# ACTS | Autonomous Crypto Trading System

Phase 1 foundation for the internal ACTS project. PHP is procedural; MySQL access uses procedural MySQLi. No CoinDCX keys, real-order route, withdrawals, AI execution, or live trading are included. This is separate from My_TradingBrain.

## Local setup

Provisional development targets: PHP 8.3 with mysqli and MySQL 8.4 LTS (legacy 8.0 regression only). MariaDB is not validated. Verify your XAMPP database engine before using this example; it may differ.

1. Create a disposable MySQL database named `acts_dev` and a dedicated migration account with access only to that database. Do not use your production database or PHP web-account credentials.
2. Set `ACTS_DB_HOST`, `ACTS_DB_PORT` (default 3306), `ACTS_DB_NAME=acts_dev`, `ACTS_DB_USER`, `ACTS_DB_PASSWORD` and `ACTS_ENV=local` in your shell. An empty password is refused. Sharing code does not share these values.
3. Run `php private/migration/run.php`. Check output and repeat once; a second run should confirm migrations without replaying them. Use `php tests/unit.php` for the independent paper policy checks.
4. Serve only `httpdocs/`, e.g. `php -S 127.0.0.1:8080 -t httpdocs`. The starter UI is a status screen, not a trading engine.

## Migrations

Full replay only for fresh databases; never combine it with a pre-applied snapshot. Migration keys are immutable once shared. A single MySQL advisory lock serializes a run; historic checksums are checked before applying changes. The runner inserts an in-progress ledger record before SQL and only marks it complete after a schema check. If it stops before success, inspect the ledger and schema; do not delete history or rerun SQL blindly. The runner accepts only reviewed, static migrations named in its allowlist. Add a migration and its schema verifier together via review. Role lifecycle editing and exchange execution are not implemented. See the separate fictional paper simulator below.

## Local demo login

With the local database migrated, provision two test users via `php scripts/create-demo-user.php demo-a@example.invalid "Demo A"` and `php scripts/create-demo-user.php demo-b@example.invalid "Demo B"`. After each command starts, provide a unique demo password on standard input (12–72 bytes); prefer a hidden-input shell prompt piped to the command. Do not reuse real passwords or store them in the repository. Open `http://127.0.0.1:8080/account.php`. The dashboard takes identity from the server session only and does not accept a target user ID from the URL. For normal web use run with a separate MySQL account that only has SELECT permission on identity and role-mapping tables for login. Strategy demo separately needs SELECT for strategy tables, UPDATE for strategy decisions, and INSERT/UPDATE for user opt-ins. Keep the app loopback-only; production deployment, rate limiting, recovery, full permissions and account lifecycle management are not implemented.

## Local roles and permissions

Admin Status → **Admin Access Overview** shows aggregate active/inactive account counts and the current role permission matrix. The page is limited to an active admin with the status-view permission. It exposes no individual identities, credentials or trade data and cannot edit permissions. User lifecycle and permission changes remain a separate milestone.


The two demo roles are `user` and `admin`. Both can view only their own account. Admin additionally gets a read-only operational status page. Roles are not taken from query strings or saved in sessions. Each request checks the active user and its active system-owned permission mapping in MySQL. A missing or disabled mapping denies access.

To provision a local demo admin, add `admin` as the last argument to `php scripts/create-demo-user.php demo-admin@example.invalid "Demo Admin" admin`. Provisioning is CLI-only; there is no web role assignment, account browsing, or trading privilege. Admin status does not grant access to other people's records, secrets or real orders. The integration test checks guest denial, user denial, admin access and immediate revocation.

## Read-only CoinDCX market data

Enable the PHP cURL extension. Run `php scripts/market-data.php markets` for active INR and USDT pairs. Copy an exact returned identifier, then run `php scripts/market-data.php candles B-BTC_USDT 1m 20` if the catalog lists that pair. Supported intervals: `1m`, `15m`, `1h`, `1d`. Data comes from the documented public HTTPS endpoints only; no API key is needed. Data is not persisted in this milestone. Completed candles are shown newest first for display only. Missing or stale data exits nonzero; malformed/error responses return no data. Even fresh results report `execution_allowed: false`. The freshness window is a development indicator, not an approved risk threshold. No order placement or trade execution is available. [CoinDCX API reference](https://docs.coindcx.com/).

## Local strategy approval

After migrating, open `http://127.0.0.1:8080/strategies.php`. The seeded strategy starts pending and has no executable signal rules. A demo admin can approve or reject version 1 once. Users can see only approved versions, set their own positive limit in the displayed quote currency, and enable or disable their own paper settings. Session identity, not an HTTP user ID, determines ownership. This stores configuration only. No live orders, simulated fills, risk decisions, strategy authoring or complete audit trail are included.

## Local paper risk controls

Open `http://127.0.0.1:8080/risk.php` as a local demo admin. Paper entries start paused. Only the active admin role with the active `risk.control` mapping can make a transition. Resume requires typing `RESUME PAPER`. A transition records the last actor and time; a full immutable event log is not in this milestone. An unavailable or missing switch blocks new entry checks.

The internal paper risk evaluator checks mode, stop flag, strategy approval and opt-in, fresh market state, known order state, matching quote currency, positive exact-decimal notional, fees, available paper funds, order cap, exposure and daily realized loss. These values must eventually come from trusted server-side repositories. No HTTP endpoint accepts a wallet/risk snapshot. The only consumer is the separate fictional paper simulator below. All results, including passing checks, have `execution_allowed: false`. Thresholds in the tests are fixtures, not trading recommendations or platform defaults.

## Legacy fixed-price fixture (isolated test only)

The historical fixed-price path now permits writes only in an explicitly configured isolated `ACTS_ENV=test` database whose actual schema is the matching `acts_test` family. For local runtime, `paper.php` is read-only history; use `priced-paper.php` and verified market prices. In test fixtures only, open a wallet once to get INR 10,000 **fictional** cash. Admin must approve the seeded DEMO strategy; the user must enable it and set their paper cap. Admin must also explicitly resume paper checks. One DEMO unit costs fictional INR 10.00; the fee is INR 0.10. Orders update fictional cash and whole DEMO units and append a separate cash/units ledger in one transaction. A request key replays the existing matching fill instead of duplicating it. Each wallet, order and ledger read is scoped to the signed-in user. The stop and wallet rows are locked for a new simulated fill. Stopped, disallowed, or invalid requests do not post a fill.

This milestone is **INR-only, fixed-price and local-only**. There is no actual asset, live market execution, slippage, real P&L, deposit, withdrawal, or exchange connection in the simulator. The exposure cap and daily simulated-fee ceiling are hard-coded demonstration fixtures, not production policy. Emergency stop blocks both demo buys and sells; safe-exit handling belongs to a later milestone.

## Offline historical backtest

Try `php scripts/backtest.php tests/fixtures/backtest_demo.csv 2 100.00 100 100` from the repo root. Arguments are a local CSV, lookback, fictional starting cash, fee basis points and slippage basis points. 100 basis points means 1%. CSV must contain regular, ascending, completed OHLC candles: `open_time_ms,open,high,low,close`. Price values use no more than two decimal places in this demo. No prices or network data are fetched by the backtest.

The sample is a transparent one-unit, long-only demo rule. A signal uses the current close versus the average of previous closes, and a fill can happen only at the next bar's open. Costs are charged per fill, unaffordable entries are skipped, and ending equity marks open holdings at the final close. Drawdown uses bar-close equity, not intrabar moves. The fixture is synthetic. This is an offline engineering test, not a forecast, strategy recommendation, portfolio simulator or route to real orders.

To compare two to eight settings for that same rule, pass comma-separated lookbacks:
`php scripts/backtest.php tests/fixtures/backtest_demo.csv 2,3 100.00 100 100`.
The longest lookback sets the common warm-up: no setup trades during it. Each starts with the same fictional cash, trades independently using the same fee and slippage assumptions, and reports net P&L, fees, close-to-close drawdown, fill count and any open position. Use one asset and currency per file. This is an in-sample comparison, not evidence of future performance. It does not touch the paper wallet or connect to any API.

For a chronological validation on a later period, append the percent of candles to use for choosing a setting (50–90):
`php scripts/backtest.php tests/fixtures/backtest_demo.csv 2,3 100.00 100 100 72`.
The tool compares settings on the older candles only, then tests that one choice on the newer candles. It selects by higher calibration P&L, then lower drawdown, then shorter lookback. Earlier closes can warm the average, but older positions and pending orders never carry over: validation begins with fresh fictional cash and reports its own P&L. Ensure both parts contain enough candles; the tiny sample only demonstrates the split. Choose your inputs and cutoff before checking validation results. Repeated retuning on the same later data removes its independence. No orders are placed.

### Walk-forward backtest

On a running local ACTS installation, sign in and open **Paper dashboard → Walk-Forward Backtest**. Select a CSV of up to 2 MiB; use the [synthetic example](tests/fixtures/walk_forward_demo.csv) to try the default settings. The local server reads the temporary upload only for that request; it does not store a report or send it to any provider. Use **Download results CSV** with the selected file to export one row per test window, including settings, fictional P&L, fees and drawdown. The export contains computed results, not the original candle file. The dashboard and export compare each strategy window with buying one demo unit at its second candle's open and marking it at the final close, with the same costs and capital. If that purchase is unaffordable, the comparison is blank, not zero. Neither result assumes a forced exit at the close.


Run `php scripts/backtest-walk-forward.php tests/fixtures/walk_forward_demo.csv 2,3 100.00 100 100 5 2`. The last two numbers are candles in each calibration and test period. Each setting is chosen using only that period's older candles, then tested on the next complete period. Test periods do not overlap. Each starts with fresh fictional capital and no open positions; profits are not compounded. The report shows positive, flat (including no fills), and negative periods, plus fees and drawdown per period. At least two complete test periods are needed, with a maximum of 30. Any incomplete final period is reported but excluded. Use a longer real dataset for meaningful analysis; the sample is synthetic, not investment evidence.

## In-app alerts

Open `http://127.0.0.1:8080/alerts.php` after signing in. An authorized user sees their own latest 11 alerts, unread first, and can mark an unread item as read. A completed simulated fill adds one inbox entry in the same transaction as the fill and ledger updates. Retrying the original order key does not create a second alert. The inbox shows the current paper pause state; that banner is not a stored delivery or an email. No alerts are sent outside ACTS. No real-order capability was added.

## Paper ledger reconciliation

The simulator checks the signed-in user's wallet and ledger before each attempted demo fill. Opening funding, per-order cash/quantity deltas, record counts, current cash, holdings and the wallet's fee-day total must agree. If they do not, it returns `PAPER_LEDGER_MISMATCH` and writes no new simulated fill. The wallet page shows the invariant result without changing the data. This is a consistency check, not a tamper-proof audit log or an exchange reconciliation. Coordinated edits could still pass; there is no automatic repair. Staging restore drills and production audit controls remain separate.

On your local installation, open **Paper dashboard → Wallet Health** after signing in. It checks only your own demo account and lists any mismatch by wallet. Matched means the records agree in this check; it is not a full audit or permission to trade. The page is read-only and does not attempt a repair.

### Read-only operator wallet health check

Run `php scripts/check-paper-wallets.php OWNER_ID` against the local or test database for one active demo account. It checks the fixed-price ledger, and the balances, holdings and active reservations of up to 50 priced INR/USDT wallets. It warns about history without an active wallet or a scan over the limit. Exit codes: 0 = checked wallets matched, 2 = review required, 3 = no wallets yet, 1 = database/check unavailable, 64 = bad arguments or account unavailable. The check neither repairs balances nor changes trading controls and does not use CoinDCX. No scheduler is installed.


## Upgrade and backup restore drill

The GitHub Actions foundation workflow archives the known 15-migration ACTS baseline, builds an isolated MySQL 8.0 and 8.4 databases and creates fictional users, wallets and orders using that version's tests. It takes a disposable logical backup and restores it into a second empty database. Both the old source and the restored copy are upgraded separately to the current head. The test compares their normalized schema and migration checksums to a clean install, verifies the original business-record fingerprints and paused control remain unchanged, reconciles both wallets, and reruns the migrations to confirm no changes. The dump never becomes a workflow artifact or a repository file.

This verifies one pinned upgrade path with synthetic data only. It is not a production backup, production recovery approval, or verification of XAMPP/MariaDB. Existing historical fills are preserved; missing inbox notifications for pre-alert orders are not backfilled in this drill.

## CoinDCX-priced paper trades (INR and USDT beta)

Open `priced-paper.php` locally with an approved and enabled paper demo strategy and paper checks resumed. Enter an active CoinDCX INR or USDT catalog pair and number of lots (one lot is 0.0001 base asset). The server reads the latest completed 1-minute candle, rejects missing/stale/unsupported prices, and records the candle time and exact close (up to six fractional digits), notional and fictional fee. Cash arithmetic uses integer units of 0.01 INR or 0.01 USDT. A separate balance is created per owner and market on the first valid buy using DB-backed virtual opening funds (default DB policy: 10,000 INR or 1,000 USDT). No conversion, shared cash, or cross-currency funding. Existing INR balances are unchanged. The migration seeds a pending USDT strategy; the admin must approve it and each user must opt in and set a USDT order limit. Simulated exposure/daily-loss limits are 5,000/100 INR and 500/20 USDT per market. No balances from the fixed-price DEMO wallet are transferred. Reusing a request key cannot create a second fill.

Buy and sell both stay in the fictional wallet. A sell needs enough lots for the same pair and records fee-adjusted realized P&L with weighted-average cost in the matching quote currency. The existing stop, stale-price, order and risk gates continue to apply; a mismatched wallet blocks settlement. This is not an executable quote, exchange match, real wallet, deposit or exchange fill. No order is sent outside ACTS. CoinDCX data is read-only; CI covers settlement with deterministic quote fixtures.


### Reserved demo orders

Use **Reserve for partial fills** to lock a demo buy's cash and maximum rounding fees, or a demo sell's lots. The latest closed candle fixes the limit. Use **Simulate fill** to settle some or all remaining lots against a fresh closed candle at that limit or better. The order and fill update atomically, and reserved amounts cannot be spent by other demo orders. Cancel releases only the outstanding reservation, even while Emergency Stop is on. Previously settled fills remain in history. This is manual simulation, not an order book, liquidity model or exchange execution.


### Paper Strategy Builder and approval history

In `strategies.php`, a reviewer can create a new INR or USDT version with a title and maximum demo order amount. The version starts pending; it cannot be edited after creation. Approval and per-user opt-in are separate and do not place an order. The user limit cannot exceed the version cap, and execution checks the smaller of both amounts. Globally disabling an approved version blocks new fills, including remaining fills on reserved orders; owners can still cancel their demo reservations. Older versions are not disabled automatically.

Reviewers can see the creation, approval, rejection and global disable history with actor ID and UTC time. These rows are written in the same transaction as the change. Past actions before the migration are not reconstructed. No automated signals, user-supplied code, live execution or exchange keys are part of the builder.


### Scheduled market sync and worker health

After migrating a local/test database, run `php scripts/market-worker.php` once. No coin is selected by default. It reads saved active paper plans, held priced-wallet positions and pending orders; `ACTS_MARKET_PAIRS` may supplement these with explicit active CoinDCX INR/USDT IDs. The combined set must contain 1–4 distinct valid pairs; empty or over-capacity configuration stops the worker rather than silently dropping held markets. Keep the app's normal database settings in the scheduler's environment, not in the repo or task command. The worker reads public 1-minute candles and stores one latest verified snapshot per pair. It never places, queues or settles an order. Manual paper execution still fetches and verifies its own fresh price.

For unattended operation, run the command every minute on the host that has PHP and the ACTS database:
- **Windows/XAMPP Task Scheduler**: Program `C:\xampp\php\php.exe`; argument `C:\xampp\htdocs\ACTS\scripts\market-worker.php` (use your checkout path and quote it if it has spaces); choose the account with the ACTS environment.
- **Linux cron**: `* * * * * /usr/bin/php /absolute/path/to/ACTS/scripts/market-worker.php >> /private/log/path/acts-market-worker.log 2>&1`. Configure the cron user's environment and rotate the log.

The admin status page shows heartbeat, failed markets and stale-data warnings. One process per database runs at a time; an overlapping invocation exits successfully with `already_running`. Missing/stale/conflicting data is reported as unavailable for monitoring, and the last good value is kept for diagnosis. A failed or degraded run exits nonzero and can trigger the host scheduler's error reporting. If the process stops mid-run, the next scheduled run detects the interruption and starts a fresh read-only sync. Admin Status shows the last recovery and a persistent per-pair warning after three failed checks in a row. A successful check clears that pair's warning. A previous good snapshot is kept for diagnosis and never used to authorize an order. This release doesn't install a scheduler or send email/WhatsApp alerts.


### Isolated paper staging

Run **ACTS paper staging** from GitHub Actions on main. It uses a temporary MySQL 8.4 database and loopback PHP 8.3 server. The HTTP smoke test exercises the fixed-price paper flow: sign-in and authorization, strategy version approval and opt-in, the order limit, Emergency Stop, buy/sell, duplicate prevention, ledger check and private alerts. The foundation workflow separately exercises the INR/USDT priced and partial-fill flows with deterministic market fixtures.

No AI service is required for ACTS paper orders. Orders use deterministic paper rules and risk checks only. The former Ollama advisor and model-download tests have been removed. The optional OpenRouter review page is off in staging. This is not a persistent deployment or a test on the user's XAMPP PC. Live trading remains disabled.

### Windows/XAMPP local verification

1. From the ACTS checkout in PowerShell, verify the XAMPP PHP executable first (adjust the path if needed):
   ```powershell
   & 'C:\xampp\php\php.exe' .\scripts\verify-local.php --php-only
   ```
2. Use a dedicated loopback **MySQL 8.4 LTS** database such as `acts_dev`, a dedicated password-protected ACTS account, and the regular `ACTS_DB_*` settings with `ACTS_ENV=local`. Do not use a production schema or the database root account. XAMPP distributions may ship [MariaDB](https://www.apachefriends.org/faq_windows.html) under the MySQL label; this project has not validated that engine. XAMPP PHP can be used separately from the database service. Keep database credentials local and out of chat, command history, and the repo.
3. After backing up any existing demo database, explicitly apply migrations with `& 'C:\xampp\php\php.exe' .\private\migration\run.php`. Run the checker again without `--php-only` to verify the database, the recorded migration checksums and the current paper risk control. The checker does not alter any of them. Serve only `httpdocs` on loopback (see local setup above).
4. Run the market worker once with `& 'C:\xampp\php\php.exe' .\scripts\market-worker.php`. Set up the host scheduler as described above under your local account. After the scheduled task has run, use `--require-worker` to check for a recent heartbeat and fresh market snapshots, and use [Get-ScheduledTaskInfo](https://learn.microsoft.com/powershell/module/scheduledtasks/get-scheduledtaskinfo) for the task's last result and next run. A manual heartbeat alone does not prove scheduling: wait for it to update on the next interval without another manual run.

The Windows workflow checks the CLI toolchain on a hosted runner only. It does not install XAMPP, inspect your local database, register a task, or change paper/live settings.


### Paper Trading Dashboard

Open `paper-dashboard.php` from **My account** or the priced simulator. This read-only view groups your priced demo wallets by INR and USDT; it never combines the currencies or the separate fixed-price demo wallet. It shows settled and available cash, reserved cash and lots, total fees, realized net P&L, open orders and recent fills. Realized P&L is from settled sells with fees and weighted purchase cost included. Open positions are not marked to market. Wallet discrepancies are flagged, and available balances and P&L are withheld for affected wallets.


### 24-hour paper reliability drill

The foundation workflow runs 1,440 synthetic minute ticks at accelerated speed against disposable MySQL. It simulates CoinDCX feed outages and checks that a fresh price is required for paper fills. At the 12-hour checkpoint, it backs up an open partially filled order and an interrupted worker, restores the backup into a separate empty database, and finishes the same paper timeline on both copies. The end states must match for INR/USDT balances, open-order holds, fill history, fees, realized P&L, and worker recovery. CI never posts real orders, and the temporary fixture backup is deleted rather than uploaded.

This is a virtual-day replay, not a 24-hour real-time uptime test, exchange test, scheduler test on the owner's PC, or proof of real-clock daily-limit rollover.


### Automatic paper demo (off by default)

An admin creates a strategy version with the automatic paper permission, then approves it. The user first enables the approved version with a paper order cap, then explicitly opts in for one pair under **Automatic paper settings**. Older strategy versions are manual-only unless a new auto-enabled version is created and approved. Opting out or globally disabling the strategy stops new fills. Emergency Stop, limit checks, reconciled demo balances and fresh data are still required.

The local operator can run `php scripts/paper-auto.php PLAN_ID` once per minute with `ACTS_ENABLE_PAPER_AUTOMATION=1` in that worker's environment. Without that flag the command does nothing. No scheduler gets installed by this release. The rule uses three consecutive closed 1-minute candles and settles at most one fictional 0.0001-asset lot per plan and signal candle. It rechecks the same candle and approval/opt-in at settlement and prevents duplicate fills after a retry. The normal market data worker stays read-only. No AI trader, exchange account, live orders or returns are promised.


#### Automatic decision history

**Automatic paper settings → Decision history** shows the last 50 checks for the signed-in owner's plans: settled fills, no signal and blocked attempts with their reasons. Repeated copies of the same decision for a candle (or minute without a valid candle) are not duplicated. A new automatic fill and its audit row are committed together; if the audit write fails, the simulator rolls back that fill. The journal starts after this migration; older fills are not backfilled. The worker remains opt-in and this view cannot place orders.


### Daily Paper Activity

Open **Paper dashboard → Daily Paper Activity** and choose a UTC date. The page shows priced demo fills by source, fees, realized sales P&L, and counts of recorded automatic no-trade, no-signal and fill decisions separately for INR and USDT. It does not combine currencies, include fixed-price demo orders, or count decision journal rows as extra fills. Only the signed-in account is shown. More than 5,000 records of either kind on a day refuse a partial summary.

### Download paper reports

Use **Paper dashboard → Download a paper CSV** for your priced demo fills or automatic decisions. Pick INR, USDT or both and an inclusive UTC range of at most 31 days. The file contains only your account's demo records. It labels the quote currency, separates manual/reserved/automatic activity, and shows fee-adjusted realized P&L on sells; no currency conversion is done. The separate fixed-price demo wallet is not included. The download is read-only, capped at 5,000 rows per report, and is not a tax or live trading statement.


### Optional OpenRouter Free paper advisor

The local administrator may enable **Free paper advisor** by configuring `ACTS_ENABLE_OPENROUTER=1` and a private `ACTS_OPENROUTER_API_KEY` in the PHP server environment. Do not commit or send API keys in chat. The page is disabled if either setting is missing. Existing demo trading continues without it.

ACTS always requests [OpenRouter's free router](https://openrouter.ai/openrouter/free) and uses [zero price caps](https://openrouter.ai/docs/guides/routing/provider-selection), no paid model fallback, strict structured output and a provider data-collection restriction. Responses without verified zero usage cost, unsupported free capacity or invalid output result in no recommendation. Provider requests contain only a currency code and anonymous candidate count, not strategy identifiers, raw prices, account IDs, wallets, or order history. The review cannot execute trades and is never called by the automatic paper worker.

CI checks gating, exact routing restrictions, response validation and access with synthetic responses. Live API access is not exercised in CI and requires a separately configured OpenRouter API key.


### Account-wide paper risk limits

Per-market rules still apply. The demo also caps each user's total committed exposure and UTC-day risk use across pairs in the same quote currency: **INR 7,500 exposure / 150 loss** and **USDT 750 exposure / 30 loss**. These are fictional safety defaults, not live settings. Currency totals are not converted or combined. Exposure here means purchased position cost plus open buy reservations, not market value. The fixed-price demo contributes to the INR account total. Daily risk counts adverse settled sells after fees, today's buy fees as a conservative buffer, and fixed-price demo fees. A refreshed account check runs under the same account lock as every simulated settlement and reserve; automatic paper orders use that same gate. Moving a reserve into a fill does not count it twice, and owners can still cancel open reservations when blocked. An unreconciled wallet for the same currency blocks new fills.


### Demo order expiry

A reserved priced demo order expires after 15, 60 or 240 minutes from creation (default 60). Existing open orders receive the 60-minute policy from their original creation time. At the deadline the unfilled cash or lots immediately stop counting as held, even when the expiry cleanup task is not installed. Any already settled partial fill remains final. The deadline uses the database clock and is checked again when saving a fill, so a delayed fill cannot settle an expired order.

Optionally schedule `php scripts/expire-paper-orders.php` once per minute in the same local/test environment. It records up to 250 due orders per run as expired, without writing any cash, holdings or fills. Repeated sweeps are safe, and cleanup still works during Emergency Stop. No task is registered by this release. The market-data worker remains read-only.

### Automatic paper feed pause

An automatic plan also needs its pair on the running market worker's list, a recent heartbeat and a fresh verified snapshot. A single unavailable or stale check refuses automatic fills. After three consecutive sync failures for a pair, the worker persists a pause for that pair. A healthy refresh alone does not resume it. An admin opens **Admin Status → Automatic feed controls** and explicitly resumes that pair after the feed is fresh. This reopens only the feed gate, not Emergency Stop, strategy approval, user opt-in, any schedule, or live execution. Manual demo orders still use their independent public-price freshness and risk checks.


### Compare paper strategy versions

Open **Paper dashboard → Strategy comparison**, then select a quote currency and up to 31 UTC days. The page compares the signed-in owner's priced demo fills by market pair and strategy version. It shows buy and sell fill counts, fees charged, fee-adjusted realized P&L on sells, profitable sells divided by all sells (including break-even), and the largest peak-to-trough decline in cumulative realized P&L during the selected range. No sells is shown as N/A, not a zero win rate.

PnL is attributed to the strategy recorded on the sell using the simulator's existing weighted cost, including allocated buy fees. Strategies may use shared inventory, so this is a historical activity comparison, not an isolated identical-data backtest or a valuation of open positions. No currency conversion or live returns are displayed.


### Paper account risk alerts

On **Paper dashboard**, the INR and USDT cards show committed exposure, UTC daily risk, amount remaining, and a warning once 80% of either demo limit is used. At 100% the card explains which existing risk guard is reached. An unverified account snapshot is a warning, not zero usage. These are read-only dashboard notices, not new trade settings, push alerts or changes to the existing gate.


### Dry run for automatic paper plans

Run `php scripts/check-paper-plans.php` as a local operator to check up to 100 currently opted-in paper plans together. It reports the automation flag, Emergency Stop, current approval and permission, and saved feed blocks for each plan. **Eligible for evaluation** does not mean a trade will fill: signals, balances, limits and settlement are not evaluated in this dry run. The command sends no market request, places no order, writes no decision history, and installs no schedule. Exit codes are 0 eligible, 2 review required, 3 no active plans, 1 unavailable and 64 invalid invocation.

### Run selected automatic paper plans once

Use the dry run above to see plan IDs. With local paper automation explicitly enabled, `php scripts/run-paper-plans.php --run-paper 12 18` checks only the listed plans (up to four distinct IDs). Replace the example IDs with your selected plans. This can record **simulated** fills in the local paper wallet. The existing per-plan signal, approval, permission, feed, balance, limit and same-candle checks still apply. The batch stops on Emergency Stop or an unexpected check failure. A partially completed run does not undo earlier simulated fills; review decision history if a plan's outcome is uncertain. It uses only public market data, does not register a scheduler, and has no live order path.

### One-command local paper cycle

Run `php scripts/paper-cycle.php` to refresh public market snapshots and check feed health, without simulating any orders. To explicitly run the opted-in plans after a successful sync, pass `--run-paper PLAN_ID ...` (maximum four distinct IDs). The automation environment flag must still be enabled for demo fills. A failed sync, stale feed or latched feed pause prevents the batch. Existing strategy, user, risk, balance and duplicate-fill checks remain authoritative. One cycle uses an overlap guard; it does not install a scheduler or run continuously. Live execution is unavailable.

### Windows Task Scheduler: 24-hour local pilot

From PowerShell in the ACTS checkout, preview with `./scripts/install-paper-scheduler.ps1 -PhpPath 'C:/xampp/php/php.exe'`. It will not create or start anything. After setting the existing ACTS variables in your Windows user environment (not in command arguments, code or task logs), running the same command with `-Register` checks your local demo MySQL 8.4 LTS (legacy 8.0 also checked) and migrations, then creates a limited task for the current signed-in user, running once per minute for 24 hours. Existing tasks are not overwritten. Use `-PlanIds 12,18` only with your explicitly selected demo plan IDs and with demo automation enabled; otherwise the task is market sync only. Keep the PC awake, signed in and the local database running; Windows defaults may suspend tasks on battery. Review/disable the task in Task Scheduler. Verify actual heartbeat and paper decisions locally; the GitHub Windows test exercises preview only, not installation or continuous operation.

### Check market feed health without a network call

On a local installation, open **Admin Status → Market Feed Health**. This section lists each expected pair even before the first worker run. Pair settings must agree between the web process and the worker, and a fresh saved price can still show an automatic feed pause.

Run `php scripts/check-market-feed.php` using the same `ACTS_MARKET_PAIRS` as your worker. It reports missing, outdated, failed or fresh saved data for every configured pair, plus worker heartbeat/configuration and any automatic feed pause. Exit 0 means this feed check passed; 2 means review the reported problems; 1 means the check was unavailable; 64 means invalid local setup or arguments. Fresh prices do not clear a latched pause. This checks the feed only, not strategy approvals or risk limits, never calls CoinDCX, and does not start the worker or change any setting.

### Setup check for local paper operation

Open **Admin Status → Setup check** from an admin session. The view checks the PHP and MySQL versions, recorded migration checksums, paper stop, recent market worker status, automatic configuration of the current server process, and whether the optional OpenRouter key is configured. It shows no credentials, makes no external provider call, and changes nothing. A heartbeat is not proof that a scheduler is installed, and a configured key is not proof that the real API works. The parallel CLI checker shares the same migration-history check.


#### Test the Free API connection

After setting OpenRouter's two local environment variables, an admin can open **Admin Status → Setup check → Test the OpenRouter Free connection** and run one test. The CLI alternative is `php scripts/check-openrouter.php --probe`. Nothing is sent until one of these explicit actions is taken with a configured key. The request uses the same free-only router and zero-price validation as the advisor, with fixed synthetic input and no account or trading data. The result distinguishes local setup, denied access, free quota, route availability and a verified zero-cost reply; no upstream response body or secret is displayed. It does not enable any trading.


## Personal ACTS engineering and operations

- **API v1:** authenticated, loopback-only read-only JSON status, dashboard, daily summary and paginated fill/decision history at `api/v1/status.php`, `dashboard.php`, `daily.php` and `history.php`. History accepts a 31-day range, up to 100 rows per page and bounded total records. Session rate limit: 60 requests per minute. No execution route.
- **Paper control audit:** Paper entry controls → Paper control audit history records typed Emergency Stop and resume transitions with actor ID and UTC. Audit failure blocks resume; a safety stop remains possible even if its audit write fails. The strategy history remains separate. These are database records, not tamper-proof external evidence.
- **Interrupted cycle recovery:** `php scripts/review-paper-cycle.php` lists recent and unresolved runs. An interrupted or uncertain cycle blocks new scheduled cycles rather than blindly replaying. Pause paper entries and review decision history and wallet reconciliation before explicitly acknowledging a reviewed run with `php scripts/review-paper-cycle.php --acknowledge-reviewed RUN_ID`. Acknowledgement does not resume paper entries or modify balances. Other independent manual commands are not a replacement for reviewing a failed cycle.
- **Private local backup:** Preview `php scripts/backup-local.php`, or use `--run` after configuring an absolute `ACTS_MYSQLDUMP_PATH` to trusted MySQL 8 mysqldump. Local dedicated account and current migration history required. Unique backups outside web root and repository; never publish them. `scripts/install-backup-scheduler.ps1` previews a daily Windows backup; explicit `-Register` is required. No automatic restore or backup deletion.
- **Developer Dashboard:** Admin Status → Developer Dashboard shows known migration inventory, readiness, fingerprint and public engineering rules. Read only; the private original rulebook is not republished.
- **Advanced historical backtest:** `php scripts/advanced-backtest.php tests/fixtures/backtest_demo.csv compare 3 100.00 100 100` compares deterministic SMA, EMA and RSI research variants using closed candles and next-open hypothetical fills. It does not activate a strategy, access an exchange or guarantee performance.

These modules are paper-only. Windows registration, private backup restore rehearsal and continuous actual paper pilot remain local verification work. Live execution is intentionally unavailable.


## Live trading readiness control (locked OFF)

Open **Admin Status → Live Trading OFF**. The separate dashboard page shows local readiness and unmet live prerequisites. The ON control is intentionally disabled; this build has no real order submission or credential-entry path. An actual paper pilot, exchange connection verification, order/fee/precision and uncertain-result reconciliation testing, and separate release approval are required before considering any real-money execution. CoinDCX currently requires IP binding for new API credentials ([official security update](https://coindcx.com/blog/announcements/mandatory-security-update-for-coindcx-api-traders)); never commit or share an API key/secret.


## Optional CoinDCX account connection check (no orders)

After setting `ACTS_ENV=local`, opt in with `ACTS_ENABLE_COINDCX_ACCOUNT_PROBE=1`. Set `ACTS_COINDCX_API_KEY` and `ACTS_COINDCX_API_SECRET` privately in the local CLI environment, then explicitly run `php scripts/check-coindcx-account.php --probe`. It performs a single signed balance-read request to CoinDCX, returns connection status only, and does not print, persist or use the balances. It cannot place orders or enable live mode. CoinDCX's credentials have trading capability; never share them or commit them. Verify IP binding on the actual local machine. Reference: [CoinDCX authentication and balances API](https://docs.coindcx.com/#get-balances).


## 10–15 day paper pilot evidence

The Windows scheduler preview accepts `-Hours 240` (10 days) through `-Hours 360` (15 days), with the default still 24 hours; registration must be an explicit local action. Select opted-in plan IDs separately for paper checks; otherwise it only syncs. Admin Status → **Paper Pilot Evidence** displays up to 15 complete past UTC days of recorded cycle minutes, missing paper-check minutes, incomplete runs and unresolved runs. Multiple cycles in one minute count once for coverage. Sync-only runs and no recorded time cannot count as completed paper checks. This is diagnostic evidence, not proof of actual uptime, profit, or approval for live orders.

## Offline live order lifecycle contract

Run `php tests/live_order_contract.php`. This isolated fixture test models CoinDCX spot limit-order status, matches the recorded client order identity, validates exact bounded quantities, rejects inconsistent or regressing responses and holds uncertain orders for review instead of retrying. Exchange terminal status still requires independent trade/fee and wallet reconciliation. CoinDCX numeric JSON responses will require a separately verified lossless adapter. This pure contract is not a real order adapter, live risk engine or activation path. See [CoinDCX spot reference](https://docs.coindcx.com/). Live remains locked OFF.

## Dynamic personal paper risk rules

Paper dashboard → **My Risk Settings** saves separate INR and USDT rules per account. The 038/039 migrations seed the previous demo caps as system defaults. New simulated orders and fills (fixed and priced, including automatic) read verified database caps; missing or invalid rules fail closed. Owners may tighten caps within the existing maximum safety ceilings only while the paper switch is paused. Old positions and reservations are not modified; subsequent risk checks use the saved limits. Stop-loss and take-profit percentages are stored in basis points (e.g. 2% = 200, 4% = 400) for a fee-adjusted threshold preview. See the following opt-in automatic exit milestone. Live trading remains OFF.

## Opt-in automatic paper exits

After configuring personal currency rules and approving a paper-auto strategy, explicitly re-enable the pair with the **automatic Stop Loss / Take Profit** checkbox. Existing plans default OFF; opting out clears the exit permission. The worker evaluates the pair’s complete weighted-cost fictional position against the saved thresholds using closed 1-minute prices and simulated fees. On a threshold, it prefers selling at most one available lot per candle; the settlement transaction rechecks the threshold and permission, freshness, reserved lots, reconciliation, order caps, loss limits and Emergency Stop. The decision journal distinguishes stop-loss and take-profit fills. A threshold is not a guaranteed sale, and the worker cannot bypass any risk guard or place real orders.

## Database-driven strategy signals

Strategy Builder now stores an allowlisted rule (three-candle reversal or three-candle momentum) and a minimum movement percentage for both consecutive close changes on every new strategy version. The 041 migration preserves the existing reversal behavior with minimum 0%. Each strategy must be separately approved and opted in. The selected rule is read from the database, and its immutable version settings are checked again under the settlement lock. No arbitrary code, SQL, paid AI fallback or live execution is supported. To change rules, create and review a new version. Timeframe remains closed 1-minute candles; one simulated lot per candle. These are engineering fixtures, not a prediction or recommendation.

### Database API settings (optional, local)
The default remains environment credentials. For encrypted database profiles, set
`ACTS_API_SETTINGS_SOURCE=database` and a private, random 32-byte master key as
64 hex characters in `ACTS_API_MASTER_KEY` (PHP OpenSSL required). Generate it
locally using `php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"`; keep it outside
the repository and database backup, in private environment configuration.
Do not share the generated value. Losing it requires replacing encrypted provider
credentials. Keep an independent secure backup of the master key. Do not expose
the local web server or publish database backups.

After migration 042, Admin Status → API settings allows the administrator to save
or replace credentials, then enable/disable each provider profile. Saving always
disables the profile, and database mode never falls back to environment credentials
on errors. Existing process-level flags are still required. OpenRouter keeps its
fixed free-only route; CoinDCX remains a fixed read-only account probe. No live
orders are enabled. Test credentials locally through the existing connection tests.

### Closed candle history (OHLCV)
Migration 043 adds immutable CoinDCX public candle history. The normal scheduled
market worker archives the latest verified closed 1-minute bar together with its
snapshot on each successful tick. Stored fields include pair, timeframe, open
timestamp in Unix milliseconds (UTC), open/high/low/close, volume, source and
fetch timestamp. Exact duplicate records are ignored; conflicting values block the
write rather than silently changing history. Unclosed/malformed bars are not
archived. History does not authorize any order or replace risk/freshness checks.

To backfill a recent window (up to 100 returned closed candles per request), run
the local read-only market-data sync for each required timeframe:
```
php scripts/candle-history.php sync I-BTC_INR 1m 100
php scripts/candle-history.php sync I-BTC_INR 15m 100
php scripts/candle-history.php sync I-BTC_INR 1h 100
php scripts/candle-history.php sync I-BTC_INR 1d 100
php scripts/candle-history.php list I-BTC_INR 1m 1000
```
The list reads saved candles in ascending time order. The sync stores only returned
closed history; it does not invent missing candles or guarantee exchange retention.
Run the extra interval syncs periodically if needed. Outage gaps may persist beyond
the provider's recent window. There is no automatic deletion or live trading.

### Market Candlestick Chart
Paper dashboard → **Market chart** opens the authenticated, read-only local chart.
Select a CoinDCX pair and 1m, 15m, 1h or 1d. The latest 100 saved closed candles
are displayed with OHLC, a volume histogram, gap markers and exact values for the
last 12 rows. The browser polls only local database data every 15 seconds; it
does not call CoinDCX, place trades, or manufacture missing candles. Missing,
stale or unavailable history is labelled. Start the market worker for continuing
1m updates, and periodically run the documented history sync for other intervals.
Chart axes use display-only floating-point numbers; the exact values remain
available in the table/database. Live exchange WebSocket streaming is separate.

### Optional real-time public spot candle feed
On the Market chart, select the pair/timeframe and click **Start live feed**.
The browser loads the official Socket.IO 4.8.4 distribution with a pinned SHA-384
integrity hash and connects only to the documented CoinDCX spot public stream.
See [CoinDCX spot sockets](https://docs.coindcx.com/) and
[Socket.IO client installation](https://socket.io/docs/v4/client-installation/).
The browser sends the selected public channel, not API keys, wallet or strategy
data. No Node.js server or new database credentials are required.

The preview shows forming or closed candles separately from saved history. It
rejects wrong channels, unsupported decimals, inconsistent OHLC, duplicate or
out-of-order events and stale timestamps; a disconnect clears the preview. The
client uses bounded reconnect attempts and can be stopped explicitly. Socket
availability depends on the user's network and exchange; automated tests use
fixtures, not a real exchange connection. The existing REST worker, history
archive, paper risk checks and live-trading OFF boundary are unchanged. It is
display-only, not a background worker or execution price source.


### Durable offline order journal and recovery (fixture only)

Migrations 044–045 add a separate order intent journal and append-only transition
history. The disposable test service preserves a unique client order ID, exact
quantity and limit, owner, revision, state and normalized status evidence. An
unknown result stays under review across database reconnects; duplicate
observations do not change revision, and a conflicting/terminal response still
requires independent exchange trade, fee and wallet reconciliation. Transition
and current status are written in the same transaction. No result authorizes
automatic retry. The fixture CLI on the disposable `acts_test` database is the
only write path; `php tests/live_order_journal.php` runs the synthetic checks.
There is no HTTP order submission, credential access, live settlement, or dashboard
activation. Live trading remains locked OFF.

### CoinDCX spot adapter preparation (offline fixtures)
The preparatory adapter models a single spot limit-order create request and
status lookup by recorded unique client ID, using deterministic fixture keys
only. It has no HTTP transport and cannot use your exchange credentials.
The synthetic response parser retains exact JSON numeric lexemes, rejects
duplicate object fields and unsupported precision, and matches the existing
order intent before applying a status transition to the disposable journal.
Timeout, rate limit, unknown response or identity mismatch leaves recovery
required and never authorizes resubmission. Run `php tests/spot_fixture.php`
in the disposable test database. See [CoinDCX spot API reference](https://docs.coindcx.com/).
The actual order adapter, verified market quantity/price restrictions, balances,
trade/fee reconciliation and live activation are not enabled.

### Offline risk and trade reconciliation
The isolated test journal now has synthetic risk checks against explicit
approved limits, Emergency Stop, current account evidence, available quote/base,
order and exposure caps, daily loss and unresolved order records. This is not a
real live risk engine; it uses only disposable fixture policy/balance inputs.
Terminal synthetic order reconciliation verifies unique trade IDs, order identity,
exact total filled amount, price limit, quote-currency fees, and isolated before/
after total balance changes using string arithmetic. Unsupported fee currencies,
incomplete evidence, duplicates and balance mismatches require review.
A matched fixture does not settle wallets, clear a journal, permit retry, or
authorize real orders. Run `php tests/live_fixture_risk.php` in the disposable
acts_test database; live trading stays OFF.

### Live controls readiness dashboard
The Live Trading page still cannot enable or place real orders, including through
forged POST/query values or environment variables. It shows saved paper stop/feed
state, unresolved cycle status, and complete paper-minute evidence from the last
15 complete UTC days. Ten consecutive fully recorded days still require independent
review; synthetic CI data is never proof of a real pilot or profit. Real exchange
transport, account verification and release review remain explicitly pending.
The admin can press **Emergency Stop (paper)** to pause new demo entries using
the existing durable audit and permission checks. That action cannot resume any
mode, cancel an exchange order, or liquidate balances. A repeated pause is a
no-op; if audit storage fails, the existing fail-closed stop behavior remains.


### MySQL 8.4 LTS local compatibility
Use a separate Oracle MySQL 8.4 LTS loopback service and fresh ACTS demo schema.
MySQL 8.0 reached end of life in April 2026 ([Oracle release notes](https://dev.mysql.com/doc/relnotes/mysql/8.0/en/));
8.0 remains a legacy regression matrix job, not the recommendation for new installs.
The application connection and migration runner validate the expected dedicated
schema, TCP port and supported engine before changes. Run
`php scripts/verify-local.php --connection-only` first and check the reported
version, port, schema and data directory. Do not point at XAMPP MariaDB or
replace its files. Back up existing databases separately before changing services.
The Windows preflight only tests PHP and scheduler preview; actual PC setup is
separate. See [Hinglish local setup](docs/ACTS_LOCAL_SETUP_HINGLISH.md).


The optional `scripts/setup-local-windows.ps1` helper provides a non-mutating
preview, explicit MariaDB backup with hash, separate MySQL 8.4 identity check,
and explicitly confirmed ACTS demo migration. It does not install services,
register schedulers, persist credentials or enable live trading. See the
[Hinglish local setup guide](docs/ACTS_LOCAL_SETUP_HINGLISH.md).

### Optional external demo exchanges: Bybit Demo Spot and Binance Spot Testnet

ACTS keeps the CoinDCX local simulator separate. Two optional external virtual
spot providers now have independent encrypted API profiles and database order
histories. Configure **only** demo/testnet HMAC credentials through Admin →
API settings using database mode and the locally stored encryption master key.
Use [Bybit Demo API](https://bybit-exchange.github.io/docs/v5/demo) or
[Binance Spot Test Network](https://github.com/binance/binance-spot-api-docs/blob/master/testnet/general-info.md).
Account eligibility and actual network connection still need local verification.
No production endpoint, leverage, futures, withdrawal, deposit or live order
path is included.

The local CLI supports explicit account checks, limit-order submission, status,
cancellation and history. It never records real-money orders. Optional separately approved demo automation is described below. Admin ID is shown on the **Demo Exchanges** page.
In your private local PHP process, after enabling the correct demo profile:

```powershell
$env:ACTS_ENABLE_DEMO_EXCHANGES = '1'
& $php .\scripts\demo-exchange.php account bybit_demo <ADMIN_ID>
& $php .\scripts\demo-exchange.php account binance_testnet <ADMIN_ID>
```

Manual sandbox submissions additionally require paper Emergency Stop resumed,
`ACTS_ENABLE_DEMO_ORDERS=1`, a unique client ID, a spot USDT limit order, and
`--confirm-demo`. Generate a client ID using `php scripts/demo-exchange.php new-id`.
Use your own reviewed demo-market quantity and price, which must meet provider
filters; ACTS imposes a maximum 100 virtual USDT notional and the smaller saved
USDT exposure cap. Command format (placeholders, not a recommendation):

```
php scripts/demo-exchange.php submit PROVIDER ADMIN_ID CLIENT_ID SYMBOL buy|sell QUANTITY PRICE --confirm-demo
php scripts/demo-exchange.php status PROVIDER ADMIN_ID CLIENT_ID
php scripts/demo-exchange.php cancel PROVIDER ADMIN_ID CLIENT_ID --confirm-demo
php scripts/demo-exchange.php history PROVIDER ADMIN_ID
```

Replace PROVIDER with `bybit_demo` or `binance_testnet`; use separate profiles
and keep real keys out of ACTS demo settings. Only one unresolved order per
provider is allowed. Before a submission the local journal persists its identity;
any timeout requires status review, not repeat submission. Cancellation is
explicit and permitted during Emergency Stop, but status must still confirm an
outcome. Exchange balance data is not printed or copied to the CoinDCX simulator.
API fixtures and migrations are tested in CI; no real demo credentials or
requests are used by CI. External demo P&L/fee and account reconciliation are separate pending work. Live trading remains OFF.


### External demo automatic strategy plans

Both virtual providers can use a separately opted-in, approved and user-enabled
USDT strategy version with a fixed demo quantity and 1–5 daily attempts. The
worker uses the provider's own closed 1-minute candles, verifies continuity and
freshness, and runs the approved reversal/momentum rule. An existing unresolved
order receives only a status check. Each plan reserves the last checked candle
before submission, uses a deterministic client ID, respects the existing global
paper Emergency Stop, strategy order cap and daily notional cap, and never
submits to a production endpoint. Demo balances and P&L remain separate from the
CoinDCX simulator. No real-money functionality is enabled.

Configure on the local PC with distinct demo keys, existing provider and order
flags, and `ACTS_ENABLE_DEMO_AUTOMATION=1`. CLI syntax:

```
php scripts/demo-auto.php enable ADMIN_ID PROVIDER SYMBOL STRATEGY_ID QUANTITY DAILY_MAX "ENABLE DEMO AUTO"
php scripts/demo-auto.php list ADMIN_ID
php scripts/demo-auto.php tick ADMIN_ID PLAN_ID
php scripts/demo-auto.php tick-all ADMIN_ID
php scripts/demo-auto.php disable ADMIN_ID PLAN_ID
```

Dashboard → Demo Exchanges → **Manage dynamic pair ON/OFF settings** lets an admin add or edit any supported USDT symbol. Save creates or updates an OFF plan; explicit ON requires confirmation and the approved enabled strategy. No hardcoded symbol list. The same database state drives workers; OFF prevents new automatic orders, not cancellation of existing orders.
The bounded `tick-all` CLI checks up to 12 enabled plans from the database (rejects larger sets); no symbol list is compiled into code. It does not register a scheduler.

Use a supported Binance Testnet or Bybit Demo USDT pair and your approved
strategy ID. The Windows scheduler helper
`scripts/install-demo-scheduler.ps1 -AdminId ID -PlanId ID -Hours 240`
previews only; explicit `-Register` requires the local flags, setup verification
and an enabled plan. Use `-AdminId ID -AllPlans -Hours 240` instead to schedule the dynamic enabled-pair list, not individual IDs. It never registers in CI and doesn't install or enable
live trading. Actual demo account connectivity, API exchange filters, network
response and scheduler must be verified on the user's PC before continuous
paper testing. Automated provider checks use fixtures only.

### External demo chart

Open Demo Exchanges → Saved pair candlestick chart. Select any owned saved
Binance Testnet or Bybit Demo pair (ON or OFF) and 1m, 15m, 1h or 1d.
A credential-free public-only read fetches up to 100 candles; incomplete candles
are excluded and stale, missing and unavailable data labelled. Chart requests
never submit orders or update plan status/history. The actual remote response
depends on the local network; unavailable provider data is not substituted.

### Separate live risk configuration drafts (OFF)

Live Trading → Configure OFF live risk drafts stores separate INR and USDT
maximum order, exposure, daily loss and fee allowance, stop-loss and take-profit
percentages in the database. No suggested amounts or active rules are seeded.
Only authenticated local admins may save a validated draft with
`SAVE OFF DRAFT`. A draft is always status 0, not executable and not used to
authorize orders. Paper limits and paper balances are unchanged. Exchange
verification, actual paper pilot, live risk enforcement and release review
remain prerequisites; real order transport is not implemented.

### Offline live order preview

Live Trading → Offline order risk preview compares a hypothetical spot order
with the owner's saved inactive INR/USDT draft using exact decimal arithmetic.
Enter hypothetical quantity, price, available quote/base, exposure and daily
loss. The conservative fee allowance is the saved maximum fee. This does not
query current exchange balances, validate the exchange symbol/filters, approve
strategies, change wallets/journals, or execute anything. Even a matching
draft is not live readiness or permission to trade.

### CoinDCX public spot filter preview

Live Trading → CoinDCX public spot filters reads the exchange's official
[market details endpoint](https://docs.coindcx.com/#markets-details) without API
credentials. It checks a hypothetical INR/USDT limit-order pair, quantity and
price ranges, exact decimal precision, quantity increment and minimum notional.
No rounding, private order request or execution authorization. Inactive,
ambiguous, unavailable or unsupported metadata is rejected; public matching
does not verify a private account or authorize trading.

### External demo fill evidence (virtual only)

After status confirms a terminal order, use
`php scripts/demo-exchange.php reconcile PROVIDER ADMIN_ID CLIENT_ID` on the
local PC. Only the correct saved demo account may read that order's fills.
The read-only sandbox endpoints match identities, execution IDs, quantities,
limit prices, quote values and fee assets against the terminal journal.
Incomplete/paged, duplicate, conflicting or unsupported evidence is rejected;
no inferred fee conversion. Exact matched fills and fee totals are persisted
immutably and shown in Demo Exchanges. P&L and account-balance reconciliation
remain separate. No real-money functionality or new order is enabled by this check.

### Demo realized P&L report

Demo Exchanges → Virtual realized profit/loss calculates historical
ACTS-recorded, terminal matched virtual executions separately per provider,
account-key group and USDT pair. Weighted-average acquisition cost includes
quote fees; base fees reduce acquired quantity or increase disposed quantity.
Partial disposal cost is allocated in exact 8-decimal quote units, rounded
down, with the remaining cost retained. Missing/conflicting records, an
insufficient tracked opening position, unvalued third-asset fees or excessive
history result in review rather than a misleading P&L. This does not reconcile
actual demo account balances, external trading, pre-existing holdings,
transfers or exchange resets. No actual trades are sent.

### Automatic external demo reconciliation queue (hourly, optional)

Use the **Demo Exchanges** dashboard to see the number and oldest timestamp of
terminal orders awaiting matched fill evidence, including orders from an earlier
credential generation. Run the local, sandbox-only CLI:

```
php scripts/demo-reconcile-queue.php all ADMIN_ID
```

Select `bybit_demo` or `binance_testnet` instead of `all` if only one profile is
configured. It checks at most ten oldest outstanding terminal orders per provider,
using the existing active demo credentials and immutable fill matching service.
Matched records are skipped; new order submission, cancellation, balance changes,
P&L inference, live execution and clearing unknown orders are not part of this command.
It runs even during paper Emergency Stop, because it only reads exchange fills.
A failed request, old credential generation or remaining backlog is reported for
review (exit 2), not assumed to have zero fees or zero fills. Persistent oldest
failures can delay newer entries; promptly review the displayed IDs and reconcile
individual terminal orders while evidence remains available. A testnet reset or
unavailable account never authorizes guessed evidence.

Preview on Windows with `./scripts/install-demo-reconciliation-scheduler.ps1 -AdminId ADMIN_ID -Hours 240`.
Only explicit local `-Register` adds a once-per-hour task for the chosen scope;
it does not register in CI. Replace ADMIN_ID and verify the local PHP/database,
demo profiles and flags. This schedule is independent of demo order automation.
Keep the PC running and check outstanding counts every day of the pilot; exchange
history retention is limited. Never point it at production accounts.

### External demo wallet reconciliation

For each separately configured virtual provider, capture a starting snapshot
only when the account is idle: no unresolved ACTS orders, unmatched historical
fills, locked assets, borrowing or derivatives exposure. This is explicit local
read-only exchange access with one immutable, account-key-bound database baseline.
It does not verify activity before the starting snapshot or transfer any funds.

```
php scripts/demo-wallet-reconciliation.php baseline binance_testnet ADMIN_ID "CAPTURE DEMO OPENING"
php scripts/demo-wallet-reconciliation.php check binance_testnet ADMIN_ID
php scripts/demo-wallet-reconciliation.php baseline bybit_demo ADMIN_ID "CAPTURE DEMO OPENING"
php scripts/demo-wallet-reconciliation.php check bybit_demo ADMIN_ID
```

Replace ADMIN_ID after local setup. The check uses the saved opening amounts plus
verified terminal ACTS buys, sells and native-asset fees after the baseline.
It compares every observed/expected asset exactly, and reports mismatch details
only in the local CLI. Non-zero locked amounts, debt, unsupported precision,
missing fees, unresolved orders, excess history, changed keys or unverified
account snapshots require review. No automatic adjustment, order, rebaseline
or reset acceptance. Keep the account for this spot pilot only: outside trades,
testnet resets, transfers and other activity may cause mismatch. A match is
not proof of the full account history, live readiness or available trading funds.
Bybit unified portfolios with non-zero margin/position fields or unsupported
blank fields are intentionally not accepted. The separate ACTS paper wallet is
unchanged; real trading stays OFF.

Official account field references: [Binance Spot Account](https://developers.binance.com/docs/binance-spot-api-docs/rest-api/account-endpoints#account-information-user_data),
[Bybit Wallet Balance](https://bybit-exchange.github.io/docs/v5/account/wallet-balance).

### External demo 15-day pilot evidence

Demo Exchanges → **15-day demo pilot evidence** shows the last 15 complete
UTC days for each owned saved demo plan. The existing scheduler's `tick` and
`tick-all` commands now write a run-start evidence record before evaluating
the plan and record the terminal outcome whenever possible. A start-write
failure blocks evaluation; a completion-write failure or interrupted worker
leaves an incomplete record and does not justify retrying an order. Existing
order journal and same-candle guards are unchanged.

The dashboard counts distinct started and finished UTC minutes (duplicates
cannot inflate coverage), missing finished minutes out of 1,440, incomplete
runs, request and status-recovery runs, no-signal results, acknowledged virtual
orders and other/review outcomes. Current-day/most recent records are visible
separately. Counts are per plan, include activity across configuration versions
of that plan, and are diagnostic only: an acknowledged order is not a fill,
completed checks can be blocked, off-hours count as missing, and no count is
proof of continuous uptime, real profitability or permission for live trading.
Prior unscheduled runs are not backfilled. No actual scheduler is installed
by this feature; register and verify it on your own PC after configuring the
demo profiles. This report performs no trading or external API calls.

### External demo local readiness checklist

Demo Exchanges → **Demo Trading Readiness** (or
`php scripts/check-demo-readiness.php ADMIN_ID` in the local CLI) displays
current process flags, paper pause state, USDT risk configuration and each
sandbox provider's encrypted-profile readability, key-bound immutable wallet
baseline, enabled strategy plans, outstanding order/fill evidence and last
recorded pilot activity. Checks are read-only, omit keys, digests, balances and
real account information, and never make a network request. The CLI exits 0
if at least one provider passes local checks, 2 if review is needed, 1 if
unavailable, or 64 for invalid invocation. The other provider's blockers
remain visible. Local checks passing is not proof of remote account connectivity,
actual balances, order filters, running scheduler, virtual fills or performance.
Do not change the paper stop just to get a green report. Verify on the actual
local PC and complete the 10–15 day demo pilot before separate live review.

### Offline live-order recovery integrity review

Live Trading → Offline order recovery review checks the signed-in admin's
**fixture-only** journal. It compares revision continuity, ownership,
normalized observation transitions and the current intent snapshot. Missing,
invalid or inconsistent histories require review; an oversized history is
reported as exceeding the bounded review limit (100 intents, 1,000 events).
The check is read-only and reports counts, not account data or credentials.
An empty or consistent fixture journal does not prove exchange execution or
permit resubmitting, clearing or enabling a real order. Live remains OFF.

### CoinDCX INR / USDT read-only balance verification

Using the same private local credentials and opt-in account-probe flag, run
`php scripts/check-coindcx-account.php --verify-quote INR` or
`php scripts/check-coindcx-account.php --verify-quote USDT`. The fixed signed
balance endpoint returns the account's asset rows. ACTS validates all rows,
rejects duplicates, malformed and empty responses, and reports only whether
the selected quote row is present and structurally valid. Zero balance can
still have a valid row; this is not spendable-funds or account ownership proof,
and does not verify open orders, trading permissions, or safety. No amounts,
credentials, or raw response are printed, stored, or used for trading.
No real orders or live enable are possible. Actual private account testing
requires the user's local IP-bound credentials.

### Existing CoinDCX spot order status (read-only)

With the private local CoinDCX credentials, set `ACTS_ENV=local` and
`ACTS_ENABLE_COINDCX_STATUS_PROBE=1`. Only if you already have an order,
run `php scripts/check-coindcx-order-status.php --check-existing NUMERIC_ID MARKET buy|sell`
with its existing numeric ID, INR/USDT pair and side. Do not create a real
order just to test this feature. The signed [CoinDCX order-status endpoint](https://docs.coindcx.com/#order-status)
is fixed. ACTS checks response identity, limit-order type, known status and
timestamp structure, returns a redacted status, and always requires review.
No quantity, fill, fee or ledger evidence is verified or stored. Missing or
rejected responses do not authorize retry. No create/cancel endpoint or
automatic scheduling is added; live mode stays OFF. Test fixtures never
contact the exchange.

### Existing CoinDCX trade/fee evidence diagnostic

For an already-existing order, with private local credentials and
`ACTS_ENV=local`, explicitly set `ACTS_ENABLE_COINDCX_HISTORY_PROBE=1`
and use `php scripts/check-coindcx-trade-history.php --check-existing NUMERIC_ID MARKET buy|sell FROM_MS TO_MS`.
The UTC epoch-millisecond interval must be at most seven days and end in
the past. It reads only one bounded page (up to 500 records) from the
[CoinDCX account trade-history endpoint](https://docs.coindcx.com/#account-trade-history).
The request filters by pair and time; ACTS then matches the requested order ID
and side, rejects duplicates and malformed numeric fee/quantity/price fields,
and outputs only a count of matching records. A full page, empty result,
or any matching rows still require review. The endpoint example does not
establish the fee denomination; no totals are calculated, no complete fill
or balance reconciliation is asserted, and no amounts or keys are persisted.
This diagnostic always exits with review required after a probe; it is not
authorization to retry, cancel, or submit an order. Live remains OFF.

### CoinDCX open-order count diagnostic (one market)

With privately configured CoinDCX credentials, set `ACTS_ENV=local` and
explicitly opt in using `ACTS_ENABLE_COINDCX_ACTIVE_PROBE=1`. Run
`php scripts/check-coindcx-active-orders.php --check-market BTCINR`
(or the intended INR/USDT spot market). It reads only the fixed signed
[active-orders count endpoint](https://docs.coindcx.com/#active-orders-count),
requesting open and partially filled statuses without a side filter.
The response contains a reported count, not matching order identities.
Zero does not verify the whole account, other markets or statuses, locked
balances or concurrent changes. Every result requires review; errors cannot
be treated as zero. No balances, keys or raw exchange data are persisted.
No order may be submitted, cancelled or retried. Live trading stays OFF.

### Coordinated 10–15 day demo pilot preview (Windows)

Before enrolling an external sandbox pilot, run the preview with the actual
local admin ID and chosen enabled demo plan ID. Example (IDs are placeholders):

```powershell
.\scripts\preview-demo-pilot.ps1 -PhpPath 'E:\xampp\php\php.exe' -AdminId 1 -PlanId 2 -Days 10
```

This previews the every-minute demo worker and the hourly read-only fill
reconciliation worker together with identical durations, 240 hours for 10
days or 360 hours for 15 days. It never registers or starts tasks; shorter
standalone installer defaults remain unchanged. For a wider opt-in pilot use
`-AllPlans` instead of `-PlanId`, after reviewing every enabled plan.

Validate both sandbox accounts separately and their virtual execution and
wallet opening evidence before registration. When ready, use the two
standalone installers separately with the same explicit `-Hours` value and
their own explicit `-Register` option. Their start times are independent;
registration is not uptime evidence. Session-only environment settings do
not guarantee they reach scheduled processes. Verify both actual automatic
runs, keep the same user logged in and the computer awake, and inspect
pilot activity plus outstanding fill evidence throughout. Live stays OFF.

### Master Trading Rules (development register)

Admin Status → Master Trading Rules lists all 150 requested rules in 13
categories, with conservative coverage, pending and spot scope labels.
A foundation reference is not certification or full runtime enforcement.
No registry entry enables, disables, approves or authorizes a trade.

The first read-only analysis preview uses saved CoinDCX closed candles:
descriptive trend using an explicitly chosen period and movement tolerance,
prior high/low range, last price-action body and simple average true range.
It refuses insufficient, stale, invalid, unclosed or gapped data. These
temporary preview values are not active trading settings and never reach
an execution path. The next development phases should add database-backed
approved policies, risk limits and exit safeguards before connecting more
analysis methods to paper decisions. Derivatives-only rules are out of scope
for spot; review and learning are manual rather than self-modifying AI.

See [Master Rules implementation roadmap](docs/MASTER_TRADING_RULES.md).

### Local paper weekly and monthly loss limits

My Risk Settings stores per-owner INR and USDT weekly and monthly caps in
MySQL. Migrations 053/054 initialize historical rule rows from their saved daily
limits (three and eight times daily, respectively; configurable within demo
ceilings). The week starts Monday UTC, month starts on day one UTC. The
account snapshot sums settled fixed simulator fees and priced buy fees and
conservative realized sell loss charges across currency-matched pairs.
Gains never erase loss charges; this is not mark-to-market drawdown or a
net-P&L measure. The existing daily loss calculation is preserved. New buy
requests, automatic local paper buys, and reserved buy fills are refused at
or beyond the weekly/monthly cap including prospective fill fee. Buy
reservations check current period usage; every later fill rechecks projected
usage. Existing sell, emergency-stop, exposure and daily checks are unchanged;
no new week/month sell restriction is added. Cancel remains available.

The dashboard shows weekly/monthly usage separately, with warning at 80%.
Settings can only be changed while paper entries are paused; no owner can
exceed the base currency safety ceiling. Unknown or invalid risk data fails
closed. This covers only ACTS's local simulation, not external Binance/Bybit
demo account execution or real-money trading. No live orders are enabled.

### Paper position size / reward-to-risk preview

Paper Dashboard → Position Planning Preview computes a hypothetical new
spot-long position from user-supplied scenario price and funds plus saved
database rules. My Risk Settings adds a planning loss budget and minimum
reward-to-risk ratio (migrations 055/056). Existing rules initialize the
planning budget from the saved pair daily cap and minimum ratio to 1.00;
review and adjust only while paper entries are paused. The preview uses
integer price/quantity units, existing fictional fees, saved stop/target
percentages and conservative account day/week/month and exposure headroom.
It searches at most 10,000 hypothetical lots and fails closed on missing
settings, no headroom, invalid values, or insufficient reward/risk.
This is not an enforced per-trade execution rule yet: there is no verified
market, pair holdings, strategy, available wallet, liquidity, spread or
slippage assumption. No orders or live activation are possible.

### Sampled local paper equity and Maximum Drawdown preview

Paper Dashboard → Equity and Drawdown captures an explicit authenticated,
CSRF-protected local equity observation once per currency and minute. Migrations
057/058 store immutable snapshots and a configurable monitoring cap (initial
10% paper preview, not an actual risk recommendation). Each held priced
position must have the exact last closed 1-minute CoinDCX candle fetched
within the current minute; missing, late, invalid or unrepresentable
prices refuse the capture. Fixed-price demo holdings are valued at their
fictional price. Existing wallet reconciliation is required; cash includes
reserved cash, which is still owned.

The report compares only consecutive snapshots with the same wallet population,
so adding an independently funded demo wallet does not show synthetic profit.
It shows latest and maximum observed peak-to-trough drawdown in integer basis
points over at most 1,000 comparable samples, rounded up. Fewer than two
samples or zero peak is insufficient evidence. Observed drawdown is not
continuous, does not include unobserved losses/spreads/exit fees, and is not
real-account data. The configured cap is a monitoring preview, not an entry
gate; automatic snapshot scheduling is optional below; entry enforcement remains pending.


### Automatic sampled equity monitor (local paper only)

Run `php scripts/paper-equity-monitor.php --owner LOCAL_OWNER_ID` on the
authorized local demo database. Replace the owner ID with the local account
whose virtual wallets are to be monitored. This CLI-only operation reads the
owner's current database wallet population and existing verified candle history,
checks permissions, serializes overlapping monitor runs and records at most one
immutable equity observation per quote and minute. No fixed pair list or fake
price is substituted. No new wallet, order, exchange request or risk-setting
change occurs, even while entries are paused. A missing/stale candle, missing
wallet, invalid ledger, insufficient samples or breached monitoring cap is
reported as review required (exit 2); unknown values remain null. Existing
historical samples are not continuous equity or authorization to trade.

On Windows preview a one-minute task with
`./scripts/install-paper-equity-monitor.ps1 -OwnerId LOCAL_OWNER_ID -PhpPath 'E:\xampp\php\php.exe' -Hours 240`.
The preview does not create or start anything. After verifying actual local
database and market worker, explicit `-Register` registers a limited, interactive
owner-scoped task. The task targets second 35 of each minute; if the market
worker has not saved the exact latest closed candle in that minute, capture
fails closed rather than using an older value. Keep the PC awake and verify
Task Scheduler and Paper Dashboard → Equity and Drawdown. A registered task
does not prove uptime, current samples or actual risk enforcement. This is
monitoring only; the max drawdown entry gate requires a separate safety change.
No live trading.


### Runtime market-priced paper data and legacy isolation

The fixed-price DEMO wallet, synthetic INR 10 unit price and fictional fee are
retained only for deterministic engineering fixtures on a verified test schema.
Normal local mode refuses both fixed wallet creation and fixed-price fills at
the service and route boundaries. Existing legacy rows are preserved, labeled
read-only, and cannot be converted into a market asset or used to create a
new synthetic fill. Existing account risk reconciliation still conservatively
accounts for legacy history; do not silently delete or reset it. The default
account Paper Wallet link opens the market-priced route using the official
fresh closed CoinDCX candle checks. No actual exchange execution or live trading.

### Priced Paper opening funding receipt (migration 059)

New market-priced paper wallets now save one owner/pair/wallet-bound opening
receipt in the same transaction as wallet creation and its first virtual fill
or reservation. An append failure rolls back the entire settlement; duplicates
cannot create another receipt. The actual amount inserted is recorded, not
recomputed from the current wallet balance. The application model does not
permit receipt updates or deactivation. The SHA-256 is an exact identity
consistency check, not a signature against a privileged database actor.

An existing wallet is preserved without a fabricated opening receipt. The audit
can check its fill history against the old fixed policy, but it deliberately
labels even a matching result `UNATTESTED_HISTORY_MATCHES_LEGACY_POLICY` and
returns no verified opening amount. No legacy backfill or synthetic price.

After a verified backup and migration 059 in your dedicated local/test ACTS
database, run the read-only owner-scoped diagnostic:

```powershell
php scripts/check-paper-funding.php OWNER_ID
```

This replays exact fills and partial exits, fee rounding, cost basis, cash and
holdings against recorded principal. Tampering, missing/partial receipts,
unauthorized scope, orphan fills or receipts and excessive audit history are
explicitly unverified. Exit 0: recorded and reconciled priced wallets; exit 2:
review required, including unattested legacy wallets; exit 3: no priced wallets;
other errors are unavailable/denied. The fixed synthetic legacy ledger is not
part of this report. The prospective opening policy below changes new wallets only; population-bound account high-water drawdown enforcement remains pending. Nothing here enables or authorizes orders,
changes risk limits, calls an exchange, or activates Live Trading.


### Future-only virtual opening settings (migrations 060–061)

Open My Risk Settings while paper entries are paused. Save a virtual opening
amount for INR and/or USDT. The owner and quote are bound to the signed-in
session and same transaction lock as settlement. The system default is stored
in MySQL; a missing/invalid DB policy blocks a new opening. Existing safe
currency ceilings (10,000 INR / 1,000 USDT) remain upper bounds, not runtime
funding values; a valid owner setting may lower the prospective amount.
No additional funds or receipts are created by changing settings.

For new wallets, settlement, reserved orders, account-wide risk, dashboard,
wallet reconciliation and automated exit checks use each recorded opening
principal, not the latest prospective policy. An invalid receipt fails
closed. Earlier genuinely unattested legacy balances retain their existing
arithmetic contract for compatibility, are clearly identified as needing
funding review, and are not treated as verified drawdown principal.
The separate fixed synthetic fixture keeps its historical funding contract.

The existing pure position planning preview is an explicitly hypothetical
scenario, not a wallet balance or trade authorization. All existing paper
risk limits remain in force. No exchange API, real money, live execution or
drawdown enforcement is enabled. Back up and verify restore before applying
migrations locally; Windows/local acceptance is pending.

### Funding-bound paper equity evidence (migration 062)

Each new attested priced-paper equity sample now records a separate immutable
owner/quote proof in its existing settlement-locked transaction. The evidence
binds wallet IDs, receipt identities, exact recorded opening principal, saved
cash and holdings, verified closed candle marks, and historical fill prefix
digests. Reconciliation checks each prior prefix against current immutable
wallet membership and verifies historical marks and sample arithmetic.
A new independently funded wallet adds its actual principal to the adjusted
sampled high-water capital; prior sampled gains are preserved. It does not
reset history or invent missing samples. Previous preview-only samples and
legacy/fixed-fixture balances are not promoted to attested evidence. Missing,
changed or non-monotonic evidence remains review-required; the verifier requests review above 50 wallets or 5,000 fills instead of silently discarding older history. The historical samples are now read in indexed 100-sample pages across the entire recorded history (no 2,000-sample cutoff).

Open Paper Drawdown for the owner-scoped monitoring result. The stronger
sampled peak is advisory, not a continuous maximum or a proven pre-trade
baseline. Guard readiness remains false; no order, exit or cancel path is
changed by this increment. Full bootstrap and all-history efficient
verification/enforcement remain pending. No Live Trading or real orders.


### All-history funded equity verification (monitoring-only)

The funding evidence verifier reads every saved proof in order with indexed
keyset pages of 100 rows, retaining the historic principal-adjusted peak
from the very first recorded sample. It uses batch historical candle queries
and transaction-local verified fill-prefix reuse; it never skips early
evidence or accepts incomplete pages. A repeatable-read snapshot is used
for UI verification. No database schema or historic rows are changed.

A genuinely untouched owner/quote is reported as `PRISTINE_SCOPE_UNFUNDED`
only after checking all wallet, funding, fill, order, and sample history for
that scope (including the fixed fixture history for INR). This is not an
authorized bootstrap and creates no wallet. Any earlier records without
an active attested population are review-required. A first proof containing
previous fills is explicitly labeled `FILLS_BEFORE_FIRST_SAMPLE_REVIEW_REQUIRED`.
An all-recorded-samples peak does not prove unsampled market history or
authorize a trade; `guard_ready` stays false. Efficient pre-trade
authorization/bootstrap, legacy reconciliation and buy-only enforcement
remain pending. Existing exit/cancel and paper risk behavior are unchanged.

### Explicit pristine paper drawdown baseline approval (migration 063)

Paper Drawdown now offers an explicit, owner-confirmed baseline action only
for an unfunded pristine owner/quote. Paper entries must be paused; the
approval rechecks all wallet, order, fill, receipt, snapshot and proof
history under the existing shared settlement-control and owner locks.
Historical activity (including canceled/legacy records) cannot receive a
retroactive pristine approval. The one-time record contains its owner,
quote, database approval timestamp, dynamic future funding policy and
drawdown cap for audit, and exact consistency digest. Repeated requests
cannot rewrite it. It does not create a wallet, deposit, fabricated opening,
sample, peak or order and does not alter any control flag. Future capital
settings still apply only to new actual wallet receipts.

A later read verifies the approval identity and rejects known activity or
snapshot time predating it. The page distinguishes an authorized empty scope,
an approved scope awaiting real samples, a sampled approved scope, and
unapproved/legacy history requiring review. The digest is an application
consistency check, not a signature against a fully privileged DB operator.
An authorized pristine declaration is only a prerequisite, NOT evidence of
continuous historical equity and NOT a trade approval. The buy-only
drawdown gate is still OFF. Existing paper entries/exits/cancellations are
unchanged by this release; Live Trading remains OFF.

### Fresh verified paper BUY preflight (monitoring-only)

Open **Read-only BUY Preflight** from Paper Drawdown. Select a saved owner
pair (active wallet, open order or enabled plan) and approved enabled
strategy, plus hypothetical lot count. The preview holds the existing
paper control and owner locks, requires an explicit authorized pristine
baseline or recently verified funded sample history, reads the exact last
closed minute from the verified candle database for every held pair and
target, and calculates hypothetical immediate market BUY. Missing, stale
or invalid selected/held marks and stale or unverified sample history are
distinct review reasons; no stale-price or fake baseline fallback.

The preview uses actual current principal, a future DB opening policy for a
hypothetical new wallet, prior adjusted sampled peak and fresh verified
equity, exact fictional rounded fees, mark rounding, reserved cash and
pending exposure, existing dynamic pair/order/account limits and paper stop
state. It preserves earlier sampled peak gains after prospective funding.
A threshold hit is a monitoring result, not an order rejection path. A
passing preview is not a trade signal, automatic-rule validation, order
authorization, market-fill guarantee or continuous drawdown measurement.
The transaction always rolls back and never writes a wallet, opening receipt,
sample, trade or risk control. No actual buy, sell, reservation or cancel
path invokes this prototype. Live and drawdown enforcement remain OFF.

### Shared locked BUY candidate / reserved-fill preflight (monitoring-only)

The read-only BUY Preflight can also select an existing owner-scoped
reserved BUY, with its matching approved strategy and pair. It projects
only the selected portion. Its exact verified hold is released in the
projected available-cash and account-exposure calculation; the same
reserved lots are subtracted from the risk-base exposure before adding the
hypothetical fill, avoiding double counting. Other reservations are never
released. Expired, cancelled, wrong-side, wrong-owner, mismatched, corrupted,
insufficient or out-of-price-limit reservations require review.

The internal `acts_paper_buy_settlement_preflight_locked` adapter accepts
the trusted settlement candidate's exact closed minute timestamp and integer
close, and rejects any mismatch with the verified stored DB candle. It must
be called before any settlement mutation inside the existing control/owner
transaction; it never opens, commits or rolls back the caller's transaction.
The independent preview owns and always rolls back its transaction and never
claims a settlement price match. No actual order path invokes the adapter
in this increment. Drawdown remains monitor-only; risk gate activation,
performant transaction-local history checks, reserve-creation/automatic
entry integration, and explicit safe legacy transition are pending.
Existing paper execution, protective/manual sells, cancellations and Live
OFF control are unchanged.

### Shared new reservation and automatic BUY candidate adapters (monitoring-only)

New reservation preview uses the same per-lot maximum rounded cash hold as
paper settlement, not just aggregate notional + fee. It projects immediate
reserved equity unchanged (no fee charged) and conservatively projects the
worst-case eventual per-lot fill costs including extra rounding. The selected
TTL is an allowlisted protocol setting; existing dynamic owner risk and
funding settings remain authoritative. The actual reservation path is not
called by the preview.

A separate trusted automatic BUY adapter validates the explicitly enabled
owner plan, exact approved strategy rule, automatic runtime and feed latch,
exact current feed snapshot, verified contiguous 3-candle DB rule signal,
duplicate candle evidence, and protective-exit priority. It shares the
same transaction-local fresh account equity/fee/peak projection with other
BUY candidates. Trusted settlement adapters also recheck the exact stored
close under row lock at the end. The auto adapter does not start, commit,
or rollback its caller transaction, and does not enable an automatic plan,
unpause a feed, record a decision, create a wallet or place orders. Existing
manual, automatic, reserve and exit/cancel paths do not invoke these
advisory adapters. Drawdown entry gate remains OFF. Efficient durable
authorization-time history checks, explicit opt-in/legacy policy and full
transactional activation wiring/testing remain pending. Live remains OFF.

### Durable full-history drawdown audit checkpoints (migration 064)

Paper Drawdown offers an owner-only **Verify and record checkpoint** action
while paper entries are paused. It fully replays all recorded, verified
source candles, fill prefixes and sampled funding proofs. Only an explicitly
authorized pristine baseline and real verified samples may create a
checkpoint. It saves the original bootstrap digest, ordered proof-prefix
digest, sample count, last bucket, normalized sampled peak gain and previous
checkpoint digest in an append-only owner/quote chain. It creates no new
equity sample, wallet, funding or order and never rewrites any prior record.

Every subsequent complete funded-equity replay must independently match each
existing checkpoint's exact historic proof prefix and gain before reporting
a new sampled peak. Older source candle corruption, removed evidence,
reordered or tampered checkpoints, and missing authorization fail closed
for the report; no rolling-window peak reset. Same horizon is idempotent;
new legitimate samples extend the durable chain. An explicit 10,000-audit
record limit requires review rather than discarding earlier anchors. This
checkpoint is an application consistency record, not a signature against a
fully privileged DB operator. No performance or suffix-only verification
claim: the full source scan still executes under the existing paused
settlement lock for each checkpoint refresh. Efficient incremental source
validation, explicit legacy transition/entry opt-in and whole BUY-only
enforcement are pending; no active gate or Live Trading.


### Paper drawdown readiness opt-in (migration 065)

The signed-in owner can explicitly record readiness for a paper quote only
while entries are paused, after a complete source audit and checkpoint of
the entire saved sample horizon. The immutable declaration binds the
original pristine authorization, exact checkpoint/count, and then-current
dynamic cap (audit-only). It is not permission to start entries. Later
legitimate funding and checkpoints retain the original record; every
readiness lookup still verifies all historical source evidence and anchor
membership. No retrofit, baseline reset or legacy approval is provided.
Missing, stale or invalid evidence cannot produce readiness. The actual
BUY guard remains OFF; exits and cancels are unchanged. Deployment needs
verified local backup/restore first. Live remains OFF.


### Pristine pre-entry drawdown readiness (migration 066)

Before the first paper activity, an owner with a separately authorized
pristine bootstrap can explicitly record readiness while paper entries
are paused. This record contains no funding, sample, checkpoint or peak,
and never enables trading. Subsequent immutable funding and verified
samples are independently audited; until the first sample is captured,
the record reports awaiting evidence rather than readiness. Current
validation rechecks all history relative to both the original bootstrap
and the later opt-in. The existing sampled-checkpoint opt-in and pristine
opt-in are mutually exclusive, with contradictory records review-required.
No legacy history may be silently reclassified or reset. Existing
exit/cancel paths remain unchanged, and Live stays OFF.


### Transactional priced paper BUY drawdown gate (migration 067)

Migration 067 seeds a dynamic system control OFF. Existing priced paper
paths remain unchanged until an authorized local risk operator explicitly
enables the additional gate while paper entries are paused. Enable is
one-way in the application and records the operator/timestamp in the
control row. It does NOT resume paper entries, activate any owner, or
enable live trading. Each owner/quote must have their own valid pristine
or sampled readiness consent; unverified legacy histories cannot enter
new priced BUYs while the gate is ON. Existing SELL/protective exit and
cancellation logic does not consume this gate.

All four priced BUY paths (manual market, reserve creation, reserved
partial fill, automatic BUY) use the same transaction-local admission
before any wallet/order/fill mutation. Exact latest closed DB candle,
current-minute verified funded equity sample (except genuinely pristine
first activity), complete source/peak history, dynamic cap, ordinary
risk, and exact locked marks must pass. A cap reached or exceeded,
changed/stale mark, elapsed candle window or invalid evidence rolls back.
Automatic BUY tries to capture current equity first; manual users need
the existing equity monitor/capture. No current-minute sample means
NO TRADE. Source evidence is fully replayed; no latency or continuous
intraminute maximum claim. Demo/live/real exchange orders are not wired
to this gate. Actual local migration/enable requires verified backup and
separate conscious operator action; this source update does not enable it.

### Gate-ON dual-quote synthetic soak

The separate disposable GitHub CI database exercises 180 accelerated
market minutes with the additional gate ON. Both INR and USDT have
independent database funding and consent. Three consecutive automated
BUY signals per quote verify that the second/third BUY creates the
current-minute equity sample automatically; no manual capture is inserted
between those signals. Later minute samples, a feed outage, two independent
concurrent settlement processes with the same key, and historical
source-candle tamper in one quote exercise actual guarded settlement and
independent quote/owner isolation. Fully verified histories are checkpointed
and checked after reconnect. This is synthetic and accelerated, not an
elapsed real-market test or a claim of returns. The prior 24-hour gate-OFF
restore soak remains separate. The repository default control remains OFF.

### Gate-ON durable restore and longer source-history drill

The enabled-gate CI soak now takes an actual private MySQL backup
while paper entries are paused but the gate remains ON, with a partially
filled INR BUY reservation and both quote positions. The empty isolated
restore must match the hash of every persisted table row (including
authorization, funding receipts, samples, proof chain, checkpoints and
controls). Both copies then independently resume the synthetic timeline
to virtual minute 720, test partial fill/idempotency/owner denial/cancel,
test an old raw source mutation even after restore, and exercise guarded
BUYs after approximately 700 samples per quote. Each branch independently
verifies 718 source samples per quote, retains the prior anchored sampled
gain and closes positions. Final economic state and proof horizons must
match; new wall-clock audit digests are independently checked rather than
forced equal across separate runs. The dump stays private and temporary.

The guarded BUY calculation now reuses the exact verified report produced
by owner consent validation inside its *same* locked repeatable-read
settlement transaction. It avoids the redundant second complete replay;
every source sample and checkpoint still needs verification each actual
BUY. No persisted shortcut, caller-provided evidence or cross-transaction
cache is accepted. This is an accelerated isolated DB test, not a
real-market timing, continuous intraminute drawdown or return claim.

### Owner-bound demo BUY account admission

New sandbox opening baselines use an owner-bound v2 digest covering the
provider, credential-key digest, owner, zero pre-activity cutoff and actual
observed balances. This does not change the previous table schema or
rewrite old v1 receipts. Legacy v1 balances remain readable for review,
but cannot authorize a new demo BUY. No new baseline can be captured for
a key generation with earlier orders, or where another owner's current
or historical baseline/order exists. Key digest does not prove exchange
account identity across different keys or external account activity.

Before either manual or automatic sandbox BUY submits, the common gateway
holds the provider lock and requires the owner's bound opening receipt,
complete matched subsequent terminal fills and native-asset fees, and a
fresh signed account response for the same active credentials. The current
unencumbered spot wallet must match all reconstructed balances exactly.
Order notional uses exact decimal arithmetic and must be strictly less
than verified free USDT, leaving positive remainder. The observation
window is bounded to 15 seconds from the synchronous account-read start;
profile rotation/disable shares the provider lock and credentials are
rechecked before journaling. On failure there is no new submission; account
reads and actual submit attempts are distinguished. Status/cancel remain
independent, and the balance/history BUY gate is not imposed on existing
SELLs. New submissions using another owner's known account scope are
denied, including SELLs. No live endpoint/order is enabled.

This does not yet validate dynamic exchange instrument filters, actual fee
rates/fee-currency buffer, or held-quantity/strategy-specific protective
demo exits. Sandbox account identity, remote fills and sustained pilot
still need separate local verification with actual authorized demo account
credentials. CI uses fictional keys and injected responses only.

Demo instrument metadata (migration 068): local read-only CLI
`php scripts/demo-instrument.php OWNER_ID ENABLED_PLAN_ID` captures verified
public sandbox instrument specification to an owner/key-bound append-only
receipt. It uses the selected saved plan and current v2 baseline, no static
pair/filters, never sends an order, and is NOT an execution readiness claim.
Freshness, exact basic filter validation, and both provider fixture tests
precede future BUY-gate integration. Live OFF.

Migration 069: the common sandbox BUY gateway (manual and automatic) now
always refreshes the fixed public instrument endpoint and verifies the exact
new owner/key/symbol receipt, rejects failed refresh without cached fallback,
and checks the requested price tick, quantity step/range and published
notional bounds before journal creation. Journal links the new evidence ID
and hash; pre-submit recheck validates same receipt plus existing account
freshness, brakes, and automatic plan/strategy/candle. Previous historical
orders retain NULL links; status, cancellation and SELL paths unchanged.
This is not full exchange acceptance: dynamic reference price bands,
account-specific filters and fee asset/rate allowance remain pending; no
actual demo credentials, local pilot or live activation verified.

Migration 070: automatic and manual sandbox BUY also require fresh dynamic
relative-price evidence. Binance Spot Testnet uses its published
`/api/v3/referencePrice` with the intersection of advertised PERCENT_PRICE
and BUY-side PERCENT_PRICE_BY_SIDE bounds. Bybit Demo spot uses
`/v5/market/price-limit` buyLmt as the BUY ceiling (sellLmt is not a BUY floor).
Missing/null/unsupported reference, invalid or stale/future exchange
timestamp, wrong symbol or unavailable response fail closed, not a candle
substitution or cached band. The v2 receipt binds both exact public bodies
and observation time to the existing owner/key/symbol journal evidence;
historical v1 preview/BUY receipts remain readable without retrofits and
cannot satisfy new BUY admission. No real exchange call/order in tests.
Official protocols:
https://developers.binance.com/docs/binance-spot-api-docs/testnet/rest-api/market-data-endpoints ,
https://developers.binance.com/docs/binance-spot-api-docs/filters ,
https://bybit-exchange.github.io/docs/v5/market/order-price-limit .
Actual remote account acceptance, exact fallback for explicitly absent
Binance reference, dynamic fee/account filters and protective demo exits
remain pending. Live OFF.

Migration 071: every sandbox BUY now requests current account-specific signed
fee information on the fixed sandbox host. Binance Spot Testnet
`/api/v3/account/commission`: full sum of standard, special and tax maker/
taker plus BUY components; choose larger maker/taker total. If an active
discount could change the fee currency, deny rather than assume BNB or a
discount. Bybit Demo attempts documented spot `/v5/account/fee-rate`; the
general endpoint is documented, but it is not explicitly listed in the Demo
supported-account API list. An unsupported/error response therefore denies
BUY, with no production endpoint/fixed fee fallback. Real demo availability
has not been tested. Normal BUY expects acquired-base fee; actual currency
must still be obtained from fills. A conservative USDT equivalent of the full
fee, plus notional, is rounded up to 8-decimal units against freshly matched
free USDT, and net acquired base must remain positive. This is a conservative
estimate, not a guarantee of exchange rounding on multiple partial fills.
The v3 owner/key/symbol receipt hashes both instrument/band responses, fee
response and observed free quote; older receipts remain unchanged and cannot
admit new BUY. Existing status/cancel/SELL and Live OFF unchanged. Test
transport is synthetic only, no remote account or order.
Sources: https://developers.binance.com/docs/binance-spot-api-docs/testnet/rest-api ,
https://developers.binance.com/docs/binance-spot-api-docs/faqs/commission_faq ,
https://bybit-exchange.github.io/docs/v5/account/fee-rate ,
https://bybit-exchange.github.io/docs/v5/demo ,
https://www.bybit.com/en/help-center/article/Bybit-Spot-Fees-Explained .

Migration 072: sandbox SELL admission uses only the current owner/provider/
credential generation's reconciled ACTS-acquired base inventory (opening
holdings never increase it). All terminal fills and base-denominated fees,
including fees on other symbols, are replayed; unresolved or ambiguous
history, duplicate executions, foreign scope or unmatched/encumbered account
denies. Current matched free base and tracked inventory must both cover the
requested quantity. Evidence body/hash pinned on SELL journal binds opening
and history digests, exact intent, matched balances, owner/key/symbol and
observation time, checked before submit. Explicit sandbox SELL can reduce
owned exposure while paper entries are paused; BUY-only cap/price/fee
preflight does not prevent this exit. Global demo order enable remains
mandatory for any new submit and status/cancel remain available with order
enable OFF. Scheduler status-only recovery also works while entries paused.
This is quantity admission, not automatic protective SL/TP, a guaranteed
fill price, exchange filter compliance or future fee currency guarantee.
Actual local demo account and remote sandbox pilot remain unverified.

Migration 073 freezes each newly admitted demo BUY's validated current
database risk rule (SL/TP basis points, owner/default source identity and
settings) in the BUY journal before submit, bound to owner/provider/key,
symbol, exact intent and instrument evidence. No historic retrofit.
`php scripts/demo-protection.php OWNER_ID PROVIDER SYMBOL` is a local
DB-only read report: complete reconciled terminal fills reconstruct FIFO
lots, net acquired base after actual base fees and quote cost plus actual
quote fees; partial disposal allocates exact floor-proportional cost with
remaining rounding residue kept in the surviving lot. Each lot retains
its own frozen risk rule even if current settings change. Exact quote-value
SL/TP thresholds are derived from remaining cost (12-decimal precision);
these are NOT executable price/mark/fee forecasts. Old buys without frozen
rule stay explicit review; invalid/tampered source, ambiguous cost or
third-asset fee valuation require review, never guesses. Not a protective
trigger or automatic SELL feature yet; no real account/market requests in
this report or real exchange order tests. Existing manual risk-reducing
SELL and status/cancel unchanged; Live OFF.

Migration 074: local read-only `php scripts/demo-exit-observe.php OWNER_ID
PROVIDER SYMBOL` records SL/TP/HOLD observations for the oldest reconciled
FIFO protective lot. It requires the current matched unencumbered account,
fresh authenticated SELL-side fee rate (Binance standard/special/tax plus
SELL components, max maker/taker; Bybit documented spot fee response) and
fixed sandbox best bid with displayed quantity sufficient for the entire
lot. Gross quote rounds down and full fee rounds up at 8 decimals; compare
net quote to frozen exact cost-based thresholds. Binance bookTicker has no
exchange timestamp; bounded local synchronous observation only. Bybit
spot orderbook requires current exchange timestamp/matching-engine time,
exact symbol and non-crossed book. Thin/missing/stale/future/wrong/invalid
data or unsupported fee response yields review/no observation. Append-only
owner/key/symbol receipt pins original position/history, matched balances,
fee and book raw response, observation times and exact valuation; verify
digest/freshness/recalculation after save. No order request, authorization
or guaranteed fill implied; only read-only evidence. SELL step/min/max
notional, current band, dust handling and executable quote freshness
must be independently checked before future protective execution. Actual
remote Bybit demo fee endpoint support remains unverified. No real
exchange requests in tests; Live OFF.
Sources: https://developers.binance.com/docs/binance-spot-api-docs/testnet/rest-api ,
https://bybit-exchange.github.io/docs/v5/market/orderbook .

Protective exit observation v2: the read-only preview also refreshes current
sandbox spot instrument metadata and SELL-side price limits before obtaining
the latest best bid. Binance uses intersection of PERCENT_PRICE and ASK
multipliers against non-null Testnet reference; Bybit uses current sellLmt
floor (not BUY ceiling). Floors a candidate limit to published price tick
at/below bid, caps oldest FIFO lot quantity by verified free base, displayed
bid depth, max quantity and max notional, and floors to current quantity step.
Rejects zero/dust-only/minimum-notional/price-range failures; never rounds
UP or consumes the next lot. The residual quantity/cost remains tracked,
and residual dust at observed limit is flagged. Proportional selected cost
uses same exact floor allocation as FIFO disposal; SL/TP/HOLD net valuation
uses selected rounded quantity and conservative limit+SELL fee. V2 receipt
binds exact instrument/band raw responses and observation times as well as
existing account/position/bid/fee evidence. V1 observations remain readable
historical previews but never pass required-v2 validation. No submit,
authorization or fill guarantee; account-specific filters, idempotent
explicit enable and trigger/order lifecycle remain pending. Live OFF.

Migrations 075–077: local per-owner/provider/key-generation/symbol
protective reservation control defaults OFF (missing/rotated profile).
Every profile save/enable/disable monotonically advances generation; even
same-key disable/enable revokes previous consent. Explicit local ON with
verified protected inventory authorizes planning reservations ONLY:
`php scripts/demo-protection-control.php OWNER_ID PROVIDER SYMBOL on "ENABLE DEMO PROTECTION RESERVATIONS"`.
Use `show` or `off` instead of ON to inspect or revoke. A new read-only
observation v3 captured after consent binds profile ID/revision/sealed
identity; V1/V2 remain readable but cannot reserve. `reserve OBSERVATION_ID`
creates one append-only RESERVED_NOT_AUTHORIZED record in a transaction
under provider lock, only on current verified SL/TP, never HOLD/stale/
foreign/tampered/current-position mismatch. Stable claim binds oldest
lot plus full history, so repeated observations/trigger/consent/revision
cannot duplicate unchanged-lot reservations. No demo exchange journal
row or real submit is created. The reserved client ID is blocked in
ordinary manual submit; unrelated manual risk-reducing SELL, status and
cancel remain unaffected. Reservations are not order authorization;
future executor must revalidate current evidence, explicit execution
enable and stable journal lifecycle. No scheduler or live activation yet.
