<?php
// Contoh koneksi.php QC YTG.
// Salin menjadi koneksi.php lalu isi nilainya di server. JANGAN commit koneksi.php ke Git.
date_default_timezone_set('Asia/Jakarta');

$host = "localhost";
$user = "root";
$pass = "";
$db   = "db_qc_ytg";

$koneksi = mysqli_connect($host, $user, $pass, $db);

if (!$koneksi) {
    die("Koneksi ke database gagal: " . mysqli_connect_error());
}
mysqli_set_charset($koneksi, 'utf8mb4');
