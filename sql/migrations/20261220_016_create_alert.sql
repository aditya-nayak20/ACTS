CREATE TABLE app_alert (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user BIGINT UNSIGNED NOT NULL,
  status TINYINT UNSIGNED NOT NULL,
  created DATETIME NOT NULL,
  created_at BIGINT UNSIGNED NOT NULL,
  modified DATETIME NOT NULL,
  modified_at BIGINT UNSIGNED NOT NULL,
  `by` BIGINT UNSIGNED NOT NULL,
  event_type VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  reference_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY(id),
  UNIQUE KEY uq_alert_event (user,event_type,reference_id),
  KEY ix_alert_inbox (user,status,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
