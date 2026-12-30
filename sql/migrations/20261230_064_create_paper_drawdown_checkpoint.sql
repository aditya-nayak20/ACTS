CREATE TABLE app_paper_drawdown_checkpoint (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user BIGINT UNSIGNED NOT NULL,
  status TINYINT UNSIGNED NOT NULL,
  created DATETIME NOT NULL,
  created_at BIGINT UNSIGNED NOT NULL,
  modified DATETIME NOT NULL,
  modified_at BIGINT UNSIGNED NOT NULL,
  `by` BIGINT UNSIGNED NOT NULL,
  quote ENUM('INR','USDT') NOT NULL,
  verified_samples BIGINT UNSIGNED NOT NULL,
  last_bucket_ms BIGINT UNSIGNED NOT NULL,
  peak_gain_minor BIGINT UNSIGNED NOT NULL,
  bootstrap_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  proof_chain_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  previous_checkpoint_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  checkpoint_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  PRIMARY KEY(id), UNIQUE KEY uq_paper_checkpoint_count(user,quote,verified_samples),
  UNIQUE KEY uq_paper_checkpoint_bucket(user,quote,last_bucket_ms),
  CHECK (user>0 AND status=1 AND `by`=user AND modified_at=created_at AND verified_samples>0
    AND last_bucket_ms>=1000000000000 AND MOD(last_bucket_ms,60000)=0 AND peak_gain_minor<=1000000000000)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
