PATCH ADENA BACK OFFICE – REKONSILIASI EXCEL, VALIDASI PERMANEN, PENEMPATAN AKTIF PEGAWAI
Tanggal: 04 Desember 2026
Basis kode: backoffice(10).zip
Basis acuan angka: Gaji Nov 2026(3).xlsx
Basis pemeriksaan data: adey8293_backoffice (5).sql

RUANG LINGKUP
1. Pilihan penempatan aktif BULANAN bagi pegawai beremail sama di beberapa cabang/Back Office.
   Penempatan menentukan unit, omset, KPI, absensi, dan metode insentif yang digunakan
   di Back Office. Data pada server ADN/Dapur tidak dimodifikasi. Komponen bagian admin
   lintas unit tetap diatur pada komponen payroll pegawai yang dipilih.
2. Rincian Draft tetap dibaca dari snapshot database. Perhitungan ulang hanya secara
   eksplisit dengan tombol Hitung Ulang & Simpan Draft; versi terdahulu tetap diarsipkan.
3. Validasi hingga tingkat komponen SETIAP UNIT dan SETIAP PEGAWAI dicatat di DB,
   bersama perbandingan acuan, selisih, pengguna, waktu, versi, dan hash snapshot.
   Tersedia tampilan perbedaan komponen. Saat Draft dihitung ulang, validasi versi
   sebelumnya tidak lagi berlaku (tetapi riwayat lama tidak dihapus).
4. Final & Kunci hanya diizinkan setelah SELURUH unit/pegawai cocok dan validasi
   akhir disahkan. Status Paid tetap terkunci.
5. Fasilitas KHUSUS OWNER untuk memulihkan input payroll November 2026 mengikuti
   workbook, dengan audit sebelum/sesudah di DB. Tidak otomatis menjalankan recalc
   dan tidak memodifikasi KPI Final atau aplikasi penjualan.
6. Sepiak 5%, Jajanan 1%, Kemasan 0% sesuai rumus workbook November. Produk baru
   dengan insentif khusus tetap dapat ditambahkan melalui pengaturan produk yang
   sudah tersedia dari patch 012; persentase/omset per produk dan per bulan.

DAFTAR FILE
- core/Payroll.php                          : kontrol finalisasi + pemilihan unit efektif.
- core/PayrollValidation.php                : rekonsiliasi, audit, tanda tangan, importer.
- core/Sync.php                             : filter penempatan menurut bulan.
- modules/employees.php                     : UI pilihan cabang/tempat aktif per bulan.
- modules/attendance.php                    : daftar absensi mengikuti cabang terpilih.
- modules/kpi.php                           : daftar KPI mengikuti cabang terpilih.
- modules/finance.php                       : validasi vs Excel, sign-off, tombol impor.
- referensi/excel_2026_11.json              : acuan yang ditranskripsi dari workbook.
- db/20261204_014_payroll_validation_effective_placement.sql : migrasi SQL.

INSTALASI (SESUAI URUTAN)
1. BACKUP DATABASE dan seluruh folder Back Office yang saat ini terpasang.
2. Pastikan migrasi 011 (snapshot), 012 (produk), dan 013 (KPI edit/email ganda)
   telah terpasang. Jika belum, jalankan terlebih dahulu dari patch terdahulu.
3. Jalankan SQL db/20261204_014_payroll_validation_effective_placement.sql
   pada DATABASE BACK OFFICE, bukan database ADN/Dapur.
4. Upload isi folder "backoffice/" dalam ZIP ini ke akar folder "backoffice/"
   server (timpa hanya berkas dengan path yang sama). Jangan menghapus file lain.
5. Login ulang dan buka SDM > Pegawai untuk memilih cabang aktif per bulan bagi
   setiap pegawai yang memiliki email sama. Contoh untuk November sesuai workbook:
   Yupi = Adena Belitung; Budi = Adena Bangka; Juvita = Back Office.
6. Buka Keuangan > Penggajian dan PILIH BULAN 2026-11 secara eksplisit.
7. OWNER dapat memakai "Pulihkan Input Excel November (Owner)" SETELAH MEMBUAT
   BACKUP dan memverifikasi acuan. Ini menimpa beberapa input Nov 2026
   (termasuk gaji tenaga harian Dapur Rp2.764.850, faktor pembayaran
   Anita 50%, Santi 100%, Dilla 50%, Anggie 0%, PPh21 Helmi Rp50.000,
   basis Sepiak Rp585.000 dan Jajanan Rp182.000). Data sebelum/sesudah
   tersimpan pada bo_payroll_excel_input_imports.
   CATATAN: input KPI FINAL dan absensi TIDAK diubah otomatis oleh impor.
8. Pastikan KPI dan absensi November sesuai Excel; koreksi melalui menu yang
   sudah ada dan catat alasan revisi apabila KPI Final perlu dibuka kembali.
9. Klik "Hitung Ulang & Simpan Draft" (wajib agar input baru masuk snapshot).
10. Lakukan "Simpan & Validasi" untuk setiap unit dan setiap pegawai.
    Referensi angka Nov 2026 dibakukan dari JSON acuan workbook.
    Untuk periode lain, input angka acuan yang telah diverifikasi admin.
11. Setelah semuanya sesuai, klik "Sahkan Validasi Akhir", kemudian
    "Final & Kunci". Finalisasi akan ditolak apabila ada komponen yang
    tidak cocok, ada penempatan email ganda belum dipilih, atau ada sumber
    KPI/omset/jadwal yang belum valid.

TABEL DATABASE BARU
- bo_employee_placement_effective       : penempatan per bulan mulai berlaku.
- bo_payroll_validation_events         : validasi komponen append-only.
- bo_payroll_validation_signoffs       : pengesahan akhir append-only.
- bo_payroll_excel_input_imports       : input Excel Nov, before/after audit.
Kolom effective_from_month pada bo_employee_primary_assignment_logs menyimpan
periode berlakunya perubahan penempatan.

PERHATIAN
- Implementasi ini merupakan patch OVERLAY, bukan salinan seluruh aplikasi.
- Perbaikan ditujukan untuk Back Office; kode sistem ADN dan Dapur tidak berubah.
- Angka dari Excel November dijadikan ACUAN UJI, bukan angka yang otomatis
  dipaksakan pada total THP tiap pegawai tanpa kalkulasi.
- Kecocokan akhir perlu diuji pada server setelah pemasangan: data live/remote
  tidak dapat diakses untuk uji integrasi dari lingkungan pembuatan patch.
- Validasi selain November membutuhkan acuan periode tersebut; jangan memakai
  angka November untuk bulan berikutnya.
- Penghapusan atau perubahan final historis tidak dilakukan.
