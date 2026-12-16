-- Tiny queue of CDR ids that still need a WAV/pcap link.
-- Worker/UI only touch this table — never full-scan cdrs for recording_status=pending.
CREATE TABLE IF NOT EXISTS recording_link_queue (
  cdr_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  next_try_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  last_error VARCHAR(190) NULL,
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  KEY ix_rec_link_next (next_try_at, attempts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
