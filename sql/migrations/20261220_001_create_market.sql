CREATE TABLE app_market (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user BIGINT UNSIGNED NOT NULL,
  status TINYINT UNSIGNED NOT NULL,
  created DATETIME NOT NULL,
  created_at BIGINT UNSIGNED NOT NULL,
  modified DATETIME NOT NULL,
  modified_at BIGINT UNSIGNED NOT NULL,
  `by` BIGINT UNSIGNED NOT NULL,
  symbol VARCHAR(64) NOT NULL,
  quote_currency CHAR(4) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_market_symbol (symbol),
  KEY ix_market_owner_status (user, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
