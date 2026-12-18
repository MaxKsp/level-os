-- levelos:migration
-- Claim duravel para impedir que consumidores concorrentes enviem a mesma pendencia.
SET @has_claim_status := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'email_delivery_outbox' AND COLUMN_NAME = 'status');
SET @sql := IF(@has_claim_status = 0,
  'ALTER TABLE email_delivery_outbox ADD COLUMN status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT ''pending'' AFTER expires_at',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_claim_token := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'email_delivery_outbox' AND COLUMN_NAME = 'claim_token');
SET @sql := IF(@has_claim_token = 0,
  'ALTER TABLE email_delivery_outbox ADD COLUMN claim_token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER status',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_claim_expiry := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'email_delivery_outbox' AND COLUMN_NAME = 'claim_expires_at');
SET @sql := IF(@has_claim_expiry = 0,
  'ALTER TABLE email_delivery_outbox ADD COLUMN claim_expires_at BIGINT UNSIGNED NULL AFTER claim_token',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_claim_index := (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'email_delivery_outbox' AND INDEX_NAME = 'idx_email_delivery_claim');
SET @sql := IF(@has_claim_index = 0,
  'ALTER TABLE email_delivery_outbox ADD INDEX idx_email_delivery_claim (status, claim_expires_at, id)',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
