#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
[[ "${GITHUB_ACTIONS:-}" == true && "${ACTS_ENV:-}" == test &&
   "${ACTS_DB_HOST:-}" == 127.0.0.1 && "${ACTS_DB_PORT:-}" == 3306 &&
   "${ACTS_DB_NAME:-}" == acts_test && "${ACTS_MYSQL_CONTAINER:-}" =~ ^[a-f0-9]{64}$ &&
   "${ACTS_CI_MYSQL_IMAGE:-}" =~ ^mysql:8\.(0|4)$ && -n "${ACTS_CI_ROOT_PASSWORD:-}" ]]
[[ "$(docker inspect --format '{{.Config.Image}}' "$ACTS_MYSQL_CONTAINER")" == "$ACTS_CI_MYSQL_IMAGE" ]]
umask 077
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
ci_mysql() {
    MYSQL_PWD="$ACTS_CI_ROOT_PASSWORD" docker exec -i -e MYSQL_PWD "$ACTS_MYSQL_CONTAINER" mysql -uroot --batch --skip-column-names "$@"
}
ci_mysql <<'SQL'
CREATE DATABASE acts_test_demo_restore;
GRANT ALL ON acts_test_demo_restore.* TO 'acts_test'@'%';
CREATE DATABASE acts_dev_transport_fixture_ci;
GRANT ALL ON acts_dev_transport_fixture_ci.* TO 'acts_test'@'%';
SQL
before=$(php tests/demo_protection_restore.php)
[[ "$before" =~ ^[a-f0-9]{64}$ ]]
MYSQL_PWD="$ACTS_CI_ROOT_PASSWORD" docker exec -e MYSQL_PWD "$ACTS_MYSQL_CONTAINER" mysqldump -uroot \
  --single-transaction --no-tablespaces --set-gtid-purged=OFF --skip-add-drop-table acts_test >"$work/demo.sql"
[[ -s "$work/demo.sql" ]]
[[ "$(ci_mysql -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='acts_test_demo_restore'")" == 0 ]]
ci_mysql acts_test_demo_restore <"$work/demo.sql"
restored=$(ACTS_DB_NAME=acts_test_demo_restore php tests/demo_protection_restore.php)
[[ "$(ci_mysql -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='acts_dev_transport_fixture_ci'")" == 0 ]]
ci_mysql acts_dev_transport_fixture_ci <"$work/demo.sql"
ACTS_ENV=local ACTS_DB_NAME=acts_dev_transport_fixture_ci php -d disable_functions=curl_exec tests/demo_transport_isolation_restore.php
[[ "$restored" == "$before" ]]
[[ "$(php tests/demo_protection_restore.php)" == "$before" ]]
echo 'PASS: actual disposable demo dump/restore preserves exact owner/profile/lot/peak/reservation/queue/monitor evidence; restored worker remains disabled.'
