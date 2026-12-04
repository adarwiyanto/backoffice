-- Adena BO: snapshot and audit trail for monthly payroll (2026-12-04)
-- Idempotent; does not update or finalize old payroll records.
CREATE TABLE IF NOT EXISTS bo_payroll_versions (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  run_id BIGINT NOT NULL,
  payroll_month CHAR(7) NOT NULL,
  version_no INT NOT NULL,
  event_key VARCHAR(40) NOT NULL,
  status VARCHAR(20) NOT NULL,
  header_json LONGTEXT NOT NULL,
  items_json LONGTEXT NOT NULL,
  snapshot_sha256 CHAR(64) NOT NULL,
  reason VARCHAR(500) NULL,
  recorded_by BIGINT NULL,
  recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_bo_payroll_version (run_id, version_no),
  KEY idx_bo_payroll_version_month (payroll_month, recorded_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO bo_schema_migrations(migration,applied_at)
VALUES('20261204_payroll_snapshot_lock',NOW());
