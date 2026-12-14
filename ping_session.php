<?php
// Dipanggil tiap 5 menit dari dashboard supaya sesi tidak habis selama form terbuka.
require_once __DIR__ . '/auth.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');
$ok = ($_SESSION['status'] ?? '') === 'login' && akses_saya(false);
echo json_encode(['status' => $ok ? 'ok' : 'expired']);
