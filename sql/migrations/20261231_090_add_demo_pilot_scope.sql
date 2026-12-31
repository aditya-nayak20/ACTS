ALTER TABLE app_demo_pilot_run
  ADD COLUMN scope_body TEXT CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  ADD COLUMN scope_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  ADD COLUMN scope_state ENUM('UNATTESTED','MATCHED','CHANGED') NOT NULL DEFAULT 'UNATTESTED',
  ADD CONSTRAINT ck_demo_pilot_scope CHECK(
    (scope_body IS NULL AND scope_sha256 IS NULL AND scope_state='UNATTESTED')
    OR (scope_body IS NOT NULL AND scope_sha256 IS NOT NULL)
  );
