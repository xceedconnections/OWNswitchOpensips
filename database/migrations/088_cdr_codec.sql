-- Negotiated audio codec captured from SDP / ACC (SIP trace + CDR detail).
SET @db := DATABASE();
SET @sql := IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'cdrs' AND COLUMN_NAME = 'codec') = 0,
  'ALTER TABLE cdrs ADD COLUMN codec VARCHAR(64) NULL AFTER media_policy_actual',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
