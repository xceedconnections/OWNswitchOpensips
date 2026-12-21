-- DID retention window, purchase expiry, and IP destination labels.

SET @db := DATABASE();

SET @sql := (
    SELECT IF(
        (SELECT COUNT(*) FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'dids' AND COLUMN_NAME = 'retention_days') = 0,
        'ALTER TABLE dids ADD COLUMN retention_days INT NOT NULL DEFAULT 30 AFTER kyc_required',
        'SELECT 1'
    )
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := (
    SELECT IF(
        (SELECT COUNT(*) FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'did_assignments' AND COLUMN_NAME = 'expires_at') = 0,
        'ALTER TABLE did_assignments ADD COLUMN expires_at DATETIME NULL AFTER next_billing_at',
        'SELECT 1'
    )
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

UPDATE did_assignments a
JOIN sip_accounts s ON s.id = a.sip_account_id
SET a.dest_type = 'ip',
    a.destination = s.sip_host
WHERE LOWER(IFNULL(s.connection_mode, '')) = 'ip'
  AND IFNULL(s.sip_host, '') <> ''
  AND s.sip_host <> 'dynamic';

UPDATE did_assignments a
JOIN dids d ON d.id = a.did_id
SET a.expires_at = CASE
        WHEN a.next_billing_at IS NOT NULL THEN TIMESTAMP(a.next_billing_at, TIME(a.assigned_at))
        ELSE DATE_ADD(a.assigned_at, INTERVAL GREATEST(d.retention_days, 1) DAY)
    END
WHERE a.expires_at IS NULL;
