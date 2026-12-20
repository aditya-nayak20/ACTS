ALTER TABLE app_strategy
  ADD COLUMN auto_paper_allowed TINYINT UNSIGNED NOT NULL DEFAULT 0,
  ADD CONSTRAINT ck_strategy_auto_paper CHECK (auto_paper_allowed IN (0,1));
