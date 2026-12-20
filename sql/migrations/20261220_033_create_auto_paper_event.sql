CREATE TABLE app_auto_paper_event (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user BIGINT UNSIGNED NOT NULL,
  status TINYINT UNSIGNED NOT NULL,
  created DATETIME NOT NULL,
  created_at BIGINT UNSIGNED NOT NULL,
  modified DATETIME NOT NULL,
  modified_at BIGINT UNSIGNED NOT NULL,
  `by` BIGINT UNSIGNED NOT NULL,
  plan_id BIGINT UNSIGNED NOT NULL,
  strategy_id BIGINT UNSIGNED NOT NULL,
  pair VARCHAR(48) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  bucket_kind ENUM('candle','check') NOT NULL,
  bucket_ms BIGINT UNSIGNED NOT NULL,
  outcome ENUM('fill','no_signal','no_trade') NOT NULL,
  reason VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  side ENUM('buy','sell') DEFAULT NULL,
  fill_id BIGINT UNSIGNED DEFAULT NULL,
  PRIMARY KEY(id),
  UNIQUE KEY uq_auto_event_bucket (user,plan_id,bucket_kind,bucket_ms,reason),
  UNIQUE KEY uq_auto_event_fill (user,fill_id),
  CHECK ((outcome='fill' AND fill_id IS NOT NULL AND side IS NOT NULL)
      OR (outcome IN ('no_signal','no_trade') AND fill_id IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
