CREATE TABLE app_system_audit_event (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user BIGINT UNSIGNED NOT NULL,
  status TINYINT UNSIGNED NOT NULL,
  created DATETIME NOT NULL,
  created_at BIGINT UNSIGNED NOT NULL,
  modified DATETIME NOT NULL,
  modified_at BIGINT UNSIGNED NOT NULL,
  `by` BIGINT UNSIGNED NOT NULL,
  event_type ENUM('PAPER_RESUMED','PAPER_PAUSED') NOT NULL,
  from_status TINYINT UNSIGNED NOT NULL,
  to_status TINYINT UNSIGNED NOT NULL,
  PRIMARY KEY(id), KEY ix_system_audit_owner_id (user,id),
  CHECK (user=0 AND status=4 AND `by`>0),
  CHECK ((event_type='PAPER_RESUMED' AND from_status=0 AND to_status=1)
    OR (event_type='PAPER_PAUSED' AND from_status=1 AND to_status=0))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
