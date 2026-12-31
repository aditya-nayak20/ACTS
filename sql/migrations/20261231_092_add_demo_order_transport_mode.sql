ALTER TABLE app_demo_exchange_order
  ADD COLUMN creation_transport_mode ENUM('LOCAL_SANDBOX_GATEWAY','TEST_FIXTURE_ONLY') DEFAULT NULL,
  ADD CONSTRAINT ck_demo_order_transport_mode CHECK(
    creation_transport_mode IS NULL OR
    (creation_scope_body IS NOT NULL AND creation_scope_sha256 IS NOT NULL)
  );
