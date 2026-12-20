CREATE TABLE app_strategy_event (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user BIGINT UNSIGNED NOT NULL,
  status TINYINT UNSIGNED NOT NULL,
  created DATETIME NOT NULL,
  created_at BIGINT UNSIGNED NOT NULL,
  modified DATETIME NOT NULL,
  modified_at BIGINT UNSIGNED NOT NULL,
  `by` BIGINT UNSIGNED NOT NULL,
  strategy_id BIGINT UNSIGNED NOT NULL,
  action ENUM('create','approve','reject','disable') NOT NULL,
  from_status TINYINT UNSIGNED DEFAULT NULL,
  to_status TINYINT UNSIGNED NOT NULL,
  PRIMARY KEY(id), UNIQUE KEY uq_strategy_event_action (strategy_id,action),
  CHECK ((action='create' AND from_status IS NULL AND to_status=2)
      OR (action='approve' AND from_status=2 AND to_status=11)
      OR (action='reject' AND from_status=2 AND to_status=6)
      OR (action='disable' AND from_status=11 AND to_status=0))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
