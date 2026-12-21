#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
root="$PWD"
# This drill never points at staging, production, or a user's MySQL instance.
[[ "${GITHUB_ACTIONS:-}" == true && "${ACTS_ENV:-}" == test &&
   "${ACTS_DB_HOST:-}" == 127.0.0.1 && "${ACTS_DB_PORT:-}" == 3306 &&
   "${ACTS_DB_NAME:-}" == acts_test && "${ACTS_MYSQL_CONTAINER:-}" =~ ^[a-f0-9]{64}$ &&
   -n "${ACTS_CI_ROOT_PASSWORD:-}" ]]
[[ "${ACTS_CI_MYSQL_IMAGE:-}" =~ ^mysql:8\.(0|4)$ && "$(docker inspect --format '{{.Config.Image}}' "$ACTS_MYSQL_CONTAINER")" == "$ACTS_CI_MYSQL_IMAGE" ]]
up=acts_test_upgrade
restore=acts_test_restore
baseline=d61793d7f8a4f4c2d40fbc2ba270e85e021daecd
scratch="$(mktemp -d)"
trap 'rm -rf "$scratch"' EXIT
umask 077
mkdir "$scratch/baseline"
git archive "$baseline" | tar -x -C "$scratch/baseline"

ci_mysql() {
  MYSQL_PWD="$ACTS_CI_ROOT_PASSWORD" docker exec -i -e MYSQL_PWD "$ACTS_MYSQL_CONTAINER" mysql -uroot --batch --skip-column-names "$@"
}
ci_mysql <<'SQL'
CREATE DATABASE acts_test_upgrade;
CREATE DATABASE acts_test_restore;
GRANT ALL ON acts_test_upgrade.* TO 'acts_test'@'%';
GRANT ALL ON acts_test_restore.* TO 'acts_test'@'%';
SQL

(
  cd "$scratch/baseline"
  export ACTS_DB_NAME="$up"
  php private/migration/run.php
  bash tests/account_smoke.sh
  php tests/strategy_approval.php
  php tests/risk_policy.php --db
  php tests/paper_wallet.php
)

before="$(ACTS_DB_NAME="$up" php "$root/tests/schema_fingerprint.php" business)"
MYSQL_PWD="$ACTS_CI_ROOT_PASSWORD" docker exec -e MYSQL_PWD "$ACTS_MYSQL_CONTAINER" mysqldump -uroot \
  --single-transaction --no-tablespaces --set-gtid-purged=OFF --skip-add-drop-table "$up" >"$scratch/baseline.sql"
[[ -s "$scratch/baseline.sql" ]]
[[ "$(ci_mysql -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='$restore'")" == 0 ]]
ci_mysql "$restore" <"$scratch/baseline.sql"
restored_before="$(ACTS_DB_NAME="$restore" php "$root/tests/schema_fingerprint.php" business)"
[[ "$restored_before" == "$before" ]]
echo 'PASS: restored the previous release backup into an empty disposable database.'

fresh="$(ACTS_DB_NAME=acts_test php "$root/tests/schema_fingerprint.php" contract)"
for target in "$up" "$restore"; do
  export ACTS_DB_NAME="$target"
  php private/migration/run.php
  [[ "$(php tests/schema_fingerprint.php business)" == "$before" ]]
  [[ "$(php tests/schema_fingerprint.php contract)" == "$fresh" ]]
  php private/migration/run.php | tee "$scratch/rerun.log"
  grep -Fx 'Already current; no migrations applied.' "$scratch/rerun.log"
done
echo 'PASS: direct upgrade and restored upgrade preserved users, wallets and orders; both match fresh schema and migration history.'

# Existing priced fills must survive the side/cost migration as historical buys.
legacy=acts_test_priced_legacy
mkdir "$scratch/priced"
git archive 6d540e440f58c9a6c25288d9c2a38027532dee42 | tar -x -C "$scratch/priced"
ci_mysql <<'SQL'
CREATE DATABASE acts_test_priced_legacy;
GRANT ALL ON acts_test_priced_legacy.* TO 'acts_test'@'%';
SQL
export ACTS_DB_NAME="$legacy"
(
  cd "$scratch/priced"
  php private/migration/run.php
  bash tests/account_smoke.sh
  php tests/strategy_approval.php
  php tests/risk_policy.php --db
  php tests/paper_wallet.php
  php tests/priced_paper.php
)
php private/migration/run.php
php tests/priced_paper.php --legacy
echo 'PASS: an existing priced buy upgraded and settled as a paper sell.'
