<?php
/**
 * Proses login QC YTG. Akun dibaca dari tabel `users` milik QC YTG sendiri.
 */
require_once __DIR__ . '/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('location:login.php');
    exit();
}

$nik      = trim((string)($_POST['nik'] ?? ''));
$password = (string)($_POST['password'] ?? '');

$data = null;
if ($nik !== '' && $password !== '') {
    $stmt = mysqli_prepare($koneksi,
        "SELECT id_user, nik, password, nama_lengkap, jabatan, level_akses, status, wajib_ganti_password
           FROM users WHERE nik = ? LIMIT 1");
    mysqli_stmt_bind_param($stmt, 's', $nik);
    mysqli_stmt_execute($stmt);
    $data = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
}

if (!$data || !password_cocok($password, $data['password'])) {
    header('location:login.php?pesan=gagal');
    exit();
}

// Password benar tapi akun dinonaktifkan Admin
if ((int)$data['status'] !== 1) {
    header('location:login.php?pesan=nonaktif_login');
    exit();
}

// Password lama yang masih teks polos langsung dienkripsi saat login berhasil
if (!password_terenkripsi($data['password'])) {
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $id   = (int)$data['id_user'];
    $stmt = mysqli_prepare($koneksi, "UPDATE users SET password = ? WHERE id_user = ?");
    mysqli_stmt_bind_param($stmt, 'si', $hash, $id);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
}

// Ganti session ID setelah login (mencegah session fixation)
session_regenerate_id(true);

$_SESSION['id_user']      = (int)$data['id_user'];
$_SESSION['nik']          = $data['nik'];
$_SESSION['nama_lengkap'] = $data['nama_lengkap'];
$_SESSION['role']         = $data['jabatan'];      // jabatan (alur kerja)
$_SESSION['level_akses']  = $data['level_akses'];  // hak akses aplikasi

// Wajib ganti password dulu (akun baru / password di-reset admin / hasil migrasi)
if ((int)$data['wajib_ganti_password'] === 1) {
    $_SESSION['status'] = 'wajib_ganti';
    header('location:ganti_password.php');
    exit();
}

$_SESSION['status'] = 'login';
header('location:index.php');
exit();
