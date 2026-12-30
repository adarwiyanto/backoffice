# backoffice

PHP untuk keuangan, payroll, absensi dan integrasi toko. Checkout utama `D:\Github\backoffice`.

## Titik masuk

`modules/`, `core/ApiClient.php`, `core/AdenaPgkSalesReader.php`, `core/payroll/`, `attendance_api.php`, `db/`, `tests/`.

## Instruksi patch dan verifikasi

Uji `php tests/adena_pgk_sales_reader.php` untuk jalur PGK, pilih suite payroll per unit untuk perubahan payroll, dan periksa snapshot Final & Lock. Uji periode terbuka/tertutup, angka nol, status partial, sumber gagal, pagination dan versi sumber yang relevan. Commit 2b2e823 menambah pembacaan transaksi PGK terbaru dan tesnya. Baca diff commit itu sebelum mengubah urutan atau paginasi di modul Sales.

Baca [panduan planning](panduan-planning.md), [inventaris checkout](inventaris.md), dan [indeks riwayat](README.md). Lihat juga [peta integrasi](integrasi.md).

