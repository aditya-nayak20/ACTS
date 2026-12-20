# ACTS | Autonomous Crypto Trading System

Phase 1 foundation for the internal ACTS project. PHP is procedural; MySQL access uses procedural MySQLi. No CoinDCX keys, real-order route, withdrawals, AI execution, or live trading are included. This is separate from My_TradingBrain.

## Local setup

Provisional development targets: PHP 8.3 with mysqli and MySQL 8.0. MariaDB is not validated. Verify your XAMPP database engine before using this example; it may differ.

1. Create a disposable MySQL database named `acts_dev` and a dedicated migration account with access only to that database. Do not use your production database or PHP web-account credentials.
2. Set `ACTS_DB_HOST`, `ACTS_DB_PORT` (default 3306), `ACTS_DB_NAME=acts_dev`, `ACTS_DB_USER`, `ACTS_DB_PASSWORD` and `ACTS_ENV=local` in your shell. An empty password is refused. Sharing code does not share these values.
3. Run `php private/migration/run.php`. Check output and repeat once; a second run should confirm migrations without replaying them. Use `php tests/unit.php` for the independent paper policy checks.
4. Serve only `httpdocs/`, e.g. `php -S 127.0.0.1:8080 -t httpdocs`. The starter UI is a status screen, not a trading engine.

## Migrations

Full replay only for fresh databases; never combine it with a pre-applied snapshot. Migration keys are immutable once shared. A single MySQL advisory lock serializes a run; historic checksums are checked before applying changes. The runner inserts an in-progress ledger record before SQL and only marks it complete after a schema check. If it stops before success, inspect the ledger and schema; do not delete history or rerun SQL blindly. The starter intentionally accepts only its two reviewed, static migrations. Add a migration and its schema verifier together via review. Auth/RBAC, tenant-owned services, backtests, and actual paper-order simulation are not implemented in this milestone.
