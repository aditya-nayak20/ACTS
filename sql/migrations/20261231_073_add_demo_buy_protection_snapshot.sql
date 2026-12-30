ALTER TABLE app_demo_exchange_order
  ADD COLUMN protection_rule_body MEDIUMTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
  ADD COLUMN protection_rule_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  ADD CONSTRAINT ck_demo_buy_protection CHECK (
    (protection_rule_body IS NULL AND protection_rule_sha256 IS NULL)
    OR (side='buy' AND protection_rule_body IS NOT NULL AND protection_rule_sha256 IS NOT NULL)
  );
