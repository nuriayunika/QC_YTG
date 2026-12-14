<?php
/**
 * Detail satu checksheet (header, checklist per kategori, foto, riwayat approval) untuk
 * modal Detail / Review di dashboard dan untuk memuat data saat Rework.
 */
require_once __DIR__ . '/checksheet_helper.php';

wajib_login_json();
$id = (int)($_GET['id'] ?? 0);

$stmt = mysqli_prepare($koneksi, "SELECT * FROM checksheet_data WHERE id = ?");
mysqli_stmt_bind_param($stmt, 'i', $id);
mysqli_stmt_execute($stmt);
$row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
mysqli_stmt_close($stmt);
if (!$row) {
    echo json_encode(['status' => 'error', 'message' => 'Data tidak ditemukan.']);
    exit;
}

$foto = [];
for ($n = 1; $n <= JUMLAH_FOTO; $n++) {
    $foto[] = ['n' => $n, 'url' => url_foto($id, $n, $row['foto_' . $n])];
    unset($row['foto_' . $n]);   // path di server tidak perlu dikirim
}

$apv    = ambil_approvals($koneksi, [$id])[$id] ?? [];
$status = status_checksheet($apv);
$riwayat = [];
foreach (array_keys(LEVEL_APPROVAL) as $role) {
    $a = $apv[$role] ?? null;
    $riwayat[] = [
        'role'   => $role,
        'status' => $a['status'] ?? 'pending',
        'oleh'   => $a['approved_by'] ?? '',
        'waktu'  => !empty($a['created_at']) ? date('d/m/Y H:i', strtotime($a['created_at'])) : '',
        'catatan'=> $a['rejection_note'] ?? '',
    ];
}

$row['inspect_date_fmt'] = date('d/m/Y', strtotime($row['inspect_date']));
$row['created_at_fmt']   = date('d/m/Y H:i', strtotime($row['created_at']));
$row['reworked_at_fmt']  = $row['reworked_at'] ? date('d/m/Y H:i', strtotime($row['reworked_at'])) : '';

echo json_encode([
    'status'    => 'ok',
    'row'       => $row,
    'checklist' => ambil_checklist_cs($koneksi, $id),
    'foto'      => $foto,
    'approvals' => $riwayat,
    'final'     => $status['final'],
    'next'      => $status['next'],
]);
