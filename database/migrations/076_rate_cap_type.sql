-- 076: CAP compares Intra or Inter tariff/buy rate (SIP user + trunk)
SET @db := DATABASE();

SET @sql := IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'sip_accounts' AND COLUMN_NAME = 'rate_cap_type') = 0,
  "ALTER TABLE sip_accounts ADD COLUMN rate_cap_type VARCHAR(8) NOT NULL DEFAULT 'intra' AFTER rate_cap",
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'carrier_trunks' AND COLUMN_NAME = 'rate_cap_type') = 0,
  "ALTER TABLE carrier_trunks ADD COLUMN rate_cap_type VARCHAR(8) NOT NULL DEFAULT 'intra' AFTER rate_cap",
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
