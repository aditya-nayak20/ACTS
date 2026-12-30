ALTER TABLE app_demo_exchange_order
  ADD COLUMN instrument_evidence_id BIGINT UNSIGNED NULL,
  ADD COLUMN instrument_evidence_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  ADD CONSTRAINT ck_demo_order_instrument_evidence CHECK (
    (instrument_evidence_id IS NULL AND instrument_evidence_sha256 IS NULL)
    OR (side='buy' AND instrument_evidence_id IS NOT NULL AND instrument_evidence_id>0 AND instrument_evidence_sha256 IS NOT NULL)
  );
