-- Fresh SIP users / trunks: CAP rate type unset (—) until a CAP is configured.
SET @db := DATABASE();

SET @sql := IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'sip_accounts' AND COLUMN_NAME = 'rate_cap_type') = 1,
  "ALTER TABLE sip_accounts MODIFY COLUMN rate_cap_type VARCHAR(8) NOT NULL DEFAULT ''",
  "SELECT 1"
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'carrier_trunks' AND COLUMN_NAME = 'rate_cap_type') = 1,
  "ALTER TABLE carrier_trunks MODIFY COLUMN rate_cap_type VARCHAR(8) NOT NULL DEFAULT ''",
  "SELECT 1"
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

UPDATE sip_accounts
   SET rate_cap_type = ''
 WHERE rate_cap IS NULL OR CAST(rate_cap AS DECIMAL(18,8)) <= 0;

UPDATE carrier_trunks
   SET rate_cap_type = ''
 WHERE rate_cap IS NULL OR CAST(rate_cap AS DECIMAL(18,8)) <= 0;
