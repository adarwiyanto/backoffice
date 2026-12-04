PATCH PAYROLL ADENA — INSENTIF KHUSUS KE THP, ADMIN, PPh21, PENGURANGAN INSENTIF
Tanggal: 2026-12-04
Basis: backoffice(20261204-081324).zip
Acuan November: Gaji Nov 2026(3).xlsx (file referensi JSON dari aplikasi tetap digunakan).

ISI FILE (salin ke folder relatif yang sama pada server Back Office):
 - core/PayrollValidation.php
 - core/Payroll.php
 - modules/finance.php

PERBAIKAN:
1. Tombol Owner "Pulihkan Input Excel November" kini mengisi KEDUA dasar produk secara terpisah dan mencatat sebelum/sesudah ke bo_payroll_excel_input_imports:
   Sepiak: excluded_revenue=425000, special_revenue=585000, incentive_percentage=5
   Jajanan: excluded_revenue=246000, special_revenue=182000, incentive_percentage=1
   Kemasan: excluded_revenue=850000, special_revenue=0, incentive_percentage=0
   Total regular exclusion=1521000, komisi produk=31070, untuk 5 pegawai=6214 per orang.
   PERHATIAN: pemulihan November juga mengisi KEMBALI data gaji, potongan, dan unit sesuai JSON acuan, bukan hanya produk. Lihat dialog konfirmasi dan backup terlebih dahulu.
2. Dalam THP komisi produk SUDAH dijumlahkan oleh core/Payroll.php. Patch tidak menjumlahkan ulang: memperbaiki sumber input dan menampilkan pembagiannya untuk transparansi.
3. Tabel Payroll sekarang menampilkan Bagian Admin, BPJS kesehatan/ketenagakerjaan, PPh21, punishment, kasbon, insentif khusus, potongan faktor pembayaran dan potongan terlambat, serta THP.
4. Gaji harian Dapur tetap dikurangi dari payroll budget SETELAH persentase diterapkan pada basis omset; tidak dikurangi dari omset.
5. Perubahan input tidak mengubah draft tersimpan secara diam-diam: tekan Hitung Ulang & Simpan Draft; validasi setiap item dan unit lagi sebelum Final & Kunci.
6. Audit trail, sejarah versi, final/paid immutable, pilihan cabang aktif, dan validasi tersimpan di database tetap memakai kode/migrasi sebelumnya.

LANGKAH:
- BACKUP database dan file website.
- Pastikan migrasi 011–014 dari patch sebelumnya sudah dipasang (tidak ada SQL baru dalam patch ini).
- Salin 3 file ke lokasi yang sama.
- Pilih bulan 2026-11, gunakan tombol Owner Pulihkan Input Excel November setelah memastikan identitas pegawai; periksa semua nilai.
- Hitung Ulang & Simpan Draft, lalu periksa hasil insentif khusus Rp6214 per pegawai toko Belitung yang eligible, dan semua komponen admin dan PPh21.
- Lakukan validasi terhadap Excel dan Final & Lock hanya sesudah cocok. Jika sudah Final/Paid, tidak bisa mengubah bulan itu dengan tombol ini.
- Untuk periode selain November, isi nominal khusus produk per bulan dari sumber terverifikasi. Jangan gunakan konstanta angka November.

BATASAN: Tidak mengubah ADN atau API Dapur; tidak mengubah database live melalui paket; tes integrasi server belum dilakukan.
