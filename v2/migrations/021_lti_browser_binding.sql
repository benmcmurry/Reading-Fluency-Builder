-- Bind each OIDC response to the browser that initiated the Canvas launch.
-- 020_lti.sql has already been applied in local development, so this is a
-- separate additive migration for the Platform Storage and cookie proofs.
ALTER TABLE fbv2_lti_states
  ADD COLUMN platform_binding_hash CHAR(64) DEFAULT NULL,
  ADD COLUMN cookie_binding_hash CHAR(64) DEFAULT NULL,
  ADD COLUMN storage_target VARCHAR(100) DEFAULT NULL;
