CREATE TABLE app_demo_fixture_monitor (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 user BIGINT UNSIGNED NOT NULL,status TINYINT UNSIGNED NOT NULL,
 created DATETIME NOT NULL,created_at BIGINT UNSIGNED NOT NULL,modified DATETIME NOT NULL,modified_at BIGINT UNSIGNED NOT NULL,`by` BIGINT UNSIGNED NOT NULL,
 provider ENUM('bybit_demo','binance_testnet') NOT NULL,
 symbol VARCHAR(35) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 due_ms BIGINT UNSIGNED NOT NULL,
 evidence_body MEDIUMTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
 evidence_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 PRIMARY KEY(id), KEY ix_demo_fixture_monitor_owner(user,provider,symbol,id), KEY ix_demo_fixture_monitor_due(user,due_ms,id),
 CHECK(user>0 AND status=1 AND due_ms>0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
