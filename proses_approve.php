<?php
/**
 * Approve / Reject checksheet (AJAX, JSON).
 *
 * Role approval diambil dari JABATAN akun yang login (bukan dari parameter browser),
 * jadi tidak bisa dipalsukan. Urutan wajib: Foreman -> Supervisor -> Manager.
 * Satu level hanya bisa memproses satu kali per checksheet (UNIQUE checksheet_id + role).
 */
require_once __DIR__ . '/checksheet_helper.php';

$akun = wajib_login_json();

function jawab($status, $message, $extra = []) {
    echo json_encode(['status' => $status, 'message' => $message] + $extra);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') jawab('error', 'Metode tidak valid.');
if (!csrf_cek($_POST['csrf_token'] ?? '')) jawab('error', 'Sesi formulir kedaluwarsa. Muat ulang halaman.');

$action = (string)($_POST['action'] ?? '');
$id     = (int)($_POST['id'] ?? 0);
$alasan = trim((string)($_POST['reason'] ?? ''));
$role   = role_approval_saya();

if (!in_array($action, ['approve', 'reject'], true)) jawab('error', 'Aksi tidak dikenal.');
if (!$role) jawab('error', 'Jabatan Anda tidak punya level approval.');
if ($action === 'reject' && $alasan === '') jawab('error', 'Alasan reject wajib diisi.');
if (mb_strlen($alasan) > 1000) jawab('error', 'Alasan reject maksimal 1000 karakter.');

mysqli_begin_transaction($koneksi);
try {
    // Kunci baris checksheet supaya dua approver tidak memproses bersamaan
    $stmt = mysqli_prepare($koneksi, "SELECT id FROM checksheet_data WHERE id = ? FOR UPDATE");
    mysqli_stmt_bind_param($stmt, 'i', $id);
    mysqli_stmt_execute($stmt);
    $ada = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    if (!$ada) {
        mysqli_rollback($koneksi);
        jawab('error', 'Data checksheet tidak ditemukan.');
    }

    $apv = ambil_approvals($koneksi, [$id])[$id] ?? [];
    [$boleh, $kenapa] = boleh_proses($role, $apv);
    if (!$boleh) {
        mysqli_rollback($koneksi);
        jawab('error', $kenapa);
    }

    $status  = $action === 'approve' ? 'approved' : 'rejected';
    $catatan = $action === 'reject' ? $alasan : null;
    $nama    = $akun['nama_lengkap'];
    $nik     = $akun['nik'];
    $stmt = mysqli_prepare($koneksi,
        "INSERT INTO approvals (checksheet_id, role, approved_by, approved_by_nik, status, rejection_note)
         VALUES (?, ?, ?, ?, ?, ?)");
    mysqli_stmt_bind_param($stmt, 'isssss', $id, $role, $nama, $nik, $status, $catatan);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    mysqli_commit($koneksi);
} catch (mysqli_sql_exception $ex) {
    mysqli_rollback($koneksi);
    if ((int)$ex->getCode() === 1062) jawab('error', 'Level ' . $role . ' sudah memproses data ini.');
    error_log('[QC YTG approve] ' . $ex->getMessage());
    jawab('error', 'Gagal menyimpan approval.');
}

// Notifikasi email (gagal kirim tidak membatalkan approval)
$email = '';
try {
    require_once __DIR__ . '/kirim_notif_email.php';
    $email = notifApprovalChecksheet($koneksi, $action, $role, $id, $akun['nama_lengkap'], $alasan);
} catch (Throwable $t) {
    error_log('[QC YTG approve] notifikasi gagal: ' . $t->getMessage());
}

jawab('ok', $action === 'approve' ? 'Data berhasil di-approve.' : 'Data berhasil di-reject.', ['role' => $role, 'email' => $email]);
