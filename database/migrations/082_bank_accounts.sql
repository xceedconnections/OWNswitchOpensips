-- 082: Manual bank transfer accounts (Settings → Payments → Bank) + payments.bank_account_id.

CREATE TABLE IF NOT EXISTS bank_accounts (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    account_type    VARCHAR(16) NOT NULL,                 -- international | local
    title           VARCHAR(120) NOT NULL,
    account_number  VARCHAR(64) NULL,
    iban            VARCHAR(64) NULL,
    bank_name       VARCHAR(120) NOT NULL,
    enabled         TINYINT(1) NOT NULL DEFAULT 1,
    sort_order      INT NOT NULL DEFAULT 0,
    created_at      DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    updated_at      DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    KEY ix_bank_enabled (enabled, sort_order, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Link staff/customer payment rows to the bank account used for a transfer.
SET @db := DATABASE();
SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'payments' AND COLUMN_NAME = 'bank_account_id'
);
SET @sql := IF(
  @col_exists = 0,
  'ALTER TABLE payments ADD COLUMN bank_account_id BIGINT UNSIGNED NULL AFTER reference, ADD KEY ix_payment_bank (bank_account_id)',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk_exists := (
  SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'payments' AND CONSTRAINT_NAME = 'fk_payment_bank_account'
);
SET @sql := IF(
  @fk_exists = 0,
  'ALTER TABLE payments ADD CONSTRAINT fk_payment_bank_account FOREIGN KEY (bank_account_id) REFERENCES bank_accounts (id) ON DELETE SET NULL',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

INSERT IGNORE INTO system_settings (setting_key, setting_value) VALUES
 ('bank_transfer_enabled', '0');
