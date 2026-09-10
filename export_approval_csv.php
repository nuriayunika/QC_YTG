<?php
require 'auth.php';
require_role(['foreman', 'supervisor', 'manager']);

// ---- Ambil filter dari query string ----
$models    = array_filter((array) ($_GET['model'] ?? []));
$operators = array_filter((array) ($_GET['operator'] ?? []));
$engineNo  = trim($_GET['engine_no'] ?? '');
$dateFrom  = trim($_GET['date_from'] ?? '');
$dateTo    = trim($_GET['date_to'] ?? '');
$status    = $_GET['status'] ?? '';

$where = [];
$params = [];

if (count($models) > 0) {
    $ph = [];
    foreach ($models as $i => $m) { $ph[] = ":model$i"; $params[":model$i"] = $m; }
    $where[] = "model IN (" . implode(',', $ph) . ")";
}
if (count($operators) > 0) {
    $ph = [];
    foreach ($operators as $i => $o) { $ph[] = ":op$i"; $params[":op$i"] = $o; }
    $where[] = "created_by_name IN (" . implode(',', $ph) . ")";
}
if ($engineNo !== '') {
    $where[] = "engine_no LIKE :engine_no";
    $params[':engine_no'] = '%' . $engineNo . '%';
}
if ($dateFrom !== '') {
    $where[] = "tanggal >= :date_from";
    $params[':date_from'] = $dateFrom;
}
if ($dateTo !== '') {
    $where[] = "tanggal <= :date_to";
    $params[':date_to'] = $dateTo;
}
if ($status === 'mine') {
    $myRole = $current_user['role'];
    if ($myRole === 'foreman') $where[] = "foreman_status = 'pending'";
    elseif ($myRole === 'supervisor') $where[] = "foreman_status='approved' AND supervisor_status='pending'";
    elseif ($myRole === 'manager') $where[] = "supervisor_status='approved' AND manager_status='pending'";
} elseif ($status === 'rejected') {
    $where[] = "(foreman_status='rejected' OR supervisor_status='rejected' OR manager_status='rejected')";
} elseif ($status === 'done') {
    $where[] = "manager_status = 'approved'";
}

$sql = "SELECT * FROM checksheet_results";
if (!empty($where)) $sql .= " WHERE " . implode(' AND ', $where);
$sql .= " ORDER BY created_at DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

function statusText($status, $by, $at) {
    if ($status === 'approved') return 'Approved' . ($by ? " ($by, " . date('d/m/y H:i', strtotime($at)) . ')' : '');
    if ($status === 'rejected') return 'Rejected' . ($by ? " ($by)" : '');
    return 'Pending';
}

$filename = 'Approval_Checksheet_' . date('Ymd_His') . '.csv';
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');

$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF"); // BOM biar karakter khusus kebaca bener di Excel

fputcsv($out, ['Tanggal', 'Model', 'Operator', 'Engine No.', 'Generator No.', 'Foreman', 'Supervisor', 'Manager', 'Status Akhir']);

foreach ($rows as $r) {
    $anyRejected = in_array('rejected', [$r['foreman_status'], $r['supervisor_status'], $r['manager_status']]);
    $allApproved = $r['foreman_status'] === 'approved' && $r['supervisor_status'] === 'approved' && $r['manager_status'] === 'approved';
    $finalStatus = $anyRejected ? 'Rejected' : ($allApproved ? 'Approved' : 'Pending');

    fputcsv($out, [
        $r['tanggal'],
        $r['model'],
        $r['created_by_name'] ?: '-',
        $r['engine_no'],
        $r['generator_no'],
        statusText($r['foreman_status'], $r['foreman_by'], $r['foreman_at']),
        statusText($r['supervisor_status'], $r['supervisor_by'], $r['supervisor_at']),
        statusText($r['manager_status'], $r['manager_by'], $r['manager_at']),
        $finalStatus,
    ]);
}

fclose($out);