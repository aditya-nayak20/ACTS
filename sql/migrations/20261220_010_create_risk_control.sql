CREATE TABLE app_risk_control (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user BIGINT UNSIGNED NOT NULL,
  status TINYINT UNSIGNED NOT NULL,
  created DATETIME NOT NULL,
  created_at BIGINT UNSIGNED NOT NULL,
  modified DATETIME NOT NULL,
  modified_at BIGINT UNSIGNED NOT NULL,
  `by` BIGINT UNSIGNED NOT NULL,
  control_key VARCHAR(48) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_risk_control_key (control_key),
  KEY ix_risk_control_user_status (user,status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
