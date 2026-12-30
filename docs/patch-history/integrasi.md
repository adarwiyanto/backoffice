# Peta integrasi

| Jalur | Sumber dan konsumen yang perlu diperiksa | Regresi prioritas |
| --- | --- | --- |
| Adena → Backoffice | `adena/api/backoffice/` → `backoffice/core/ApiClient.php`, ringkasan, Finance, payroll | Scope, enam periode WIB untuk jalur Patch 01–03, paginasi, status data, watermark, snapshot |
| AdenaPGK → Backoffice | `adenapgk/api/backoffice/` → `backoffice/core/AdenaPgkSalesReader.php`, `modules/sales.php` | Transaksi terbaru lintas halaman, agregat periode, total dan kasus data kosong |
| Absen → Backoffice | `absen/app.js` → `backoffice/attendance_api.php`, `core/AttendanceLive.php` | Sesi perangkat, GPS, kamera, jenis event, owner-test dan riwayat |
| Dapur → Backoffice | `dapur/api/backoffice/` → integrasi, dashboard dan sumber payroll Dapur | Scope, periode, KPI dan payroll dari fixture |