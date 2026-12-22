CREATE TABLE app_demo_pilot_run (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user BIGINT UNSIGNED NOT NULL,
  status TINYINT UNSIGNED NOT NULL,
  created DATETIME NOT NULL,
  created_at BIGINT UNSIGNED NOT NULL,
  modified DATETIME NOT NULL,
  modified_at BIGINT UNSIGNED NOT NULL,
  `by` BIGINT UNSIGNED NOT NULL,
  plan_id BIGINT UNSIGNED NOT NULL,
  provider ENUM('bybit_demo','binance_testnet') NOT NULL,
  symbol VARCHAR(35) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  result_state VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'RUNNING',
  request_attempted TINYINT UNSIGNED NOT NULL DEFAULT 0,
  recovery_only TINYINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY(id), KEY ix_demo_pilot_scope(user,plan_id,created_at),
  CHECK (user>0 AND plan_id>0 AND status IN (3,4) AND request_attempted IN (0,1) AND recovery_only IN (0,1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
