-- CDR page / delete / src search: stable date index, src lookup.
-- Drop unused indexes that inflate INSERT cost and confuse the optimizer.

SET @db := DATABASE();

SET @sql := (
  SELECT IF(
    (SELECT COUNT(*) FROM information_schema.STATISTICS
      WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'cdrs' AND INDEX_NAME = 'ix_cdr_setup_id') = 0,
    'ALTER TABLE cdrs ADD INDEX ix_cdr_setup_id (setup_at, id)',
    'SELECT 1'
  )
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := (
  SELECT IF(
    (SELECT COUNT(*) FROM information_schema.STATISTICS
      WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'cdrs' AND INDEX_NAME = 'ix_cdr_src_time') = 0,
    'ALTER TABLE cdrs ADD INDEX ix_cdr_src_time (src, setup_at)',
    'SELECT 1'
  )
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := (
  SELECT IF(
    (SELECT COUNT(*) FROM information_schema.STATISTICS
      WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'cdrs' AND INDEX_NAME = 'ix_cdr_plan_prefix') > 0,
    'ALTER TABLE cdrs DROP INDEX ix_cdr_plan_prefix',
    'SELECT 1'
  )
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := (
  SELECT IF(
    (SELECT COUNT(*) FROM information_schema.STATISTICS
      WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'cdrs' AND INDEX_NAME = 'ix_cdr_recording_status') > 0,
    'ALTER TABLE cdrs DROP INDEX ix_cdr_recording_status',
    'SELECT 1'
  )
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;
