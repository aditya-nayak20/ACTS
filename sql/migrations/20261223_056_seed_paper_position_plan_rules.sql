UPDATE app_paper_risk_rule
SET trade_risk_budget_minor=pair_daily_loss_minor,
    min_reward_risk_hundredths=100
WHERE trade_risk_budget_minor=0 AND min_reward_risk_hundredths=0;
