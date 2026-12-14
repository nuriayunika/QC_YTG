<?php
/**
 * Tampilkan foto dokumentasi checksheet (wajib login).
 * Folder uploads/ ditutup dari akses langsung (.htaccess), jadi foto hanya lewat sini.
 */
require_once __DIR__ . '/checksheet_helper.php';

if (!in_array($_SESSION['status'] ?? '', ['login'], true) || !akses_saya(false)) {
    http_response_code(403);
    exit;
}

$id = (int)($_GET['id'] ?? 0);
$n  = (int)($_GET['n'] ?? 0);
if ($id <= 0 || $n < 1 || $n > JUMLAH_FOTO) {
    http_response_code(404);
    exit;
}

$kolom = 'foto_' . $n;   // n sudah dibatasi 1..JUMLAH_FOTO
$stmt = mysqli_prepare($koneksi, "SELECT `$kolom` FROM checksheet_data WHERE id = ?");
mysqli_stmt_bind_param($stmt, 'i', $id);
mysqli_stmt_execute($stmt);
mysqli_stmt_bind_result($stmt, $relatif);
$ada = mysqli_stmt_fetch($stmt);
mysqli_stmt_close($stmt);

$abs = $ada ? path_foto($relatif) : null;
if (!$abs) {
    http_response_code(404);
    exit;
}

$info = @getimagesize($abs);
$mime = $info['mime'] ?? 'application/octet-stream';
if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
    http_response_code(404);
    exit;
}

session_write_close();
header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($abs));
header('Cache-Control: private, max-age=86400');
header('X-Content-Type-Options: nosniff');
readfile($abs);
