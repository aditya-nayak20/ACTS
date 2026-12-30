CREATE TABLE app_paper_drawdown_optin (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user BIGINT UNSIGNED NOT NULL,
  status TINYINT UNSIGNED NOT NULL,
  created DATETIME NOT NULL,
  created_at BIGINT UNSIGNED NOT NULL,
  modified DATETIME NOT NULL,
  modified_at BIGINT UNSIGNED NOT NULL,
  `by` BIGINT UNSIGNED NOT NULL,
  quote ENUM('INR','USDT') NOT NULL,
  bootstrap_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  checkpoint_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  verified_samples BIGINT UNSIGNED NOT NULL,
  cap_bps SMALLINT UNSIGNED NOT NULL,
  optin_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  PRIMARY KEY(id), UNIQUE KEY uq_paper_drawdown_optin(user,quote),
  CHECK (user>0 AND status=1 AND `by`=user AND modified_at=created_at AND verified_samples>0 AND cap_bps BETWEEN 1 AND 1000)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
