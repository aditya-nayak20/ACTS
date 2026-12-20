ALTER TABLE app_auto_paper_plan
  ADD COLUMN exit_enabled TINYINT UNSIGNED NOT NULL DEFAULT 0,
  ADD CONSTRAINT ck_auto_paper_exit_enabled CHECK (exit_enabled IN (0,1));
