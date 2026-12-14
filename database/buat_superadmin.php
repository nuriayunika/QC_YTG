<?php
/**
 * Buat / pulihkan akun Superadmin QC YTG dari command line.
 *
 *   php database/buat_superadmin.php
 *
 * Ditanya NIK, nama, email (opsional) dan password. Kalau NIK sudah ada, akun itu
 * dijadikan Superadmin aktif dan password-nya diganti (berguna kalau Superadmin lupa
 * password dan email reset tidak bisa dipakai).
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../koneksi.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

function tanya($label, $wajib = true) {
    do {
        echo $label . ': ';
        $v = trim((string)fgets(STDIN));
    } while ($wajib && $v === '');
    return $v;
}

function tanya_password($label) {
    echo $label . ': ';
    if (stripos(PHP_OS, 'WIN') !== 0) system('stty -echo');
    $v = rtrim((string)fgets(STDIN), "\r\n");
    if (stripos(PHP_OS, 'WIN') !== 0) { system('stty echo'); echo PHP_EOL; }
    return $v;
}

$nik = tanya('NIK');
$stmt = mysqli_prepare($koneksi, "SELECT id_user, nama_lengkap, email FROM users WHERE nik = ?");
mysqli_stmt_bind_param($stmt, 's', $nik);
mysqli_stmt_execute($stmt);
$ada = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
mysqli_stmt_close($stmt);

if ($ada) {
    echo "Akun ditemukan: {$ada['nama_lengkap']}. Akun ini akan dijadikan Superadmin aktif." . PHP_EOL;
    $nama  = $ada['nama_lengkap'];
    $email = tanya('Email (Enter = tetap "' . ($ada['email'] ?? '') . '")', false);
    if ($email === '') $email = $ada['email'];
} else {
    $nama  = tanya('Nama lengkap');
    $email = tanya('Email (untuk "Lupa password", boleh kosong)', false);
}
if ($email !== null && $email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Format email tidak valid." . PHP_EOL);
    exit(1);
}
$email = ($email === '' ? null : $email);

$pw  = tanya_password('Password baru (min. 6 karakter)');
$pw2 = tanya_password('Ulangi password');
if (mb_strlen($pw) < 6 || $pw !== $pw2) {
    fwrite(STDERR, "Password kurang dari 6 karakter atau tidak sama." . PHP_EOL);
    exit(1);
}
$hash = password_hash($pw, PASSWORD_DEFAULT);

if ($ada) {
    $id = (int)$ada['id_user'];
    $stmt = mysqli_prepare($koneksi,
        "UPDATE users SET email = ?, password = ?, level_akses = 'superadmin', status = 1, wajib_ganti_password = 0
          WHERE id_user = ?");
    mysqli_stmt_bind_param($stmt, 'ssi', $email, $hash, $id);
} else {
    $stmt = mysqli_prepare($koneksi,
        "INSERT INTO users (nik, nama_lengkap, email, password, jabatan, level_akses, status, wajib_ganti_password)
         VALUES (?, ?, ?, ?, 'admin_sistem', 'superadmin', 1, 0)");
    mysqli_stmt_bind_param($stmt, 'ssss', $nik, $nama, $email, $hash);
}
mysqli_stmt_execute($stmt);
mysqli_stmt_close($stmt);

echo "Selesai. Superadmin $nama (NIK $nik) siap dipakai login." . PHP_EOL;
