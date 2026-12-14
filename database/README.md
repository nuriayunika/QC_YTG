# Database QC YTG

## Instalasi baru
1. Import `struktur_db_qc_ytg.sql` (membuat `db_qc_ytg`, tabel, 14 model, dan 49 item checklist).
2. Salin `koneksi.example.php` menjadi `koneksi.php`, lalu isi host/user/password MySQL.
3. Salin `.env.example` menjadi `.env`, lalu isi `BREVO_API_KEY` dan `APP_URL`.
4. Buat Superadmin pertama: `php database/buat_superadmin.php`.
5. Jalankan `composer install` (mPDF), dan pastikan folder `uploads/` bisa ditulis web server.

## Upgrade dari QC YTG lama (tabel `checksheet_results`)
1. **Backup dulu**: `mysqldump -u root db_qc_ytg > backup_db_qc_ytg.sql`.
2. Lihat rencana migrasi (belum mengubah apa pun): `php database/migrasi_v2.php`.
3. Jalankan: `php database/migrasi_v2.php --jalankan`.
   - Foto base64 di JSON dipindah jadi file di `uploads/checksheet/`.
   - Hasil checklist JSON dipindah ke tabel `checksheet_checklist`.
   - Kolom status approval lama dipindah ke tabel `approvals` (satu baris per level).
   - Password lama dienkripsi (bcrypt) dan semua akun **wajib ganti password** saat login berikutnya.
   - Aman dijalankan ulang: bagian yang sudah dimigrasi dilewati.
4. Buat `koneksi.php` dan `.env` seperti langkah instalasi baru. File `config.php` lama tidak dipakai lagi dan boleh dihapus.
5. Kalau ada akun yang lupa password lamanya, reset dari menu **Kelola User**, atau buat/pulihkan Superadmin dengan
   `php database/buat_superadmin.php`.

Akun masih di tabel `users` milik QC YTG sendiri. Kolomnya (`id_user`, `nik`, `nama_lengkap`, `email`, `password`,
`status`, `wajib_ganti_password`, `jabatan`, `level_akses`) sudah disamakan dengan `db_qc_user`, supaya nanti mudah
digabung ke akun One Yadin.
