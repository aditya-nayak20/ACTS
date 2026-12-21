CREATE TABLE app_live_risk_plan (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user BIGINT UNSIGNED NOT NULL,
  status TINYINT UNSIGNED NOT NULL,
  created DATETIME NOT NULL,
  created_at BIGINT UNSIGNED NOT NULL,
  modified DATETIME NOT NULL,
  modified_at BIGINT UNSIGNED NOT NULL,
  `by` BIGINT UNSIGNED NOT NULL,
  quote ENUM('INR','USDT') NOT NULL,
  max_order_minor BIGINT UNSIGNED NOT NULL,
  max_exposure_minor BIGINT UNSIGNED NOT NULL,
  max_daily_loss_minor BIGINT UNSIGNED NOT NULL,
  max_fee_minor BIGINT UNSIGNED NOT NULL,
  stop_loss_bps SMALLINT UNSIGNED NOT NULL,
  take_profit_bps SMALLINT UNSIGNED NOT NULL,
  PRIMARY KEY(id), UNIQUE KEY uq_live_risk_owner_quote(user,quote),
  CHECK (user>0 AND status=0 AND max_order_minor>0 AND max_exposure_minor>=max_order_minor
    AND max_daily_loss_minor BETWEEN 1 AND max_exposure_minor
    AND max_fee_minor BETWEEN 1 AND max_order_minor
    AND stop_loss_bps BETWEEN 1 AND 10000 AND take_profit_bps BETWEEN 1 AND 10000)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
