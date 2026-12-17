-- Rollback manual da migration 2026-12-17-finance-ofx-fitid.sql.
-- FITIDs persistidos serão removidos; exporte-os antes se precisar preservar o vínculo.
ALTER TABLE transactions
  DROP INDEX uq_transactions_user_account_fitid,
  DROP COLUMN fitid;
DELETE FROM schema_migrations WHERE migration = '2026-12-17-finance-ofx-fitid.sql';
