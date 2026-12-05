-- Additive only. No legacy payroll or KPI records are modified.
CREATE TABLE IF NOT EXISTS bo_pf_monthly_draft (
 payroll_month CHAR(7) NOT NULL,
 unit_key VARCHAR(24) NOT NULL,
 payload LONGTEXT NOT NULL,
 version INT NOT NULL DEFAULT 0,
 updated_by INT NOT NULL,
 updated_at DATETIME NOT NULL,
 PRIMARY KEY(payroll_month,unit_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
