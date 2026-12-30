CREATE TABLE app_demo_instrument_evidence (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user BIGINT UNSIGNED NOT NULL,
  status TINYINT UNSIGNED NOT NULL,
  created DATETIME NOT NULL,
  created_at BIGINT UNSIGNED NOT NULL,
  modified DATETIME NOT NULL,
  modified_at BIGINT UNSIGNED NOT NULL,
  `by` BIGINT UNSIGNED NOT NULL,
  provider ENUM('bybit_demo','binance_testnet') NOT NULL,
  symbol VARCHAR(28) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  key_digest CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  observed_at BIGINT UNSIGNED NOT NULL,
  response_body MEDIUMTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  evidence_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  PRIMARY KEY(id),
  KEY ix_demo_instrument_scope(user,provider,symbol,key_digest,id),
  CHECK(user>0 AND status=1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
