# Adena Back Office — Patch Penggajian
     
Status: kandidat staging. Basis kerja: salinan source Back Office yang tersedia di `src/backoffice`. ZIP arsip sumber dari percakapan belum dapat diverifikasi identik dengan salinan tersebut.

## Instalasi

1. Di staging, cadangkan database dan file aplikasi. Catat payroll final dan riwayat slip yang sudah ada.
2. Impor hanya `db/20261204_payroll_unit.sql` melalui phpMyAdmin pada database staging. Migrasi membuat empat tabel baru dan bisa dijalankan ulang.
3. Ekstrak isi ZIP ke direktori sementara. Salin file PHP, CSS, dan JS dengan struktur folder masing-masing ke root instalasi Back Office. Folder `tests` dan README untuk pemeriksaan lokal.
4. Masuk sebagai Owner atau Admin, buka Keuangan → Penggajian, pilih periode dan unit lalu klik Terapkan. Periksa konfigurasi dan kesiapan sumber transaksi, penempatan, absensi, dan KPI sebelum Hitung Ulang.
5. Periksa rincian pegawai dan alokasi. Simpan hasil Validasi untuk revisi aktif, lalu jalankan Final & Lock setelah nominal dan sumber disetujui. Periksa slip A4 dan histori payroll lama.

## Perubahan dan daftar file

- `core/UnitPayrollEngine.php` menghitung anggaran dan insentif empat unit, redistribusi cuti/absen, alokasi admin, THP, dan pembulatan.
- `core/UnitPayrollSource.php` mengambil data transaksi, KPI, absensi, penempatan, dan komponen dari integrasi yang tersedia.
- `core/UnitPayrollStore.php` menyimpan konfigurasi, revisi, snapshot, validasi dan audit serta menerapkan pemeriksaan Final & Lock.
- `modules/finance.php`, `modules/payroll_unit.php`, dan `modules/payroll_unit_dialogs.php` menghubungkan tampilan Penggajian, kartu ringkasan, tab, tabel rincian, modal, dan kontrol periode.
- `assets/css/unit-payroll.css` dan `assets/js/unit-payroll.js` mengatur tata letak desktop/mobile serta interaksi dialog.
- `payroll_slip.php` dan `payroll_unit_slip.php` melayani tampilan slip lama dan slip dari snapshot unit.
- `db/20261204_payroll_unit.sql` menambah tabel state, revision, event, dan identity lock.
- `tests/payroll_unit_engine.php` dan `tests/payroll_unit_excel.py` menguji rumus sintetis dan menyediakan pembanding agregat Excel.

## Rollback

1. Cadangkan keempat tabel baru beserta database terbaru sebelum rollback, terutama bila sudah ada payroll final.
2. Pulihkan file aplikasi dari cadangan tahap instalasi dan keluarkan file PHP, CSS, serta JS yang ditambahkan patch dari root web setelah dipastikan sesuai daftar di atas.
3. Simpan tabel baru untuk audit dan pemulihan. Versi aplikasi sebelum patch membaca tabel payroll lama. Verifikasi akses serta slip histori di staging sebelum mengulangi instalasi.

## Pemeriksaan teknis

| Pemeriksaan | Hasil |
| --- | --- |
| PHP CLI lint terhadap 10 file PHP, dan `node --check assets/js/unit-payroll.js` | PASS |
| `php tests/payroll_unit_engine.php` | PASS, 40 pemeriksaan |
| Integrasi lokal dengan fixture SQLite dan adapter DB | PASS, 22 skenario termasuk revisi, validasi, lock, input stale, pembayaran dan isolasi periode. Row lock InnoDB belum diuji paralel. |
| Chrome headless pada render fixture 1440 px dan 390 px | PASS, kolom Admin sebelum THP, distribusi modal, batas anggaran, detail, burger, dan perubahan pilihan periode. |
| Cetak fisik/A4 dan alur browser terhadap API aktif | NOT RUN |
| Excel Gaji Nov 2026(8).xlsx | NOT RUN. Transfer workbook gagal pada DNS. Pembanding agregat dapat dijalankan dengan `python tests/payroll_unit_excel.py "Gaji Nov 2026(8).xlsx"` menggunakan openpyxl dan PHP CLI. |
| ZIP sumber dan SQL arsip yang ada di percakapan | Transfer gagal pada DNS. Pengujian skema SQL menggunakan salinan dump lokal berukuran sama. Kesamaan byte dengan arsip belum dapat dipastikan. |

Perbedaan aturan yang harus diperhitungkan saat merekonsiliasi Excel: potongan lembur berlaku atas pool reguler, Kemasan tidak menyumbang insentif, dan pembagian harian Belitung mengikuti status hadir serta KPI. Anggaran admin terpisah dan masuk ke THP hanya sebesar alokasi. Angka ilustrasi UI tidak dipakai sebagai input produksi.

Uji MariaDB terisolasi: PASS. Impor subset 28 tabel payroll, KPI, pegawai dan absensi dari salinan dump lokal, lalu jalankan migrasi dua kali. Hasil akhir 32 tabel, tanpa error. Dua periode legacy berstatus Draft. Tabel revisi final kosong pada dump yang diuji sehingga preservasi snapshot final aktual belum terverifikasi dengan data tersebut.
