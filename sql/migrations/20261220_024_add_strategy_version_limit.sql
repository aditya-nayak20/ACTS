ALTER TABLE app_strategy
  ADD COLUMN version_max_notional DECIMAL(8,2) DEFAULT NULL,
  ADD CONSTRAINT ck_strategy_version_limit CHECK (version_max_notional IS NULL OR version_max_notional>0);
