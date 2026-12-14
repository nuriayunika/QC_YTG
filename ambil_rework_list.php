<?php
/**
 * Daftar checksheet yang direject dan menunggu rework operator.
 * Begitu di-rework, baris approvals-nya dihapus, jadi otomatis hilang dari daftar ini.
 */
require_once __DIR__ . '/checksheet_helper.php';

$akun = wajib_login_json();
if ($akun['jabatan'] !== 'operator') {
    echo json_encode(['status' => 'ok', 'list' => []]);
    exit;
}

$q = mysqli_query($koneksi,
    "SELECT c.id, c.engine_no, c.model, c.engine_model, c.generator_no, c.inspect_date, c.operator_name,
            a.rejection_note, a.role AS rejected_role, a.approved_by AS rejected_by, a.created_at AS rejected_at
       FROM checksheet_data c
       JOIN approvals a ON a.checksheet_id = c.id AND a.status = 'rejected'
      ORDER BY a.created_at DESC");

$list = [];
while ($r = mysqli_fetch_assoc($q)) {
    $list[] = [
        'id'             => (int)$r['id'],
        'engine_no'      => $r['engine_no'],
        'model'          => $r['model'],
        'engine_model'   => $r['engine_model'],
        'generator_no'   => $r['generator_no'],
        'operator_name'  => $r['operator_name'],
        'tgl'            => date('d/m/Y', strtotime($r['inspect_date'])),
        'rejection_note' => $r['rejection_note'],
        'rejected_by'    => $r['rejected_role'] . ($r['rejected_by'] ? ' (' . $r['rejected_by'] . ')' : ''),
        'rejected_at'    => $r['rejected_at'] ? date('d/m/Y H:i', strtotime($r['rejected_at'])) : '',
    ];
}
echo json_encode(['status' => 'ok', 'list' => $list]);
