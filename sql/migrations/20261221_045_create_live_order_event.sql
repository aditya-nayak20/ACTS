CREATE TABLE app_live_order_event (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user BIGINT UNSIGNED NOT NULL,
  status TINYINT UNSIGNED NOT NULL,
  created DATETIME NOT NULL,
  created_at BIGINT UNSIGNED NOT NULL,
  modified DATETIME NOT NULL,
  modified_at BIGINT UNSIGNED NOT NULL,
  `by` BIGINT UNSIGNED NOT NULL,
  intent_id BIGINT UNSIGNED NOT NULL,
  revision BIGINT UNSIGNED NOT NULL,
  recovery_state ENUM('DRAFT','REVIEW_REQUIRED','EXCHANGE_OPEN','TERMINAL_NEEDS_LEDGER_REVIEW') NOT NULL,
  observation_json TEXT DEFAULT NULL,
  source ENUM('fixture') NOT NULL,
  PRIMARY KEY(id), UNIQUE KEY uq_live_event_revision (intent_id,revision),
  KEY ix_live_event_owner (user,intent_id,revision),
  CHECK (status=1 AND user>0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
