ADENA BACK OFFICE — PATCH PAYROLL EXCEL NOV 2026 + INSENTIF PRODUK DINAMIS
Paket kumulatif: mencakup versi Payroll Snapshot & Final Lock (04 Des 2026)
serta revisi rumus dari Gaji Nov 2026.xlsx (basis backoffice(7).zip).

====================================================================
  1. BACKUP DAN INSTALASI
====================================================================
1. Nonaktifkan input payroll sementara, lalu backup seluruh database BO
   dan source yang sedang aktif. Jangan hanya backup tabel payroll.
2. Pastikan versi di server konsisten dengan backoffice(7).zip ditambah
   PATCH_BACKOFFICE_PAYROLL_LOCK_20261204.zip. Jika source server telah
   berubah sejak file ini, diff dulu; jangan timpa pembaruan yang lebih baru.
3. Jalankan SQL pada database BO lewat phpMyAdmin SESUAI URUTAN:
   A. db/20261204_011_payroll_snapshot_lock.sql
      (boleh ulang jika sudah dipasang sebelumnya)
   B. db/20261204_012_payroll_excel_special_products.sql
   Keduanya tidak menghapus/mengedit status, THP, snapshot atau versi lama.
4. Upload file patch (struktur folder dijaga) ke direktori Back Office:
   core/Payroll.php
   core/Migrations.php
   modules/finance.php
   payroll_slip.php
   payroll_version.php
5. Refresh lalu buka Keuangan > Penggajian, periode 2026-11.
6. Jangan klik Final & Kunci sampai hasil per pegawai dibandingkan Excel.

====================================================================
  2. PERUBAHAN RUMUS
====================================================================
A. Toko KPI (mengikuti sheet kpi toko dan rincian toko):
   Bobot = (Hari Kehadiran / 10) + (Skor KPI Final / 10).
   Skor yang dicatat oleh BO berbentuk 29, 32, dst; di Excel menjadi
   2,9, 3,2, dst. Insentif reguler = bobot / jumlah bobot seluruh
   pegawai eligible x Sisa Untuk Insentif.
   Cuti Toko tetap memakai omset aktual tanggal cuti dan basis efektif
   per pegawai; tidak mengubah hasil leave yang sudah Final.
B. Dapur (mengikuti sheet KPI dapur dan rincian dapur):
   Sisa = basis omset x % penggajian - gaji tenaga harian
          - gaji pokok - lembur.
   20% Sisa dibagi menurut jumlah kehadiran;
   80% Sisa dibagi menurut proporsi total poin pekerjaan.
   Jika ditemukan cuti Dapur, perhitungan lama per-tanggal belum dapat
   direkonsiliasi langsung dengan Excel 20/80: sistem memblokir
   FINALISASI dengan peringatan agar tidak mengunci angka yang salah.
C. Faktor pembayaran insentif REGULER per karyawan (0% s.d. 100%):
   Insentif reguler dibayarkan = Insentif bruto x faktor - potongan telat.
   Faktor ini terpisah dari pengaturan KPI, khusus untuk kasus ketika
   slip Excel hanya membayar sebagian insentif hasil rumus KPI.
D. Admin, BO, non-gaji, BPJS, potongan & komponen lainnya dipertahankan
   dari mekanisme payroll yang sudah disepakati sebelumnya.

====================================================================
  3. INSENTIF PRODUK KHUSUS (DAPAT DITAMBAH NANTI)
====================================================================
Pada Keuangan > Penggajian > "Insentif Produk Khusus":
- Tambahkan produk/kategori baru, unit toko, persentase, dan jenis:
    * Insentif khusus (persentase variabel, misal Sepiak 5%, Jajanan 1%)
    * Tanpa insentif (contoh Kemasan; persentase dipaksa 0%)
- Pengaturan master default untuk bulan berikutnya disimpan di tabel
  bo_payroll_product_rules; nominal dan persen per BULAN di
  bo_payroll_product_period.
- Kolom "Omset dikeluarkan dari reguler": angka pengurang basis omset
  biasa (L2:L4 sheet toko); bisa berbeda dari omset dasar insentif khusus.
- Kolom "Omset dasar insentif khusus": angka omzet yang dikali % khusus
  (I2/I4 sheet toko). Kedua dasar ini terpisah karena workbook berbeda.
- Insentif khusus dibagikan RATA kepada seluruh pegawai toko eligible
  pada periode itu (sesuai Excel Nov, 5 orang), dan tidak mengurangi
  pool KPI biasa sekali lagi.
- Kategori Kemasan tetap dicatat omset usaha, tetapi tidak menghasilkan
  insentif khusus; nilainya harus dikeluarkan juga dari omset insentif
  reguler melalui metode pengurangan yang dipilih.
