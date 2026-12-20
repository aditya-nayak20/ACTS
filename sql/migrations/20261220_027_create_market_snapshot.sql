CREATE TABLE app_market_snapshot (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user BIGINT UNSIGNED NOT NULL,
  status TINYINT UNSIGNED NOT NULL,
  created DATETIME NOT NULL,
  created_at BIGINT UNSIGNED NOT NULL,
  modified DATETIME NOT NULL,
  modified_at BIGINT UNSIGNED NOT NULL,
  `by` BIGINT UNSIGNED NOT NULL,
  pair VARCHAR(48) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  checked_ms BIGINT UNSIGNED NOT NULL,
  success_ms BIGINT UNSIGNED DEFAULT NULL,
  candle_open_ms BIGINT UNSIGNED DEFAULT NULL,
  last_close VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  error_code VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  PRIMARY KEY(id), UNIQUE KEY uq_market_snapshot_pair (user,pair),
  KEY ix_market_snapshot_checked (user,checked_ms)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
