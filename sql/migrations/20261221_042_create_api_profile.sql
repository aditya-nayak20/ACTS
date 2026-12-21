CREATE TABLE app_api_profile (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user BIGINT UNSIGNED NOT NULL,
  status TINYINT UNSIGNED NOT NULL,
  created DATETIME NOT NULL,
  created_at BIGINT UNSIGNED NOT NULL,
  modified DATETIME NOT NULL,
  modified_at BIGINT UNSIGNED NOT NULL,
  `by` BIGINT UNSIGNED NOT NULL,
  provider ENUM('openrouter','coindcx') NOT NULL,
  encrypted_credentials VARBINARY(4096) NOT NULL,
  PRIMARY KEY(id), UNIQUE KEY uq_api_provider(user,provider),
  CHECK (user=0 AND status IN (0,1,100))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
