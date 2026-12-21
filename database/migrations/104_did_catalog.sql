-- DID country catalog, provider buy prices, and customer purchase fields.

CREATE TABLE IF NOT EXISTS did_countries (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name        VARCHAR(80) NOT NULL,
    name_key    VARCHAR(80) NOT NULL,
    dial_code   VARCHAR(8) NULL,
    created_at  DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    updated_at  DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    UNIQUE KEY uq_did_country_key (name_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @db := DATABASE();

SET @sql := (
    SELECT IF(
        (SELECT COUNT(*) FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'dids' AND COLUMN_NAME = 'country_id') = 0,
        'ALTER TABLE dids ADD COLUMN country_id BIGINT UNSIGNED NULL AFTER country',
        'SELECT 1'
    )
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := (
    SELECT IF(
        (SELECT COUNT(*) FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'dids' AND COLUMN_NAME = 'buy_setup') = 0,
        'ALTER TABLE dids ADD COLUMN buy_setup DECIMAL(18,6) NOT NULL DEFAULT 0 AFTER per_minute',
        'SELECT 1'
    )
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := (
    SELECT IF(
        (SELECT COUNT(*) FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'dids' AND COLUMN_NAME = 'buy_monthly') = 0,
        'ALTER TABLE dids ADD COLUMN buy_monthly DECIMAL(18,6) NOT NULL DEFAULT 0 AFTER buy_setup',
        'SELECT 1'
    )
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := (
    SELECT IF(
        (SELECT COUNT(*) FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'dids' AND COLUMN_NAME = 'buy_per_minute') = 0,
        'ALTER TABLE dids ADD COLUMN buy_per_minute DECIMAL(18,8) NOT NULL DEFAULT 0 AFTER buy_monthly',
        'SELECT 1'
    )
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

INSERT INTO did_countries (name, name_key)
SELECT TRIM(country), LOWER(TRIM(country))
FROM dids
WHERE country IS NOT NULL AND TRIM(country) <> ''
GROUP BY LOWER(TRIM(country)), TRIM(country)
ON DUPLICATE KEY UPDATE name = did_countries.name;

UPDATE dids d
JOIN did_countries c ON c.name_key = LOWER(TRIM(d.country))
SET d.country_id = c.id,
    d.country = c.name
WHERE d.country IS NOT NULL AND TRIM(d.country) <> '';
