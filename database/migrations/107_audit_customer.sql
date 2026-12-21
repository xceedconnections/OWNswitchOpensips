-- Scope audit rows to a customer so users can read their own trail,
-- including admin actions taken on that account.

SET @db := DATABASE();

SET @sql := (
    SELECT IF(
        (SELECT COUNT(*) FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'audit_logs' AND COLUMN_NAME = 'customer_id') = 0,
        'ALTER TABLE audit_logs ADD COLUMN customer_id BIGINT UNSIGNED NULL AFTER actor_user_id, ADD KEY ix_audit_customer (customer_id, created_at)',
        'SELECT 1'
    )
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

UPDATE audit_logs a
JOIN users u ON u.id = a.actor_user_id
SET a.customer_id = u.customer_id
WHERE a.customer_id IS NULL
  AND u.customer_id IS NOT NULL;
