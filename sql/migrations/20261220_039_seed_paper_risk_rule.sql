INSERT INTO app_paper_risk_rule
(user,status,created,created_at,modified,modified_at,`by`,quote,pair_exposure_minor,pair_daily_loss_minor,
 account_exposure_minor,account_daily_loss_minor,stop_loss_bps,take_profit_bps)
VALUES
(0,1,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),0,'INR',500000,10000,750000,15000,200,400),
(0,1,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),0,'USDT',50000,2000,75000,3000,200,400);
