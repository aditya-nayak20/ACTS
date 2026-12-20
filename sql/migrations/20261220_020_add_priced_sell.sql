ALTER TABLE app_priced_fill
  ADD COLUMN side ENUM('buy','sell') NOT NULL DEFAULT 'buy',
  ADD COLUMN released_cost_minor BIGINT UNSIGNED NOT NULL DEFAULT 0;
