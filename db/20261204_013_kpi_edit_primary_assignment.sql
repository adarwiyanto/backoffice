-- Adena Back Office | 2026-12-04 | KPI edit + resolusi duplikasi email cabang
-- Jalankan setelah 20261204_012_payroll_excel_special_products.sql.
-- Tidak mengubah tabel sumber pegawai, KPI, payroll atau angka historis.
CREATE TABLE IF NOT EXISTS bo_employee_primary_assignments (
 person_id BIGINT NOT NULL PRIMARY KEY,
 assignment_id BIGINT NULL,
 bo_user_id BIGINT NULL,
 selected_by BIGINT NULL,
 selected_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
 KEY idx_bo_primary_assignment (assignment_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bo_employee_primary_assignment_logs (
 id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
 person_id BIGINT NOT NULL,
 previous_assignment_id BIGINT NULL,
 previous_bo_user_id BIGINT NULL,
 new_assignment_id BIGINT NULL,
 new_bo_user_id BIGINT NULL,
 changed_by BIGINT NOT NULL,
 changed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 KEY idx_bo_primary_logs (person_id,changed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bo_kpi_revision_logs (
 id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
 assessment_id BIGINT NOT NULL,
 action_key VARCHAR(40) NOT NULL,
 reason VARCHAR(500) NULL,
 snapshot_json LONGTEXT NOT NULL,
 changed_by BIGINT NOT NULL,
 changed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 KEY idx_bo_kpi_revision (assessment_id,changed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO bo_schema_migrations(migration,applied_at)
VALUES ('20261204_kpi_edit_primary_assignment',NOW());
