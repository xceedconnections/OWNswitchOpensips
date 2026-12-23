-- Per-group View / Add / Edit / Delete for every Access page.

CREATE TABLE IF NOT EXISTS feature_permissions (
    feature_key VARCHAR(96) NOT NULL,
    audience    VARCHAR(16) NOT NULL,
    can_view    TINYINT(1) NOT NULL DEFAULT 0,
    can_add     TINYINT(1) NOT NULL DEFAULT 0,
    can_edit    TINYINT(1) NOT NULL DEFAULT 0,
    can_delete  TINYINT(1) NOT NULL DEFAULT 0,
    updated_by  BIGINT UNSIGNED NULL,
    updated_at  DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    PRIMARY KEY (feature_key, audience),
    KEY ix_feature_perm_audience (audience, can_view)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
