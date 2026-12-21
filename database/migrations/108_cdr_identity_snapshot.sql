-- Keep customer, SIP user, provider, and trunk names on each CDR
-- so deleting those records does not blank historical call rows.

SET @db := DATABASE();

SET @sql := (
    SELECT IF(
        (SELECT COUNT(*) FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'cdrs' AND COLUMN_NAME = 'customer_name') = 0,
        'ALTER TABLE cdrs ADD COLUMN customer_name VARCHAR(120) NULL AFTER customer_id',
        'SELECT 1'
    )
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := (
    SELECT IF(
        (SELECT COUNT(*) FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'cdrs' AND COLUMN_NAME = 'sip_username') = 0,
        'ALTER TABLE cdrs ADD COLUMN sip_username VARCHAR(64) NULL AFTER sip_account_id',
        'SELECT 1'
    )
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := (
    SELECT IF(
        (SELECT COUNT(*) FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'cdrs' AND COLUMN_NAME = 'carrier_name') = 0,
        'ALTER TABLE cdrs ADD COLUMN carrier_name VARCHAR(120) NULL AFTER carrier_id',
        'SELECT 1'
    )
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := (
    SELECT IF(
        (SELECT COUNT(*) FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'cdrs' AND COLUMN_NAME = 'trunk_name') = 0,
        'ALTER TABLE cdrs ADD COLUMN trunk_name VARCHAR(120) NULL AFTER carrier_trunk_id',
        'SELECT 1'
    )
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
