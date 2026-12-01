-- 077: Dial-path / portal indexes for large tariff tables (100k–1M+ rows)

SET @db := DATABASE();

SET @sql := (
  SELECT IF(
    (SELECT COUNT(*) FROM information_schema.STATISTICS
     WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'carrier_tariffs' AND INDEX_NAME = 'ix_ctariff_lookup') = 0,
    'ALTER TABLE carrier_tariffs ADD KEY ix_ctariff_lookup (carrier_id, status, prefix)',
    'SELECT 1'
  )
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql := (
  SELECT IF(
    (SELECT COUNT(*) FROM information_schema.STATISTICS
     WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'rate_plan_tariffs' AND INDEX_NAME = 'ix_rpt_lookup') = 0,
    'ALTER TABLE rate_plan_tariffs ADD KEY ix_rpt_lookup (rate_plan_id, status, plan_prefix_id, prefix)',
    'SELECT 1'
  )
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql := (
  SELECT IF(
    (SELECT COUNT(*) FROM information_schema.STATISTICS
     WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'sip_accounts' AND INDEX_NAME = 'ix_sip_status_cap') = 0,
    'ALTER TABLE sip_accounts ADD KEY ix_sip_status_cap (status, username, rate_cap)',
    'SELECT 1'
  )
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql := (
  SELECT IF(
    (SELECT COUNT(*) FROM information_schema.STATISTICS
     WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'carrier_trunks' AND INDEX_NAME = 'ix_trunk_status_carrier') = 0,
    'ALTER TABLE carrier_trunks ADD KEY ix_trunk_status_carrier (status, carrier_id)',
    'SELECT 1'
  )
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
