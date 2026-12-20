ALTER TABLE app_priced_fill
  ADD COLUMN auto_plan_id BIGINT UNSIGNED DEFAULT NULL,
  ADD KEY ix_auto_paper_fill (user,auto_plan_id);
