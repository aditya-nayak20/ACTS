ALTER TABLE app_priced_order
  ADD COLUMN ttl_minutes TINYINT UNSIGNED NOT NULL DEFAULT 60,
  ADD COLUMN expired_ms BIGINT UNSIGNED DEFAULT NULL,
  ADD KEY ix_priced_order_due (status,created_at),
  ADD CONSTRAINT ck_priced_order_ttl CHECK (ttl_minutes IN (15,60,240));
