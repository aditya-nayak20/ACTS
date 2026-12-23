ALTER TABLE app_paper_risk_rule
  ADD COLUMN account_weekly_loss_minor INT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN account_monthly_loss_minor INT UNSIGNED NOT NULL DEFAULT 0;
