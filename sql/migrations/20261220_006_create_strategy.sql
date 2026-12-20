CREATE TABLE app_strategy (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user BIGINT UNSIGNED NOT NULL,
  status TINYINT UNSIGNED NOT NULL,
  created DATETIME NOT NULL,
  created_at BIGINT UNSIGNED NOT NULL,
  modified DATETIME NOT NULL,
  modified_at BIGINT UNSIGNED NOT NULL,
  `by` BIGINT UNSIGNED NOT NULL,
  strategy_key VARCHAR(48) NOT NULL,
  version SMALLINT UNSIGNED NOT NULL,
  title VARCHAR(100) NOT NULL,
  quote_currency CHAR(4) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_strategy_version (strategy_key,version),
  KEY ix_strategy_owner_status (user,status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
