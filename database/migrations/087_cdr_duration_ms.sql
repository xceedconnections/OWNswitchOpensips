-- Millisecond talk from OpenSIPS ACC (ms_duration). Billing uses ceil(ms/1000) as connected seconds.
ALTER TABLE cdrs
  ADD COLUMN duration_ms INT UNSIGNED NULL DEFAULT NULL AFTER duration_actual,
  ADD COLUMN duration_carrier_ms INT UNSIGNED NULL DEFAULT NULL AFTER duration_ms;
