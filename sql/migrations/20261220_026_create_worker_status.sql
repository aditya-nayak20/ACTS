CREATE TABLE app_worker_status (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user BIGINT UNSIGNED NOT NULL,
  status TINYINT UNSIGNED NOT NULL,
  created DATETIME NOT NULL,
  created_at BIGINT UNSIGNED NOT NULL,
  modified DATETIME NOT NULL,
  modified_at BIGINT UNSIGNED NOT NULL,
  `by` BIGINT UNSIGNED NOT NULL,
  worker_key VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  phase ENUM('running','healthy','degraded','failed') NOT NULL,
  started_ms BIGINT UNSIGNED NOT NULL,
  heartbeat_ms BIGINT UNSIGNED NOT NULL,
  finished_ms BIGINT UNSIGNED DEFAULT NULL,
  pair_count TINYINT UNSIGNED NOT NULL,
  failed_count TINYINT UNSIGNED NOT NULL,
  PRIMARY KEY(id), UNIQUE KEY uq_worker_status (user,worker_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
