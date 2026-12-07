-- Tokens for Ownswitch Windows Softphone / Desktop API
CREATE TABLE IF NOT EXISTS desktop_api_tokens (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id       BIGINT UNSIGNED NOT NULL,
    token_hash    CHAR(64) NOT NULL,
    domain        VARCHAR(190) NOT NULL DEFAULT '',
    label         VARCHAR(64) NULL,
    expires_at    DATETIME(3) NOT NULL,
    last_used_at  DATETIME(3) NULL,
    created_at    DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    UNIQUE KEY uq_desktop_token_hash (token_hash),
    KEY idx_desktop_token_user (user_id),
    KEY idx_desktop_token_expires (expires_at),
    CONSTRAINT fk_desktop_token_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
