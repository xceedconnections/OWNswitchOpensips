-- DID type, calling/texting capability, and KYC flag for the buy-number shop.

SET @db := DATABASE();

SET @sql := (
    SELECT IF(
        (SELECT COUNT(*) FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'dids' AND COLUMN_NAME = 'number_type') = 0,
        'ALTER TABLE dids ADD COLUMN number_type VARCHAR(16) NOT NULL DEFAULT ''local'' AFTER country_id',
        'SELECT 1'
    )
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := (
    SELECT IF(
        (SELECT COUNT(*) FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'dids' AND COLUMN_NAME = 'capability') = 0,
        'ALTER TABLE dids ADD COLUMN capability VARCHAR(16) NOT NULL DEFAULT ''calls'' AFTER number_type',
        'SELECT 1'
    )
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := (
    SELECT IF(
        (SELECT COUNT(*) FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'dids' AND COLUMN_NAME = 'kyc_required') = 0,
        'ALTER TABLE dids ADD COLUMN kyc_required TINYINT(1) NOT NULL DEFAULT 0 AFTER capability',
        'SELECT 1'
    )
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
