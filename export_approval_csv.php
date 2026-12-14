<?php
/**
 * Export data checksheet + status approval (sesuai filter di dashboard).
 *   format=csv  -> CSV (UTF-8 BOM, pemisah koma — sama dengan QC Product)
 *   format=xlsx -> Excel asli (.xlsx)
 * Hanya untuk approver (Foreman / Supervisor / Manager) dan Admin/Superadmin.
 */
require_once __DIR__ . '/checksheet_helper.php';

wajib_login();
$hak = hak_saya();
if (!$hak['export']) {
    http_response_code(403);
    die('Akses ditolak.');
}

$format = ($_GET['format'] ?? 'csv') === 'xlsx' ? 'xlsx' : 'csv';
$f = filter_approval($_GET, $hak['role_approval']);

$rows = mysqli_fetch_all(query_param($koneksi,
    "SELECT c.*,
            (SELECT COUNT(*) FROM checksheet_checklist k WHERE k.cs_id = c.id AND k.result = 'OK')     AS jml_ok,
            (SELECT COUNT(*) FROM checksheet_checklist k WHERE k.cs_id = c.id AND k.result = 'NG')     AS jml_ng,
            (SELECT COUNT(*) FROM checksheet_checklist k WHERE k.cs_id = c.id AND k.result = 'Rework') AS jml_rework,
            (SELECT COUNT(*) FROM checksheet_checklist k WHERE k.cs_id = c.id AND k.result = '-')      AS jml_na,
            (SELECT GROUP_CONCAT(CONCAT(k.item_name, IF(k.repair_note IS NULL OR k.repair_note = '', '', CONCAT(' (', k.repair_note, ')'))) SEPARATOR '; ')
               FROM checksheet_checklist k WHERE k.cs_id = c.id AND k.result IN ('NG', 'Rework')) AS item_masalah
       FROM checksheet_data c {$f['sql']}
      ORDER BY c.id DESC", $f['types'], $f['params']), MYSQLI_ASSOC);
$apv = ambil_approvals($koneksi, array_column($rows, 'id'));

$header = ['No', 'Tgl Inspect', 'Model', 'Engine Model', 'Engine No.', 'Generator No.', 'Frame No.', 'Voltage',
           'Frequency', 'Destination', 'Operator', 'OK', 'NG', 'Rework', 'N/A', 'Item NG / Rework'];
foreach (array_keys(LEVEL_APPROVAL) as $role) {
    array_push($header, $role, $role . ' Oleh', $role . ' Waktu');
}
array_push($header, 'Status Akhir', 'Alasan Reject', 'Pernah Rework', 'Rework Oleh', 'Remarks', 'Disubmit');

$data = [];
$no = 0;
foreach ($rows as $r) {
    $a = $apv[(int)$r['id']] ?? [];
    $s = status_checksheet($a);
    $baris = [++$no, date('d/m/Y', strtotime($r['inspect_date'])), $r['model'], $r['engine_model'], $r['engine_no'],
              $r['generator_no'], $r['frame_no'], $r['voltage'], $r['frequency'], $r['destination'], $r['operator_name'],
              (int)$r['jml_ok'], (int)$r['jml_ng'], (int)$r['jml_rework'], (int)$r['jml_na'], (string)$r['item_masalah']];
    foreach (array_keys(LEVEL_APPROVAL) as $role) {
        $x = $a[$role] ?? null;
        array_push($baris,
            $x ? ucfirst($x['status']) : ($s['next'] === $role ? 'Menunggu' : '-'),
            $x['approved_by'] ?? '',
            !empty($x['created_at']) ? date('d/m/Y H:i', strtotime($x['created_at'])) : '');
    }
    array_push($baris, $s['final'], $s['reject']['rejection_note'] ?? '', (int)$r['is_reworked'] === 1 ? 'Ya' : 'Tidak',
               (string)$r['reworked_by'], (string)$r['noted'], date('d/m/Y H:i', strtotime($r['created_at'])));
    $data[] = $baris;
}

$nama = 'Approval_QC_YTG_' . date('Ymd_His');

if ($format === 'xlsx') {
    require_once __DIR__ . '/xlsx_helper.php';
    xlsxKirim($nama . '.xlsx', ['Checksheet' => array_merge([array_map('xb', $header)], $data)]);
}

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $nama . '.csv"');
header('Cache-Control: max-age=0');
$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF");      // BOM supaya Excel membaca UTF-8
fputcsv($out, $header);
foreach ($data as $baris) {
    // Cegah formula injection di Excel (sel yang diawali = + - @). Tanda "-" saja dibiarkan (bukan formula).
    $baris = array_map(fn($v) => is_string($v) && $v !== '' && $v !== '-' && strpbrk($v[0], '=+-@') !== false ? "'" . $v : $v, $baris);
    fputcsv($out, $baris);
}
fclose($out);
