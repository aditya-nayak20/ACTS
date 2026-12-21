CREATE TABLE app_candle_history (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user BIGINT UNSIGNED NOT NULL,
  status TINYINT UNSIGNED NOT NULL,
  created DATETIME NOT NULL,
  created_at BIGINT UNSIGNED NOT NULL,
  modified DATETIME NOT NULL,
  modified_at BIGINT UNSIGNED NOT NULL,
  `by` BIGINT UNSIGNED NOT NULL,
  pair VARCHAR(48) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  candle_interval ENUM('1m','15m','1h','1d') NOT NULL,
  open_time_ms BIGINT UNSIGNED NOT NULL,
  open_price DECIMAL(48,18) NOT NULL,
  high_price DECIMAL(48,18) NOT NULL,
  low_price DECIMAL(48,18) NOT NULL,
  close_price DECIMAL(48,18) NOT NULL,
  volume DECIMAL(48,18) NOT NULL,
  fetched_ms BIGINT UNSIGNED NOT NULL,
  source VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  PRIMARY KEY(id),
  UNIQUE KEY uq_candle_history (user,pair,candle_interval,open_time_ms),
  CHECK (user=0 AND status=1 AND open_price>0 AND low_price>0 AND close_price>0
    AND high_price>=GREATEST(open_price,close_price,low_price) AND low_price<=LEAST(open_price,close_price)
    AND volume>=0 AND fetched_ms>open_time_ms AND source='CoinDCX public')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
