CREATE TABLE app_demo_trailing_rule (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 user BIGINT UNSIGNED NOT NULL,status TINYINT UNSIGNED NOT NULL,
 created DATETIME NOT NULL,created_at BIGINT UNSIGNED NOT NULL,modified DATETIME NOT NULL,modified_at BIGINT UNSIGNED NOT NULL,`by` BIGINT UNSIGNED NOT NULL,
 provider ENUM('bybit_demo','binance_testnet') NOT NULL,
 symbol VARCHAR(35) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 sequence_no INT UNSIGNED NOT NULL,
 trailing_bps INT UNSIGNED NOT NULL,
 evidence_body TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
 evidence_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 PRIMARY KEY(id), UNIQUE KEY uq_demo_trailing_rule(user,provider,symbol,sequence_no),
 CHECK(user>0 AND status=1 AND sequence_no>0 AND trailing_bps<=10000)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
