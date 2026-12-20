CREATE TABLE app_paper_risk_rule (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user BIGINT UNSIGNED NOT NULL,
  status TINYINT UNSIGNED NOT NULL,
  created DATETIME NOT NULL,
  created_at BIGINT UNSIGNED NOT NULL,
  modified DATETIME NOT NULL,
  modified_at BIGINT UNSIGNED NOT NULL,
  `by` BIGINT UNSIGNED NOT NULL,
  quote ENUM('INR','USDT') NOT NULL,
  pair_exposure_minor INT UNSIGNED NOT NULL,
  pair_daily_loss_minor INT UNSIGNED NOT NULL,
  account_exposure_minor INT UNSIGNED NOT NULL,
  account_daily_loss_minor INT UNSIGNED NOT NULL,
  stop_loss_bps SMALLINT UNSIGNED NOT NULL,
  take_profit_bps SMALLINT UNSIGNED NOT NULL,
  PRIMARY KEY(id), UNIQUE KEY uq_paper_risk_owner_quote(user,quote),
  CHECK (status=1 AND pair_exposure_minor>0 AND pair_daily_loss_minor>0
    AND account_exposure_minor>=pair_exposure_minor AND account_daily_loss_minor>=pair_daily_loss_minor
    AND stop_loss_bps BETWEEN 1 AND 10000 AND take_profit_bps BETWEEN 1 AND 10000)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