- Data penjualan PER PRODUK belum dijamin tersedia/terverifikasi dari
  API ke BO. Untuk patch ini dua nominal produk per bulan masih diisi
  manual/rekonsiliasi. JANGAN berasumsi otomatis mengikuti kasir POS.

PENTING - ANTI DOUBLE POTONG:
Pada pengaturan Unit Toko pilih salah satu:
 a) MANUAL: basis omset dikurangi angka "Pengurangan Omset Non-Gaji"
    lama; angka yang diisi pada daftar produk hanya sebagai rincian
    dan untuk dasar insentif khusus, TIDAK dikurangi lagi dari reguler.
 b) DARI TOTAL PRODUK: basis omset dikurangi JUMLAH kolom "Omset
    dikeluarkan dari reguler" dari seluruh produk aktif; kolom
    pengurangan manual LAMA tidak digunakan saat menghitung basis.
Jangan input angka yang sudah neto lalu memotongnya sekali lagi.

CONTOH REFERENSI NOVEMBER DARI EXCEL (HARUS DIPERIKSA ADMIN):
- Toko Belitung: omset bruto Rp300.313.150, pengurang Rp1.521.000
  (Sepiak Rp425.000 + Jajanan Rp246.000 + Kemasan Rp850.000),
  basis reguler Rp298.792.150.
- Sepiak: insentif khusus = Rp585.000 x 5% = Rp29.250.
- Jajanan: insentif khusus = Rp182.000 x 1% = Rp1.820.
- Dibagi 5 pegawai = Rp6.214 tiap orang.
- Gunakan mode MANUAL dengan pengurangan Rp1.521.000, ATAU mode
  PRODUK dengan pengurang 425.000 / 246.000 / 850.000; hasil sama.
- Dapur: gaji tenaga harian Rp2.764.850 harus diinput agar pool
  Rp7.287.212 sesuai Excel. Tidak otomatis ditimpa migrasi.
- KPI Toko Yupi pada data Nov teramati 51 sedangkan Excel 31.
  Gunakan kolom "Override KPI Toko" = 31 jika sesuai rekonsiliasi,
  atau perbaiki data KPI resmi sebelum Hitung Ulang Draft.
- Untuk slip Dapur Nov yang berisi pembayaran sebagian, gunakan faktor
  insentif reguler 50% Anita, 50% Dilla, 0% Anggie, 100% Santi,
  *setelah* admin memverifikasi bahwa ini aturan pembayaran periode itu.

====================================================================
  4. DRAFT, FINAL, HISTORI, DAN PERIODE LAMA
====================================================================
- Semua perubahan rumus hanya berdampak pada Preview yang belum tersimpan
  atau bila operator memilih "Hitung Ulang & Simpan Draft" secara sadar.
- Draft lama di DB TIDAK otomatis dihitung ulang; pembukaan slip dari
  database, termasuk Draft, tetap menggunakan snapshot tersimpan.
- Final & Kunci tidak menghitung ulang; sistem menyimpan/menjaga hasil
  yang sudah diverifikasi, lengkap dengan nilai insentif khusus.
- Riwayat versi tetap dipertahankan beserta checksum SHA-256.
- Payroll Final/Paid bulan lampau TIDAK boleh diubah langsung.
- Tidak ada fitur buka kunci atau revisi Owner otomatis dalam patch ini.

====================================================================
  5. UJI PENERIMAAN / BATASAN
====================================================================
Uji staging sebelum deploy produksi:
[ ] Toko Nov: bobot 5,5 / 5,8 / 5,7 / 5,6 / 5,3 setelah input KPI
    dan absensi; insentif bruto berturut-turut mendekati Rp1.037.826,
    Rp1.094.435, Rp1.075.565, Rp1.056.695, Rp1.000.087.
[ ] Dapur Nov: pool Rp7.287.212 bila input finansial sesuai Excel;
    insentif bruto Rp2.115.929 / 2.069.403 / 2.019.632 / 1.082.248.
[ ] Sepiak+Jajanan: Rp6.214 per pegawai toko yang eligible; Kemasan 0.
[ ] Tambah produk baru dan persentase baru di periode mendatang tanpa patch.
[ ] Mode manual vs dari total produk tidak menyebabkan potongan ganda.
[ ] Draft tidak berubah setelah reload; Hitung Ulang hanya klik eksplisit.
[ ] Final/paid tidak dapat diedit; slip memperlihatkan insentif khusus.
[ ] Cek data absensi, KPI, omset, status pegawai saat rekonsiliasi.

Static validation: syntax PHP file yang diubah telah lolos php -l PHP 8.4.
Regresi hitung angka dasar Excel diuji matematis secara offline.
Tidak ada akses menjalankan/mengubah database live atau API POS yang
mengizinkan verifikasi end-to-end. Belum dianggap lolos uji produksi.
