-- Hourly call summary for the last 2 hours. Filled by the report cron, not on CDR ingest.

CREATE TABLE IF NOT EXISTS cdr_summary_hour (
    hour_start       DATETIME NOT NULL,
    customer_id      BIGINT UNSIGNED NOT NULL DEFAULT 0,
    reseller_id      BIGINT UNSIGNED NOT NULL DEFAULT 0,
    calls            INT UNSIGNED NOT NULL DEFAULT 0,
    answered         INT UNSIGNED NOT NULL DEFAULT 0,
    failed           INT UNSIGNED NOT NULL DEFAULT 0,
    session_time     BIGINT UNSIGNED NOT NULL DEFAULT 0,
    sell             DECIMAL(18,6) NOT NULL DEFAULT 0,
    buy              DECIMAL(18,6) NOT NULL DEFAULT 0,
    profit           DECIMAL(18,6) NOT NULL DEFAULT 0,
    updated_at       DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    PRIMARY KEY (hour_start, customer_id),
    KEY ix_csh_reseller_hour (reseller_id, hour_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
