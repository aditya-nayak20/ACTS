CREATE TABLE app_paper_cycle_run (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user BIGINT UNSIGNED NOT NULL,
  status TINYINT UNSIGNED NOT NULL,
  created DATETIME NOT NULL,
  created_at BIGINT UNSIGNED NOT NULL,
  modified DATETIME NOT NULL,
  modified_at BIGINT UNSIGNED NOT NULL,
  `by` BIGINT UNSIGNED NOT NULL,
  mode ENUM('sync','paper') NOT NULL,
  outcome VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  PRIMARY KEY(id), KEY ix_cycle_recovery (user,status,id),
  CHECK (status IN (0,3,4,6))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
