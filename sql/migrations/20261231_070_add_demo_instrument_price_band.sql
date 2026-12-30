ALTER TABLE app_demo_instrument_evidence
  ADD COLUMN band_observed_ms BIGINT UNSIGNED NULL,
  ADD COLUMN band_response_body MEDIUMTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
  ADD CONSTRAINT ck_demo_instrument_band CHECK (
    (band_observed_ms IS NULL AND band_response_body IS NULL)
    OR (band_observed_ms IS NOT NULL AND band_observed_ms>0 AND band_response_body IS NOT NULL)
  );
