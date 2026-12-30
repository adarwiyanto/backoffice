# Inventaris backoffice

Path: D:\Github\backoffice

HEAD: 2b2e8237d02504e32ffcc22a024acdfb82e80a1b
Branch: main
Upstream lokal: 2b2e8237d02504e32ffcc22a024acdfb82e80a1b

## Status Git

~~~text
## main...origin/main
~~~

## Lima commit terakhir

~~~text
2b2e823 transaksi penjualan adena bangka
57e5b50 revisi perhitungan adenapgk
e5fc1d3 payroll
f730065 patch 02D
6988c95 patch 02C
~~~

## Daftar path tracked

Total 163. Daftar mencatat path, termasuk build atau aset bila dilacak Git.

~~~text
.gitattributes
.htaccess
.user.ini
README.md
README_INSTALL.txt
assets/css/adena-slip.css
assets/css/attendance-v3.css
assets/css/backoffice.css
assets/css/bangka-payroll.css
assets/css/dapur-payroll.css
assets/css/unit-payroll.css
assets/img/adena-icon.png
assets/img/adena-logo.png
assets/img/adena-slip-logo.jpg
assets/img/adena.ico
assets/js/backoffice.js
assets/js/dapur-payroll.js
assets/js/integration-pairing-auto.js
assets/js/numeric-id.js
assets/js/pairing-qr.LICENSE.txt
assets/js/pairing-qr.js
assets/js/slip-review.js
assets/js/unit-payroll.js
attendance_api.php
attendance_owner_test.php
attendance_photo.php
backup_google_callback.php
backup_google_connect.php
config/app.php
config/app.sample.php
core/AdenaPgkSalesReader.php
core/ApiClient.php
core/AttendanceLive.php
core/Auth.php
core/BackupAdapter.php
core/BackupGoogle.php
core/Company.php
core/DashboardReads.php
core/Database.php
core/DistributionSummary.php
core/Helpers.php
core/Migrations.php
core/OperationalSummary.php
core/Payroll.php
core/PayrollValidation.php
core/ProductCatalog.php
core/Sync.php
core/UnitPayrollEngine.php
core/UnitPayrollSource.php
core/UnitPayrollStore.php
core/backup_safe.php
core/payroll/BangkaDraft.php
core/payroll/DapurDraft.php
core/payroll/DapurSource.php
core/payroll/EmployeeSalary.php
core/payroll/KpiExcel.php
core/payroll/MonthlyDraft.php
core/payroll/PayrollCategories.php
core/payroll/PayrollDataSource.php
core/payroll/PayrollRouter.php
core/payroll/PrintSlip.php
core/payroll/SlipPdf.php
core/payroll/SlipTelegram.php
core/payroll/engines/BangkaPayrollEngine.php
core/payroll/engines/BelitungPayrollEngine.php
core/payroll/engines/DapurPayrollEngine.php
core/telegram/Gateway.php
cron_backup.php
db/.htaccess
db/20260711_001_finance_sync_foundation.sql
db/20260712_google_drive_backup.sql
db/20260828_001_payroll_store_dapur_backoffice.sql
db/20260828_002_kpi_payroll_revision.sql
db/20260829_003_payroll_period_settings.sql
db/20260903_004_payroll_bpjs_revenue_kpi.sql
db/20260909_005_payroll_kpi_non_gaji_pph21.sql
db/20260914_006_payroll_admin_daily_worker.sql
db/20260914_007_payroll_optional_kpi.sql
db/20260915_008_attendance_dapur_incentive_bo_region.sql
db/20261004_009_payroll_leave_late_slip.sql
db/20261005_010_schedule_leave_eligibility.sql
db/20261204_011_payroll_snapshot_lock.sql
db/20261204_012_payroll_excel_special_products.sql
db/20261204_013_kpi_edit_primary_assignment.sql
db/20261204_014_payroll_validation_effective_placement.sql
db/20261204_payroll_unit.sql
db/20261205_015_payroll_monthly_draft.sql
db/20261205_016_payroll_isolation.sql
db/20261208_telegram_payroll.sql
db/backoffice_schema.sql
db/migrate_pairing.php
index.php
install/index.lock.php
install/index.php
login.php
logout.php
modules/attendance.php
modules/attendance_live_view.php
modules/attendance_manual.php
modules/attendance_recap.php
modules/backup_ui.php
modules/branding.php
modules/dashboard.php
modules/distribution.php
modules/employee_telegram.php
modules/employees.php
modules/finance.php
modules/integration.php
modules/inventory.php
modules/kpi.php
modules/payroll_bangka.php
modules/payroll_calculation_panel.php
modules/payroll_dapur.php
modules/payroll_form.php
modules/payroll_kpi_matrix.php
modules/payroll_monthly_panel.php
modules/payroll_print_actions.php
modules/payroll_unit.php
modules/payroll_unit_dialogs.php
modules/production.php
modules/products.php
modules/sales.php
modules/settings.php
modules/telegram_settings.php
modules/users.php
partials/sidebar.php
password_change.php
payroll_bangka_slip.php
payroll_belitung_slip.php
payroll_slip.php
payroll_unit_slip.php
payroll_version.php
php.ini
referensi/excel_2026_11.json
storage/.htaccess
storage/branding/company-logo.jpg
storage/install.lock
storage/private_backup/.htaccess
storage/private_backup/backup-error.log
storage/private_backup/encryption.key
storage/private_backup/index.html
telegram_webhook.php
tests/adena_pgk_sales_reader.php
tests/distribution_kpi_patch.php
tests/numeric-id.test.js
tests/payroll_bangka.php
tests/payroll_bangka_rows.php
tests/payroll_belitung_period_regression.php
tests/payroll_belitung_presence.php
tests/payroll_belitung_stability.php
tests/payroll_catalog.php
tests/payroll_categories.php
tests/payroll_coefficient.php
tests/payroll_finalization_helpers.php
tests/payroll_foundation.php
tests/payroll_manual_sales.php
tests/payroll_monthly_draft.php
tests/payroll_unit_engine.php
tests/payroll_unit_excel.py
tests/telegram_slip.php
token_hash_generator.php
tools/create_install_lock.php
tools/decrypt_google_backup.php
~~~
