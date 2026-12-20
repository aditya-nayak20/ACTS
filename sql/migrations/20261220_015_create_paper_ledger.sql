CREATE TABLE app_paper_ledger (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user BIGINT UNSIGNED NOT NULL,
  status TINYINT UNSIGNED NOT NULL,
  created DATETIME NOT NULL,
  created_at BIGINT UNSIGNED NOT NULL,
  modified DATETIME NOT NULL,
  modified_at BIGINT UNSIGNED NOT NULL,
  `by` BIGINT UNSIGNED NOT NULL,
  order_id BIGINT UNSIGNED NULL,
  entry_key VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  cash_delta_minor BIGINT NOT NULL,
  units_delta INT NOT NULL,
  PRIMARY KEY(id),
  UNIQUE KEY uq_paper_ledger_entry (user,entry_key),
  KEY ix_paper_ledger_user (user,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
