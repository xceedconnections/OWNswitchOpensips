-- 089: Rounding Method on SIP users + trunks (exact | roundup). Tariff rates unchanged.
SET @db := DATABASE();

SET @sql := IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'sip_accounts' AND COLUMN_NAME = 'rounding_method') = 0,
  "ALTER TABLE sip_accounts ADD COLUMN rounding_method VARCHAR(16) NOT NULL DEFAULT 'exact' AFTER rate_cap_type",
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'carrier_trunks' AND COLUMN_NAME = 'rounding_method') = 0,
  "ALTER TABLE carrier_trunks ADD COLUMN rounding_method VARCHAR(16) NOT NULL DEFAULT 'exact' AFTER rate_cap_type",
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
