ADENA BACK OFFICE — PATCH PAYROLL SNAPSHOT + FINAL & LOCK
Tanggal: 04 Desember 2026
Basis sumber: backoffice(7).zip dan struktur database adey8293_backoffice (3).sql.

TUJUAN
Menghentikan perubahan otomatis hasil penggajian bulan lama saat halaman/slip dibuka.
Draft yang tersimpan harus dibaca dari database. Final & Lock mengunci persis
Draft yang telah diverifikasi, tanpa menghitung ulang pada saat finalisasi.

BACKUP & PEMASANGAN (URUTAN WAJIB)
1. Aktifkan maintenance / minta semua admin berhenti mengedit payroll.
2. BACKUP LENGKAP file Back Office DAN seluruh database sebelum mengubah apa pun.
3. Jalankan db/20261204_011_payroll_snapshot_lock.sql via phpMyAdmin pada database BO.
   SQL ini hanya menambah tabel histori + penanda migrasi; tidak mengganti
   nominal, status, omset, KPI, atau THP historis.
4. Upload file dari ZIP patch dengan mempertahankan struktur folder
   (timpa file berpath sama; tambahkan file baru):
    core/Payroll.php
    core/Migrations.php
    modules/finance.php
    payroll_slip.php
    payroll_version.php              (BARU)
    db/20261204_011_payroll_snapshot_lock.sql (BARU; referensi migrasi)
5. Login, buka Keuangan > Penggajian; periksa bulan lama terlebih dahulu.
6. Uji dengan Draft bulan percobaan dan pastikan histori muncul sebelum finalisasi.

STATUS DAN PERILAKU
- Belum tersimpan: layar menampilkan PREVIEW. Angka dihitung live, BELUM tercatat.
- Simpan Draft: memasukkan snapshot run + setiap pegawai ke tabel lama yang ada.
- Draft tersimpan: membaca data persis dari DB, termasuk slip gaji. Buka ulang,
  reload, dan perubahan data bulan lain tidak mengubah tampilan Draft.
- Hitung Ulang & Simpan Draft: tombol eksplisit; hasil lama diarsipkan dulu
  di bo_payroll_versions, lalu ditimpa dengan Draft terbaru secara transaksional.
- Final & Kunci: aktif hanya setelah Draft disimpan. Memvalidasi kondisi
  berdasarkan snapshot tersimpan dan kebenaran jumlah THP per pegawai,
  lalu mengunci snapshot Draft TANPA recompute data sumber.
- Final/Paid: data disajikan dari snapshot DB; perubahan komponen periode
  via endpoint payroll ditolak, termasuk POST manual. Tidak ada unlock otomatis.
- Tandai Dibayar: memerlukan Final dan mencatat perubahan status ke histori.
- Histori v1,v2,...: arsip header + item pegawai + SHA256, dapat dibaca
  oleh Owner/Admin dari tombol Lihat di bagian Histori Penyimpanan Payroll.
- Bila versi terakhir tidak cocok dengan isi DB Final, tampil peringatan
  integritas, dan perubahan Final menjadi Paid ditolak.

PENTING: DATA LAMA
- Payroll lama yang statusnya Draft TETAP Draft setelah pemasangan.
- Program TIDAK otomatis menghitung ulang, memfinalkan, atau mengubah nilai
  Agustus/September maupun bulan lama lainnya.
- Bandingkan angka Draft lama dengan Excel dan hasil pembayaran yang benar,
  baru lakukan Final & Kunci. JANGAN tekan Hitung Ulang pada data historis
  yang belum direkonsiliasi kecuali ingin sengaja membuat versi baru.
- Saat Draft lama pertama kali dihitung ulang, data lamanya diarsipkan terlebih
  dahulu. Snapshot lama yang belum disentuh tetap ada di bo_payroll_runs/items.
- Bulan yang belum memiliki run tersimpan akan tampil sebagai PREVIEW saja.

CAKUPAN UNIT
Mengikuti skema saat ini: satu run per bulan, meliputi unit Adena Belitung,
Adena Bangka, Dapur dan Admin BO dengan rincian per unit tersimpan di snapshot.
Artinya Final & Lock periode berlaku untuk seluruh unit sekaligus, bukan
per-unit independen. Tidak ada perubahan perhitungan atau rumus insentif.

CATATAN BATASAN
- Patch ini MEMPERBAIKI PERSISTENSI/LOCK, bukan mengoreksi selisih insentif
  Sepiak/Jajanan atau merumuskan ulang algoritme insentif.
- Untuk koreksi pada payroll Final/Paid, patch menolak pengeditan biasa.
  Alur koreksi khusus Owner dengan persetujuan/audit perlu dirancang terpisah;
  tidak ada tombol unlock yang berisiko menghapus hasil final.
- Migrasi ini mempertahankan data lama; tidak memaksakan migrasi status.
- Sistem tidak dapat menjamin perubahan manual langsung melalui phpMyAdmin;
  checksum riwayat memberikan peringatan bila snapshot berubah di luar aplikasi.

PENGUJIAN YANG PERLU DILAKUKAN DI STAGING
A. Buka Draft lama dua kali -> nominal pegawai, THP, KPI, dan slip identik.
B. Ubah data sumber yang diperbolehkan, buka Draft lama -> tetap identik.
C. Klik Hitung Ulang & Simpan Draft -> hasil berubah hanya setelah klik;
   histori sebelumnya masih dapat dibuka dari tombol Lihat.
D. Klik Final & Kunci -> angka persis sama dengan Draft tersimpan; opsi edit hilang.
E. Coba POST langsung pengubahan periode Final -> muncul penolakan.
F. Tandai Dibayar -> status Paid dan nominal tetap sama, versi baru terarsip.
G. Periksa laporan Keuntungan dan Arus Kas: Final/Paid tetap mengikuti status.
H. Periksa beberapa unit/pegawai termasuk Dapur, Back Office, cuti, dan KPI.
I. Verifikasi bahwa perubahan KPI atau pegawai aktif di periode berikutnya
   tidak mengubah bulan Final yang sudah di-lock.

SQL CEK CEPAT (READ ONLY)
SELECT payroll_month,status,total_take_home,finalized_at,paid_at
  FROM bo_payroll_runs ORDER BY payroll_month;
SELECT payroll_month,version_no,event_key,status,recorded_at
  FROM bo_payroll_versions ORDER BY payroll_month,version_no;

ROLLBACK
Kembalikan backup file & database bila terjadi error. Jangan hapus tabel
bo_payroll_versions yang telah berisi histori tanpa backup lengkap terlebih dahulu.

UJI STATIS YANG TELAH DILAKUKAN
Seluruh file PHP yang ditambahkan/diubah lolos `php -l` pada PHP 8.4.
Fungsi inti bo_payroll_compute() tidak diubah (rumus perhitungan tetap).
Pengujian koneksi database produksi/live TIDAK dilakukan; patch belum diterapkan.
