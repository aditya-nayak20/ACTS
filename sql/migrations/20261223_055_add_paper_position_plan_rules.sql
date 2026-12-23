ALTER TABLE app_paper_risk_rule
  ADD COLUMN trade_risk_budget_minor INT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN min_reward_risk_hundredths INT UNSIGNED NOT NULL DEFAULT 0;
