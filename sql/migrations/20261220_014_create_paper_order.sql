CREATE TABLE app_paper_order (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user BIGINT UNSIGNED NOT NULL,
  status TINYINT UNSIGNED NOT NULL,
  created DATETIME NOT NULL,
  created_at BIGINT UNSIGNED NOT NULL,
  modified DATETIME NOT NULL,
  modified_at BIGINT UNSIGNED NOT NULL,
  `by` BIGINT UNSIGNED NOT NULL,
  strategy_id BIGINT UNSIGNED NOT NULL,
  request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  side VARCHAR(4) NOT NULL,
  units SMALLINT UNSIGNED NOT NULL,
  price_minor INT UNSIGNED NOT NULL,
  fee_minor INT UNSIGNED NOT NULL,
  PRIMARY KEY(id),
  UNIQUE KEY uq_paper_order_request (user,request_key),
  KEY ix_paper_orders_user (user,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
