-- levelos:migration
-- Preserve the bank transaction identity and enforce account-scoped idempotency.
SET @has_transactions_fitid := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'transactions' AND COLUMN_NAME = 'fitid');
SET @sql := IF(@has_transactions_fitid = 0,
  'ALTER TABLE transactions ADD COLUMN fitid VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL AFTER account_id',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_transactions_fitid_index := (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'transactions' AND INDEX_NAME = 'uq_transactions_user_account_fitid');
SET @sql := IF(@has_transactions_fitid_index = 0,
  'ALTER TABLE transactions ADD UNIQUE INDEX uq_transactions_user_account_fitid (user_id, account_id, fitid)',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
