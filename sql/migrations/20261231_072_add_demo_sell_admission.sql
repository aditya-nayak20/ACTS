ALTER TABLE app_demo_exchange_order
  ADD COLUMN sell_admission_body MEDIUMTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
  ADD COLUMN sell_admission_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  ADD CONSTRAINT ck_demo_sell_admission CHECK (
    (sell_admission_body IS NULL AND sell_admission_sha256 IS NULL)
    OR (side='sell' AND sell_admission_body IS NOT NULL AND sell_admission_sha256 IS NOT NULL)
  );
