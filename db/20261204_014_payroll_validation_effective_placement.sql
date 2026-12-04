-- Adena Back Office - effective-dated employee placement + auditable payroll validation.
-- Prerequisites: migrations 011, 012, 013. Safe to re-run (no old payroll updates).
CREATE TABLE IF NOT EXISTS bo_employee_placement_effective (
 person_id BIGINT NOT NULL,
 effective_from_month CHAR(7) NOT NULL,
 assignment_id BIGINT NULL,
 bo_user_id BIGINT NULL,
 selected_by BIGINT NULL,
 selected_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(person_id,effective_from_month),
 KEY idx_effective_month(effective_from_month),
 KEY idx_effective_assignment(assignment_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- Preserve legacy selections as fallback for months predating the first new selection.
INSERT IGNORE INTO bo_employee_placement_effective(person_id,effective_from_month,assignment_id,bo_user_id,selected_by,selected_at)
 SELECT person_id,'1900-01',assignment_id,bo_user_id,selected_by,selected_at
 FROM bo_employee_primary_assignments WHERE assignment_id IS NOT NULL OR bo_user_id IS NOT NULL;

-- Record effective month on each placement change to aid audit.
ALTER TABLE bo_employee_primary_assignment_logs
 ADD COLUMN IF NOT EXISTS effective_from_month CHAR(7) NULL;

CREATE TABLE IF NOT EXISTS bo_payroll_validation_events (
 id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
 run_id BIGINT NOT NULL,
 payroll_month CHAR(7) NOT NULL,
 version_no INT NOT NULL,
 target_type ENUM('employee','unit') NOT NULL,
 target_key VARCHAR(100) NOT NULL,
 snapshot_sha256 CHAR(64) NOT NULL,
 source_label VARCHAR(200) NOT NULL,
 reference_json LONGTEXT NOT NULL,
 actual_json LONGTEXT NOT NULL,
 differences_json LONGTEXT NOT NULL,
 status ENUM('matched','mismatch') NOT NULL,
 max_difference DECIMAL(18,4) NOT NULL DEFAULT 0,
 validated_by BIGINT NOT NULL,
 validated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 KEY idx_validation_run_ver (run_id,version_no,target_type,target_key,id),
 KEY idx_validation_month (payroll_month,validated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS bo_payroll_validation_signoffs (
 id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
 run_id BIGINT NOT NULL,
 payroll_month CHAR(7) NOT NULL,
 version_no INT NOT NULL,
 result ENUM('passed','failed') NOT NULL,
 employee_count INT NOT NULL,
 unit_count INT NOT NULL,
 evidence_json LONGTEXT NOT NULL,
 signed_by BIGINT NOT NULL,
 signed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 KEY idx_payroll_signoff (run_id,version_no,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS bo_payroll_excel_input_imports (
 id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
 payroll_month CHAR(7) NOT NULL,
 source_label VARCHAR(200) NOT NULL,
 before_snapshot_json LONGTEXT NOT NULL,
 after_snapshot_json LONGTEXT NOT NULL,
 imported_by BIGINT NOT NULL,
 imported_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 KEY idx_bo_excel_input_import_month(payroll_month,imported_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO bo_schema_migrations(migration,applied_at)
 VALUES('20261204_payroll_validation_effective_placement',NOW());
