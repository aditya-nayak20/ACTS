CREATE TABLE app_demo_capability_receipt (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 user BIGINT UNSIGNED NOT NULL,status TINYINT UNSIGNED NOT NULL,
 created DATETIME NOT NULL,created_at BIGINT UNSIGNED NOT NULL,modified DATETIME NOT NULL,modified_at BIGINT UNSIGNED NOT NULL,`by` BIGINT UNSIGNED NOT NULL,
 provider ENUM('bybit_demo','binance_testnet') NOT NULL,
 symbol VARCHAR(35) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 plan_id BIGINT UNSIGNED NOT NULL,
 key_digest CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 profile_id BIGINT UNSIGNED NOT NULL,
 profile_revision BIGINT UNSIGNED NOT NULL,
 mode ENUM('LOCAL_READ_ONLY','TEST_FIXTURE_ONLY') NOT NULL,
 result_state VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 observed_ms BIGINT UNSIGNED NOT NULL,
 evidence_body MEDIUMTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
 evidence_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 PRIMARY KEY(id), UNIQUE KEY uq_demo_capability_receipt(evidence_sha256),
 KEY ix_demo_capability_scope(user,provider,symbol,id),
 CHECK(user>0 AND status=1 AND plan_id>0 AND profile_id>0 AND profile_revision>0 AND observed_ms>0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
