-- Additive; existing drafts and legacy payroll remain unchanged.
CREATE TABLE IF NOT EXISTS bo_pf_employee_salary (
 person_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
 base_salary DECIMAL(15,2) NOT NULL,
 updated_by INT NOT NULL, updated_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS bo_pf_monthly_revision (
 payroll_month CHAR(7) NOT NULL, unit_key VARCHAR(24) NOT NULL,
 version INT NOT NULL, action_key VARCHAR(32) NOT NULL,
 payload LONGTEXT NOT NULL, changed_by INT NOT NULL, changed_at DATETIME NOT NULL,
 PRIMARY KEY(payroll_month,unit_key,version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
