CREATE TABLE app_paper_equity_evidence (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user BIGINT UNSIGNED NOT NULL,
  status TINYINT UNSIGNED NOT NULL,
  created DATETIME NOT NULL,
  created_at BIGINT UNSIGNED NOT NULL,
  modified DATETIME NOT NULL,
  modified_at BIGINT UNSIGNED NOT NULL,
  `by` BIGINT UNSIGNED NOT NULL,
  quote ENUM('INR','USDT') NOT NULL,
  bucket_ms BIGINT UNSIGNED NOT NULL,
  principal_minor BIGINT UNSIGNED NOT NULL,
  population_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  members_json MEDIUMTEXT CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  evidence_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  PRIMARY KEY(id), UNIQUE KEY uq_paper_equity_evidence(user,quote,bucket_ms),
  CHECK(status=1 AND user>0 AND MOD(bucket_ms,60000)=0 AND principal_minor BETWEEN 1 AND 214748364750
    AND CHAR_LENGTH(members_json) BETWEEN 2 AND 65535)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
