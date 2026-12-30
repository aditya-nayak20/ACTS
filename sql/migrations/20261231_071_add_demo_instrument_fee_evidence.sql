ALTER TABLE app_demo_instrument_evidence
  ADD COLUMN fee_observed_ms BIGINT UNSIGNED NULL,
  ADD COLUMN fee_response_body MEDIUMTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
  ADD COLUMN verified_free_quote_units VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NULL,
  ADD CONSTRAINT ck_demo_instrument_fee CHECK (
    (fee_observed_ms IS NULL AND fee_response_body IS NULL AND verified_free_quote_units IS NULL)
    OR (fee_observed_ms IS NOT NULL AND fee_observed_ms>0 AND fee_response_body IS NOT NULL AND verified_free_quote_units IS NOT NULL
        AND band_observed_ms IS NOT NULL AND band_response_body IS NOT NULL)
  );
