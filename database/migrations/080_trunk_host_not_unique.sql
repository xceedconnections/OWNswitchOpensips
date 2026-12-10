-- Allow multiple trunks with different names to share the same peer IP.
-- Drop any mistaken UNIQUE index on host (or host+port) if present on carrier_trunks.
-- Portal uniqueness is name-based; OpenSIPS gateways stay unique by gwid.

SET @db := DATABASE();

-- Drop UNIQUE KEY whose only columns are host
SET @idx := (
  SELECT INDEX_NAME
  FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = @db
    AND TABLE_NAME = 'carrier_trunks'
    AND NON_UNIQUE = 0
    AND INDEX_NAME <> 'PRIMARY'
  GROUP BY INDEX_NAME
  HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) = 'host'
  LIMIT 1
);
SET @sql := IF(
  @idx IS NOT NULL,
  CONCAT('ALTER TABLE carrier_trunks DROP INDEX `', @idx, '`'),
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Drop UNIQUE KEY whose only columns are host,port
SET @idx2 := (
  SELECT INDEX_NAME
  FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = @db
    AND TABLE_NAME = 'carrier_trunks'
    AND NON_UNIQUE = 0
    AND INDEX_NAME <> 'PRIMARY'
  GROUP BY INDEX_NAME
  HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) IN ('host,port', 'host,port,transport')
  LIMIT 1
);
SET @sql2 := IF(
  @idx2 IS NOT NULL,
  CONCAT('ALTER TABLE carrier_trunks DROP INDEX `', @idx2, '`'),
  'SELECT 1'
);
PREPARE stmt2 FROM @sql2; EXECUTE stmt2; DEALLOCATE PREPARE stmt2;

-- Non-unique helper index for host lookups (create only if missing)
SET @has_ix := (
  SELECT COUNT(*)
  FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = @db
    AND TABLE_NAME = 'carrier_trunks'
    AND INDEX_NAME = 'ix_trunk_host'
);
SET @sql3 := IF(
  @has_ix = 0,
  'ALTER TABLE carrier_trunks ADD KEY ix_trunk_host (host)',
  'SELECT 1'
);
PREPARE stmt3 FROM @sql3; EXECUTE stmt3; DEALLOCATE PREPARE stmt3;
