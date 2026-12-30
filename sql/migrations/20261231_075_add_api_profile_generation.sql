ALTER TABLE app_api_profile
  ADD COLUMN profile_revision BIGINT UNSIGNED NOT NULL DEFAULT 1,
  ADD CONSTRAINT ck_api_profile_revision CHECK(profile_revision>0);
