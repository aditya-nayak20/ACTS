CREATE TABLE app_demo_auto_plan (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user BIGINT UNSIGNED NOT NULL,
  status TINYINT UNSIGNED NOT NULL,
  created DATETIME NOT NULL,
  created_at BIGINT UNSIGNED NOT NULL,
  modified DATETIME NOT NULL,
  modified_at BIGINT UNSIGNED NOT NULL,
  `by` BIGINT UNSIGNED NOT NULL,
  provider ENUM('bybit_demo','binance_testnet') NOT NULL,
  symbol VARCHAR(35) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  strategy_id BIGINT UNSIGNED NOT NULL,
  quantity VARCHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  max_daily_attempts TINYINT UNSIGNED NOT NULL,
  last_candle_ms BIGINT UNSIGNED DEFAULT NULL,
  last_reason VARCHAR(48) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  PRIMARY KEY(id), UNIQUE KEY uq_demo_auto_plan(user,provider,symbol),
  CHECK (status IN (0,1) AND user>0 AND max_daily_attempts BETWEEN 1 AND 5)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
