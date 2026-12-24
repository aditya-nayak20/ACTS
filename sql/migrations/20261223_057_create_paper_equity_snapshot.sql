CREATE TABLE app_paper_equity_snapshot (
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
  wallet_set CHAR(64) NOT NULL,
  wallet_count SMALLINT UNSIGNED NOT NULL,
  equity_minor BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY(id),
  UNIQUE KEY uq_paper_equity_bucket(user,quote,bucket_ms),
  CHECK (status=1 AND user>0 AND wallet_count BETWEEN 1 AND 51 AND equity_minor<=1000000000000 AND MOD(bucket_ms,60000)=0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
