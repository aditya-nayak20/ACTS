ALTER TABLE app_demo_exchange_order
  ADD COLUMN creation_scope_body TEXT CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  ADD COLUMN creation_scope_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  ADD CONSTRAINT ck_demo_order_creation_scope CHECK(
    (creation_scope_body IS NULL AND creation_scope_sha256 IS NULL)
    OR (creation_scope_body IS NOT NULL AND creation_scope_sha256 IS NOT NULL)
  );
