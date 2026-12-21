ALTER TABLE app_strategy
  ADD COLUMN signal_rule ENUM('reversal','momentum') NOT NULL DEFAULT 'reversal',
  ADD COLUMN signal_min_move_bps SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  ADD CONSTRAINT ck_strategy_signal_move CHECK (signal_min_move_bps<=10000);
