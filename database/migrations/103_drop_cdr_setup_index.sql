-- ix_cdr_setup (setup_at) duplicates the leading column of ix_cdr_setup_id (setup_at, id).
-- Date lookups and the CDR page use ix_cdr_setup_id. Dropping the duplicate cuts one index write per CDR insert.

SET @db := DATABASE();

SET @sql := (
  SELECT IF(
    (SELECT COUNT(*) FROM information_schema.STATISTICS
      WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'cdrs' AND INDEX_NAME = 'ix_cdr_setup_id') > 0
    AND (SELECT COUNT(*) FROM information_schema.STATISTICS
      WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'cdrs' AND INDEX_NAME = 'ix_cdr_setup') > 0,
    'ALTER TABLE cdrs DROP INDEX ix_cdr_setup',
    'SELECT 1'
  )
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;
