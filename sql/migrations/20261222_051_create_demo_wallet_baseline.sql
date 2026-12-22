CREATE TABLE app_demo_wallet_baseline (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user BIGINT UNSIGNED NOT NULL,
  status TINYINT UNSIGNED NOT NULL,
  created DATETIME NOT NULL,
  created_at BIGINT UNSIGNED NOT NULL,
  modified DATETIME NOT NULL,
  modified_at BIGINT UNSIGNED NOT NULL,
  `by` BIGINT UNSIGNED NOT NULL,
  provider ENUM('bybit_demo','binance_testnet') NOT NULL,
  key_digest CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  cutoff_order_id BIGINT UNSIGNED NOT NULL,
  balances JSON NOT NULL,
  evidence_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  PRIMARY KEY(id), UNIQUE KEY uq_demo_wallet_baseline(user,provider,key_digest),
  CHECK (user>0 AND status=1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
