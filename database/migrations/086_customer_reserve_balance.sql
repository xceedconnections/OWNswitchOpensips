-- Per-user reserve balance: funds that must remain for new calls to be allowed.
-- New INVITEs require (balance - reserved - reserve_balance + credit_limit) > 0.
-- Running calls are not hung up; CDR settle may drive balance below the reserve (even negative).

SET @db := DATABASE();

SET @sql := (
  SELECT IF(
    EXISTS(
      SELECT 1 FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'customers' AND COLUMN_NAME = 'reserve_balance'
    ),
    'SELECT 1',
    'ALTER TABLE customers ADD COLUMN reserve_balance DECIMAL(18,6) NOT NULL DEFAULT 0 COMMENT ''Min wallet that must remain to place new calls'' AFTER credit_limit'
  )
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
