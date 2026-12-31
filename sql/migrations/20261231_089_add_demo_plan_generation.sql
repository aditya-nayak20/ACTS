ALTER TABLE app_demo_auto_plan
  ADD COLUMN plan_revision BIGINT UNSIGNED NOT NULL DEFAULT 1,
  ADD CONSTRAINT ck_demo_plan_revision CHECK(plan_revision>0);
