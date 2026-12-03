-- Reversible portal password for admin view on user edit (login still uses password_hash).

SET @db := DATABASE();

SET @sql := (
  SELECT IF(COUNT(*) = 0,
    'ALTER TABLE users ADD COLUMN password_enc TEXT NULL AFTER password_hash',
    'DO 0')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'users' AND COLUMN_NAME = 'password_enc'
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;
