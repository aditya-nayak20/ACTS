CREATE TABLE app_demo_trailing_sample (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 user BIGINT UNSIGNED NOT NULL,status TINYINT UNSIGNED NOT NULL,
 created DATETIME NOT NULL,created_at BIGINT UNSIGNED NOT NULL,modified DATETIME NOT NULL,modified_at BIGINT UNSIGNED NOT NULL,`by` BIGINT UNSIGNED NOT NULL,
 provider ENUM('bybit_demo','binance_testnet') NOT NULL,
 symbol VARCHAR(35) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 key_digest CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 buy_order_id BIGINT UNSIGNED NOT NULL,
 sequence_no INT UNSIGNED NOT NULL,
 observation_id BIGINT UNSIGNED NOT NULL,
 peak_price_units VARCHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 evidence_body MEDIUMTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
 evidence_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 PRIMARY KEY(id), UNIQUE KEY uq_demo_trailing_sample(buy_order_id,sequence_no),
 UNIQUE KEY uq_demo_trailing_observation(observation_id),
 CHECK(user>0 AND status=1 AND sequence_no>0 AND buy_order_id>0 AND observation_id>0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
