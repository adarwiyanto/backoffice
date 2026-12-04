-- Adena BO: monthly special-product commissions and Excel Nov 2026 formula support.
-- MariaDB 11+, idempotent; preserves every existing run, item, version and status.
-- IMPORTANT: install 20261204_011 snapshot lock first.
CREATE TABLE IF NOT EXISTS bo_payroll_product_rules (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 unit_type VARCHAR(30) NOT NULL DEFAULT 'store',
 system_key VARCHAR(80) NOT NULL,
 product_name VARCHAR(160) NOT NULL,
 mode ENUM('special','exclude') NOT NULL DEFAULT 'special',
 incentive_percentage DECIMAL(8,4) NOT NULL DEFAULT 0,
 is_active TINYINT(1) NOT NULL DEFAULT 1,
 created_by BIGINT NULL,
 updated_by BIGINT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
 UNIQUE KEY uq_product_unit_name (unit_type,system_key,product_name),
 KEY idx_product_unit (unit_type,system_key,is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bo_payroll_product_period (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 payroll_month CHAR(7) NOT NULL,
 rule_id BIGINT UNSIGNED NOT NULL,
 unit_type VARCHAR(30) NOT NULL,
 system_key VARCHAR(80) NOT NULL,
 product_name VARCHAR(160) NOT NULL,
 mode ENUM('special','exclude') NOT NULL DEFAULT 'special',
 incentive_percentage DECIMAL(8,4) NOT NULL DEFAULT 0,
 excluded_revenue DECIMAL(18,2) NOT NULL DEFAULT 0,
 special_revenue DECIMAL(18,2) NOT NULL DEFAULT 0,
 is_active TINYINT(1) NOT NULL DEFAULT 1,
 updated_by BIGINT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
 UNIQUE KEY uq_product_month_rule (payroll_month,rule_id),
 KEY idx_product_month_unit (payroll_month,unit_type,system_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE bo_payroll_unit_period_settings
 ADD COLUMN IF NOT EXISTS product_deduction_mode ENUM('manual','products') NOT NULL DEFAULT 'manual' AFTER non_salary_revenue_deduction;
ALTER TABLE bo_payroll_employee_period_settings
 ADD COLUMN IF NOT EXISTS incentive_payout_pct DECIMAL(6,2) NOT NULL DEFAULT 100.00 AFTER late_early_notes,
 ADD COLUMN IF NOT EXISTS store_kpi_override DECIMAL(12,2) NULL AFTER incentive_payout_pct;

-- Existing sales integration key 'adena' = Adena Belitung. Other stores may
-- add their own rules via Keuangan > Penggajian > Insentif Produk Khusus.
-- Inserts rules only, NOT monthly revenue figures, and never updates old months.
INSERT IGNORE INTO bo_payroll_product_rules
(unit_type,system_key,product_name,mode,incentive_percentage,is_active,created_at)
SELECT 'store',system_key,'Sepiak','special',5,1,NOW()
FROM bo_payroll_unit_settings WHERE unit_type='store' AND (system_key='adena' OR LOWER(unit_name) LIKE '%belitung%');
INSERT IGNORE INTO bo_payroll_product_rules
(unit_type,system_key,product_name,mode,incentive_percentage,is_active,created_at)
SELECT 'store',system_key,'Jajanan','special',1,1,NOW()
FROM bo_payroll_unit_settings WHERE unit_type='store' AND (system_key='adena' OR LOWER(unit_name) LIKE '%belitung%');
INSERT IGNORE INTO bo_payroll_product_rules
(unit_type,system_key,product_name,mode,incentive_percentage,is_active,created_at)
SELECT 'store',system_key,'Kemasan','exclude',0,1,NOW()
FROM bo_payroll_unit_settings WHERE unit_type='store' AND (system_key='adena' OR LOWER(unit_name) LIKE '%belitung%');

INSERT IGNORE INTO bo_schema_migrations(migration,applied_at)
VALUES('20261204_payroll_excel_special_products',NOW());
