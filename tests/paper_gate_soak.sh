#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
[[ "${GITHUB_ACTIONS:-}" == true && "${ACTS_ENV:-}" == test &&
   "${ACTS_DB_HOST:-}" == 127.0.0.1 && "${ACTS_DB_PORT:-}" == 3306 &&
   "${ACTS_DB_NAME:-}" == acts_test && "${ACTS_MYSQL_CONTAINER:-}" =~ ^[a-f0-9]{64}$ &&
   -n "${ACTS_CI_ROOT_PASSWORD:-}" ]]
[[ "${ACTS_CI_MYSQL_IMAGE:-}" =~ ^mysql:8\.(0|4)$ && "$(docker inspect --format '{{.Config.Image}}' "$ACTS_MYSQL_CONTAINER")" == "$ACTS_CI_MYSQL_IMAGE" ]]
MYSQL_PWD="$ACTS_CI_ROOT_PASSWORD" docker exec -i -e MYSQL_PWD "$ACTS_MYSQL_CONTAINER" mysql -uroot --batch --skip-column-names <<'SQL'
CREATE DATABASE acts_test_gate_soak;
CREATE DATABASE acts_test_gate_soak_restore;
GRANT ALL ON acts_test_gate_soak.* TO 'acts_test'@'%';
GRANT ALL ON acts_test_gate_soak_restore.* TO 'acts_test'@'%';
SQL
export ACTS_DB_NAME=acts_test_gate_soak
php private/migration/run.php
php tests/paper_gate_soak.php run

# Separate disposable restore; never upload or expose actual dump contents.
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
umask 077
ci_mysql() {
  MYSQL_PWD="$ACTS_CI_ROOT_PASSWORD" docker exec -i -e MYSQL_PWD "$ACTS_MYSQL_CONTAINER" mysql -uroot --batch --skip-column-names "$@"
}
php tests/paper_gate_restore.php prepare
before=$(php tests/paper_gate_restore.php exact-fingerprint)
MYSQL_PWD="$ACTS_CI_ROOT_PASSWORD" docker exec -e MYSQL_PWD "$ACTS_MYSQL_CONTAINER" mysqldump -uroot \
  --single-transaction --no-tablespaces --set-gtid-purged=OFF --skip-add-drop-table acts_test_gate_soak >"$work/gate.sql"
[[ -s "$work/gate.sql" ]]
[[ "$(ci_mysql -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='acts_test_gate_soak_restore'")" == 0 ]]
ci_mysql acts_test_gate_soak_restore <"$work/gate.sql"
[[ "$(ACTS_DB_NAME=acts_test_gate_soak_restore php tests/paper_gate_restore.php exact-fingerprint)" == "$before" ]]
echo 'PASS: actual gate-ON private dump/restored empty DB have identical complete persisted table rows.'
php tests/paper_gate_restore.php resume
original=$(php tests/paper_gate_restore.php business-fingerprint)
export ACTS_DB_NAME=acts_test_gate_soak_restore
php tests/paper_gate_restore.php resume
restored=$(php tests/paper_gate_restore.php business-fingerprint)
[[ "$original" == "$restored" ]]
echo 'PASS: enabled gate original and restored branches independently verify 720 virtual minutes, exact economic state and historical checkpoint horizons.'
