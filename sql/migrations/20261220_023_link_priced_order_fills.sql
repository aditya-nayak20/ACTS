ALTER TABLE app_priced_fill
  ADD COLUMN priced_order_id BIGINT UNSIGNED DEFAULT NULL,
  ADD KEY ix_priced_order_fill (user,priced_order_id);
