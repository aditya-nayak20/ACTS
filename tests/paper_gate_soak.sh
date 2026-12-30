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
GRANT ALL ON acts_test_gate_soak.* TO 'acts_test'@'%';
SQL
export ACTS_DB_NAME=acts_test_gate_soak
php private/migration/run.php
php tests/paper_gate_soak.php run
