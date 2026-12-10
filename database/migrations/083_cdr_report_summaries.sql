-- Magnus-style frozen CDR report summaries.
-- Rollup writes these from live cdrs; closed days keep totals after CDRs are purged.

CREATE TABLE IF NOT EXISTS cdr_summary_meta (
    k           VARCHAR(64) NOT NULL PRIMARY KEY,
    v           VARCHAR(191) NOT NULL DEFAULT '',
    updated_at  DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cdr_summary_day (
    day              DATE NOT NULL,
    calls            INT UNSIGNED NOT NULL DEFAULT 0,
    answered         INT UNSIGNED NOT NULL DEFAULT 0,
    failed           INT UNSIGNED NOT NULL DEFAULT 0,
    session_time     BIGINT UNSIGNED NOT NULL DEFAULT 0,
    sell             DECIMAL(18,6) NOT NULL DEFAULT 0,
    buy              DECIMAL(18,6) NOT NULL DEFAULT 0,
    profit           DECIMAL(18,6) NOT NULL DEFAULT 0,
    pdd_sum_ms       BIGINT UNSIGNED NOT NULL DEFAULT 0,
    pdd_count        INT UNSIGNED NOT NULL DEFAULT 0,
    pdd_p50_ms       DECIMAL(12,1) NOT NULL DEFAULT 0,
    pdd_p95_ms       DECIMAL(12,1) NOT NULL DEFAULT 0,
    updated_at       DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    PRIMARY KEY (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cdr_summary_day_user (
    day              DATE NOT NULL,
    customer_id      BIGINT UNSIGNED NOT NULL DEFAULT 0,
    reseller_id      BIGINT UNSIGNED NOT NULL DEFAULT 0,
    dim_label        VARCHAR(191) NOT NULL DEFAULT '',
    calls            INT UNSIGNED NOT NULL DEFAULT 0,
    answered         INT UNSIGNED NOT NULL DEFAULT 0,
    failed           INT UNSIGNED NOT NULL DEFAULT 0,
    session_time     BIGINT UNSIGNED NOT NULL DEFAULT 0,
    sell             DECIMAL(18,6) NOT NULL DEFAULT 0,
    buy              DECIMAL(18,6) NOT NULL DEFAULT 0,
    profit           DECIMAL(18,6) NOT NULL DEFAULT 0,
    pdd_sum_ms       BIGINT UNSIGNED NOT NULL DEFAULT 0,
    pdd_count        INT UNSIGNED NOT NULL DEFAULT 0,
    updated_at       DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    PRIMARY KEY (day, customer_id),
    KEY ix_csdu_customer_day (customer_id, day),
    KEY ix_csdu_reseller_day (reseller_id, day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cdr_summary_day_trunk (
    day              DATE NOT NULL,
    trunk_id         BIGINT UNSIGNED NOT NULL DEFAULT 0,
    dim_label        VARCHAR(191) NOT NULL DEFAULT '',
    calls            INT UNSIGNED NOT NULL DEFAULT 0,
    answered         INT UNSIGNED NOT NULL DEFAULT 0,
    failed           INT UNSIGNED NOT NULL DEFAULT 0,
    session_time     BIGINT UNSIGNED NOT NULL DEFAULT 0,
    sell             DECIMAL(18,6) NOT NULL DEFAULT 0,
    buy              DECIMAL(18,6) NOT NULL DEFAULT 0,
    profit           DECIMAL(18,6) NOT NULL DEFAULT 0,
    pdd_sum_ms       BIGINT UNSIGNED NOT NULL DEFAULT 0,
    pdd_count        INT UNSIGNED NOT NULL DEFAULT 0,
    updated_at       DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    PRIMARY KEY (day, trunk_id),
    KEY ix_csdt_trunk_day (trunk_id, day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cdr_summary_day_destination (
    day              DATE NOT NULL,
    customer_id      BIGINT UNSIGNED NOT NULL DEFAULT 0,
    reseller_id      BIGINT UNSIGNED NOT NULL DEFAULT 0,
    dst_key          VARCHAR(32) NOT NULL DEFAULT '',
    dim_label        VARCHAR(191) NOT NULL DEFAULT '',
    calls            INT UNSIGNED NOT NULL DEFAULT 0,
    answered         INT UNSIGNED NOT NULL DEFAULT 0,
    failed           INT UNSIGNED NOT NULL DEFAULT 0,
    session_time     BIGINT UNSIGNED NOT NULL DEFAULT 0,
    sell             DECIMAL(18,6) NOT NULL DEFAULT 0,
    buy              DECIMAL(18,6) NOT NULL DEFAULT 0,
    profit           DECIMAL(18,6) NOT NULL DEFAULT 0,
    updated_at       DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    PRIMARY KEY (day, customer_id, dst_key),
    KEY ix_csdd_reseller_day (reseller_id, day),
    KEY ix_csdd_dst_day (dst_key, day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cdr_summary_day_sip (
    day              DATE NOT NULL,
    customer_id      BIGINT UNSIGNED NOT NULL DEFAULT 0,
    reseller_id      BIGINT UNSIGNED NOT NULL DEFAULT 0,
    sip_code         INT NOT NULL DEFAULT 0,
    calls            INT UNSIGNED NOT NULL DEFAULT 0,
    updated_at       DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    PRIMARY KEY (day, customer_id, reseller_id, sip_code),
    KEY ix_csds_day_code (day, sip_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
