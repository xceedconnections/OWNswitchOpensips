-- Intra/Inter dual rates + additional billed seconds on customer & provider tariffs.
-- Intra = first initial_increment seconds; Inter = remaining billable seconds.
-- additional_time pads actual duration before I/S rounding (e.g. +1s: 5→6, 11→12).

SET @db := DATABASE();

-- rate_plan_tariffs.rate_inter
SET @sql := (
  SELECT IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'rate_plan_tariffs' AND COLUMN_NAME = 'rate_inter') = 0,
    'ALTER TABLE rate_plan_tariffs ADD COLUMN rate_inter DECIMAL(18,8) NULL AFTER rate',
    'SELECT 1'
  )
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- rate_plan_tariffs.additional_time
SET @sql := (
  SELECT IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'rate_plan_tariffs' AND COLUMN_NAME = 'additional_time') = 0,
    'ALTER TABLE rate_plan_tariffs ADD COLUMN additional_time SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER subsequent_increment',
    'SELECT 1'
  )
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- carrier_tariffs.rate_inter
SET @sql := (
  SELECT IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'carrier_tariffs' AND COLUMN_NAME = 'rate_inter') = 0,
    'ALTER TABLE carrier_tariffs ADD COLUMN rate_inter DECIMAL(18,8) NULL AFTER rate',
    'SELECT 1'
  )
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- carrier_tariffs.additional_time
SET @sql := (
  SELECT IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'carrier_tariffs' AND COLUMN_NAME = 'additional_time') = 0,
    'ALTER TABLE carrier_tariffs ADD COLUMN additional_time SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER subsequent_increment',
    'SELECT 1'
  )
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- CDR snapshots for Intra/Inter + pad used at rating time
SET @sql := (
  SELECT IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'cdrs' AND COLUMN_NAME = 'customer_rate_inter') = 0,
    'ALTER TABLE cdrs ADD COLUMN customer_rate_inter DECIMAL(18,8) NULL AFTER customer_rate, ADD COLUMN carrier_rate_inter DECIMAL(18,8) NULL AFTER carrier_rate, ADD COLUMN customer_additional_time SMALLINT UNSIGNED NULL AFTER customer_subsequent, ADD COLUMN carrier_additional_time SMALLINT UNSIGNED NULL AFTER carrier_subsequent',
    'SELECT 1'
  )
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Backfill: Inter defaults to Intra when unset
UPDATE rate_plan_tariffs SET rate_inter = rate WHERE rate_inter IS NULL;
UPDATE carrier_tariffs SET rate_inter = rate WHERE rate_inter IS NULL;
