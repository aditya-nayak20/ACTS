CREATE TABLE app_priced_wallet_funding (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user BIGINT UNSIGNED NOT NULL,
  status TINYINT UNSIGNED NOT NULL,
  created DATETIME NOT NULL,
  created_at BIGINT UNSIGNED NOT NULL,
  modified DATETIME NOT NULL,
  modified_at BIGINT UNSIGNED NOT NULL,
  `by` BIGINT UNSIGNED NOT NULL,
  wallet_id BIGINT UNSIGNED NOT NULL,
  pair VARCHAR(48) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  quote ENUM('INR','USDT') NOT NULL,
  opening_minor BIGINT UNSIGNED NOT NULL,
  wallet_created_at BIGINT UNSIGNED NOT NULL,
  receipt_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  PRIMARY KEY(id), UNIQUE KEY uq_priced_funding_wallet(wallet_id),
  UNIQUE KEY uq_priced_funding_owner_pair(user,pair),
  CHECK (status=1 AND user>0 AND wallet_id>0 AND opening_minor BETWEEN 1 AND 4294967295 AND wallet_created_at>0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
