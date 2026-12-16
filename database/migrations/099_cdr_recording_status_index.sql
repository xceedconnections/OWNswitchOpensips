-- Speed up RecordingService::syncPending (was full-scanning cdrs every worker tick → MySQL CPU spikes).
SET @db := DATABASE();
SET @have := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'cdrs' AND INDEX_NAME = 'ix_cdr_recording_status'
);
SET @sql := IF(
  @have = 0,
  'ALTER TABLE cdrs ADD INDEX ix_cdr_recording_status (recording_status, id)',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
