-- Rollback manual da migration 2026-12-17-email-delivery-outbox-claim.sql.
-- Remova somente quando os consumidores estiverem parados; claims ativos serao descartados.
ALTER TABLE email_delivery_outbox
  DROP INDEX idx_email_delivery_claim,
  DROP COLUMN claim_expires_at,
  DROP COLUMN claim_token,
  DROP COLUMN status;
DELETE FROM schema_migrations WHERE migration = '2026-12-17-email-delivery-outbox-claim.sql';
