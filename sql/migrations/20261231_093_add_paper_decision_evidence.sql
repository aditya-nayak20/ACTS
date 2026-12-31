ALTER TABLE app_auto_paper_event
  ADD COLUMN decision_body TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  ADD COLUMN decision_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  ADD CONSTRAINT ck_auto_decision_evidence CHECK(
    (decision_body IS NULL AND decision_sha256 IS NULL)
    OR (decision_body IS NOT NULL AND decision_sha256 IS NOT NULL)
  );
