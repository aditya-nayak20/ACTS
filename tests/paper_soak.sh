#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
[[ "${GITHUB_ACTIONS:-}" == true && "${ACTS_ENV:-}" == test &&
   "${ACTS_DB_HOST:-}" == 127.0.0.1 && "${ACTS_DB_PORT:-}" == 3306 &&
   "${ACTS_DB_NAME:-}" == acts_test && "${ACTS_MYSQL_CONTAINER:-}" =~ ^[a-f0-9]{64}$ &&
   -n "${ACTS_CI_ROOT_PASSWORD:-}" ]]
[[ "${ACTS_CI_MYSQL_IMAGE:-}" =~ ^mysql:8\.(0|4)$ && "$(docker inspect --format '{{.Config.Image}}' "$ACTS_MYSQL_CONTAINER")" == "$ACTS_CI_MYSQL_IMAGE" ]]
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
umask 077
ci_mysql() {
    MYSQL_PWD="$ACTS_CI_ROOT_PASSWORD" docker exec -i -e MYSQL_PWD "$ACTS_MYSQL_CONTAINER" mysql -uroot --batch --skip-column-names "$@"
}
ci_mysql <<'SQL'
CREATE DATABASE acts_test_soak;
CREATE DATABASE acts_test_soak_restore;
GRANT ALL ON acts_test_soak.* TO 'acts_test'@'%';
GRANT ALL ON acts_test_soak_restore.* TO 'acts_test'@'%';
SQL
export ACTS_DB_NAME=acts_test_soak
php private/migration/run.php
openssl rand -hex 16 | php scripts/create-demo-user.php soak-a@example.invalid 'Soak Alpha'
openssl rand -hex 16 | php scripts/create-demo-user.php soak-b@example.invalid 'Soak Beta'
openssl rand -hex 16 | php scripts/create-demo-user.php soak-admin@example.invalid 'Soak Admin' admin
php tests/paper_soak.php first
checkpoint=$(php tests/paper_soak.php fingerprint)
MYSQL_PWD="$ACTS_CI_ROOT_PASSWORD" docker exec -e MYSQL_PWD "$ACTS_MYSQL_CONTAINER" mysqldump -uroot \
    --single-transaction --no-tablespaces --set-gtid-purged=OFF --skip-add-drop-table acts_test_soak >"$work/demo.sql"
[[ -s "$work/demo.sql" ]]
[[ "$(ci_mysql -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='acts_test_soak_restore'")" == 0 ]]
ci_mysql acts_test_soak_restore <"$work/demo.sql"
[[ "$(ACTS_DB_NAME=acts_test_soak_restore php tests/paper_soak.php fingerprint)" == "$checkpoint" ]]
php tests/paper_soak.php second
original=$(php tests/paper_soak.php fingerprint)
export ACTS_DB_NAME=acts_test_soak_restore
php tests/paper_soak.php second
restored=$(php tests/paper_soak.php fingerprint)
[[ "$original" == "$restored" ]]
echo 'PASS: 12-hour checkpoint restored in a separate DB; both paths finish with the same wallets, fills, orders and worker state.'
