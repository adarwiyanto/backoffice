PATCH BACK OFFICE: EDIT KPI FINAL + PILIH PENEMPATAN PEGAWAI EMAIL GANDA
Tanggal: 04 Desember 2026 | Basis: backoffice(9).zip

INSTALASI:
1. Backup file Back Office dan database produksi terlebih dahulu.
2. Jalankan db/20261204_013_kpi_edit_primary_assignment.sql melalui phpMyAdmin.
   Asumsi migrasi 011 (snapshot payroll) dan 012 (insentif produk) sudah dipasang.
3. Upload file di folder core/, modules/, db/ sesuai struktur patch.
   Tidak ada file ADN, Adena toko, atau Dapur yang perlu diperbarui.
4. Buka Pegawai > peringatan Email Sama; PILIH penempatan yang aktif
   (contoh Budi: Adena Bangka; Juvita: dapat dipilih Back Office
   jika itu penempatan gaji utamanya, sesuai keputusan admin). Setiap
   email ganda harus diputuskan sebelum Simpan/Hitung Ulang Draft payroll.
5. Buka KPI Toko / KPI Back Office untuk periode yang BELUM Final payroll,
   buka pegawai > isi alasan > klik Edit KPI (Buka Kunci) (hanya Owner).
   Koreksi skor, Simpan Draft, lalu Final & Kunci lagi.
6. Bila payroll bulan tersebut sudah memiliki Draft, klik Hitung Ulang
   Draft secara EKSPLISIT setelah KPI sudah kembali Final; draft tidak
   diperbarui otomatis. Bandingkan seluruh pegawai dengan Excel sebelum lock.

PERILAKU:
- Perubahan KPI Final dicatat sebagai snapshot historis di bo_kpi_revision_logs.
- Login Owner wajib untuk membuka kunci KPI; alasan minimal 8 karakter.
- KPI Final tidak bisa dibuka bila payroll periode tersebut Final/Paid;
  payroll yang sudah terkunci tidak pernah dihitung ulang.
- Email ganda (penempatan aktif di >1 sistem/cabang) tidak akan dipilih
  secara otomatis. Hingga pilihan dibuat, penempatan tersebut tidak
  diikutkan dalam KPI/absensi/jadwal/preview payroll baru dan Simpan/Hitung
  Ulang Draft ditolak dengan penjelasan, agar tidak terjadi pembagian ganda.
- Pilihan disimpan lokal di Back Office. Sinkronisasi berikutnya tidak
  menghapus pilihan; sistem sumber ADN tidak tersentuh.
- Jika pilihan sebelumnya kemudian nonaktif di sumber, peringatan muncul
  kembali dan perlu memilih penempatan aktif.
- Perubahan ini berlaku untuk perhitungan BO baru/draft, bukan mengedit
  data KPI atau slip payroll historis yang telah Final/Paid.
- Nilai formula insentif, omset, BPJS, PPh21, Excel, dan data penjualan
  tidak diubah di patch ini.

PEMERIKSAAN PASCA-INSTAL:
A. Verify laporan pegawai yang sama email (Budi/Juvita/Yupi) memiliki
   pilihan aktif tunggal dan status peringatan hilang.
B. Sync Pegawai kemudian refresh; pilihan harus bertahan.
C. Edit KPI di bulan dengan payroll belum dikunci: audit tersimpan dan
   skor lama dapat ditemukan dalam bo_kpi_revision_logs.
D. Pastikan nilai Final/Paid payroll bulan lalu tidak berubah.
E. Cek tidak ada duplicate item payroll untuk satu orang yang aktif.

CATATAN: Patch diperiksa dengan php -l. Validasi terhadap database
produksi memerlukan uji setelah pemasangan; backup wajib.
