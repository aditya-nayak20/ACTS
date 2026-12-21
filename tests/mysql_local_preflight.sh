#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
[[ "${GITHUB_ACTIONS:-}" == true && "${ACTS_ENV:-}" == test &&
   "${ACTS_DB_HOST:-}" == 127.0.0.1 && "${ACTS_DB_PORT:-}" == 3306 &&
   "${ACTS_DB_NAME:-}" == acts_test && "${ACTS_MYSQL_CONTAINER:-}" =~ ^[a-f0-9]{64}$ &&
   "${ACTS_CI_MYSQL_IMAGE:-}" =~ ^mysql:8\.(0|4)$ && -n "${ACTS_CI_ROOT_PASSWORD:-}" ]]
[[ "$(docker inspect --format '{{.Config.Image}}' "$ACTS_MYSQL_CONTAINER")" == "$ACTS_CI_MYSQL_IMAGE" ]]
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
umask 077
ci_mysql() {
    MYSQL_PWD="$ACTS_CI_ROOT_PASSWORD" docker exec -i -e MYSQL_PWD "$ACTS_MYSQL_CONTAINER" mysql -uroot --batch --skip-column-names "$@"
}
ci_mysql <<'SQL'
CREATE DATABASE acts_dev_ci;
CREATE DATABASE acts_dev_ci_restore;
GRANT ALL ON acts_dev_ci.* TO 'acts_test'@'%';
GRANT ALL ON acts_dev_ci_restore.* TO 'acts_test'@'%';
SQL
export ACTS_ENV=local ACTS_DB_NAME=acts_dev_ci
if ACTS_DB_NAME=acts_test php private/migration/run.php; then echo "Wrong environment accepted" >&2; exit 1; fi
if ACTS_DB_HOST=example.invalid php private/migration/run.php; then echo "Non-loopback host accepted" >&2; exit 1; fi
if ACTS_DB_EXPECTED_DATA_DIR=/wrong-data-directory php private/migration/run.php; then echo "Wrong data directory accepted" >&2; exit 1; fi
export ACTS_DB_EXPECTED_DATA_DIR="$(ci_mysql -e 'SELECT @@datadir')"
if [[ "$ACTS_CI_MYSQL_IMAGE" == mysql:8.0 ]]; then
    if ACTS_DB_REQUIRE_84=1 php private/migration/run.php; then echo "Legacy engine accepted for new setup" >&2; exit 1; fi
else
    ACTS_DB_REQUIRE_84=1 php scripts/verify-local.php --connection-only >/dev/null
fi
php scripts/verify-local.php --connection-only >"$work/identity"
grep -F 'schema: acts_dev_ci;' "$work/identity"
grep -F "Loopback MySQL ${ACTS_CI_MYSQL_IMAGE#mysql:}." "$work/identity"
[[ "$(ci_mysql -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='acts_dev_ci'")" == 0 ]]
php private/migration/run.php
php private/migration/run.php | grep -Fx 'Already current; no migrations applied.'
php scripts/verify-local.php | grep -F 'Migration history verified; paper entries paused.'
# Actual dump tool runs inside the isolated server container; the wrapper forwards only
# the child's local SQL password via its environment and uses the same server version.
printf '#!/usr/bin/env bash\nexec docker exec -i -e MYSQL_PWD %s mysqldump "$@"\n' "$ACTS_MYSQL_CONTAINER" >"$work/mysqldump.raw"
# Container TCP loopback route differs from host but is still the same disposable server.
mv "$work/mysqldump.raw" "$work/mysqldump"
chmod 700 "$work/mysqldump"
mkdir "$work/private-home"
export ACTS_MYSQLDUMP_PATH="$work/mysqldump" HOME="$work/private-home"
php scripts/backup-local.php --run | grep -F 'Private local demo backup created:'
mapfile -t dumps < <(find "$work/private-home/ACTS-private-backups" -maxdepth 1 -type f -name '*.sql')
[[ ${#dumps[@]} -eq 1 && -s "${dumps[0]}" ]]
ci_mysql acts_dev_ci_restore <"${dumps[0]}"
expected="$(ci_mysql -e 'SELECT COUNT(*) FROM acts_dev_ci.app_migration')"
[[ "$expected" == "$(ci_mysql -e 'SELECT COUNT(*) FROM acts_dev_ci_restore.app_migration')" ]]
[[ "$(ci_mysql -e "SELECT COUNT(*) FROM acts_dev_ci_restore.app_risk_control WHERE control_key='paper_entries' AND status=0")" == 1 ]]
ACTS_DB_NAME=acts_dev_ci_restore php scripts/verify-local.php | grep -F 'Migration history verified; paper entries paused.'
echo 'PASS: loopback engine identity before migrations, actual private dump/restore, and local verification on selected MySQL family.'
