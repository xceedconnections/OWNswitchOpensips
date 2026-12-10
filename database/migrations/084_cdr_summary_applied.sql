-- Idempotent ledger: each CDR is applied to report summaries at most once.
-- Survives CDR delete; cleared only by Settings → System Tools → Wipe Reports.

CREATE TABLE IF NOT EXISTS cdr_summary_applied (
    cdr_id       BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    day          DATE NOT NULL,
    applied_at   DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    KEY ix_csa_day (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
