<?php
/**
 * Download PDF satu checksheet (wajib login). Checksheet yang belum approved lengkap
 * tetap bisa diunduh, tapi diberi watermark supaya tidak dikira dokumen final.
 */
require_once __DIR__ . '/pdf_helper.php';

wajib_login();
$id = (int)($_GET['id'] ?? 0);

$stmt = mysqli_prepare($koneksi, "SELECT * FROM checksheet_data WHERE id = ?");
mysqli_stmt_bind_param($stmt, 'i', $id);
mysqli_stmt_execute($stmt);
$row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
mysqli_stmt_close($stmt);
if (!$row) {
    http_response_code(404);
    die('Data checksheet tidak ditemukan.');
}
session_write_close();

$hasil = pdf_html_checksheet($koneksi, $row);
$mpdf  = buat_mpdf();
$mpdf->SetTitle('Final Check Sheet Generator Set - ' . $row['engine_no']);
if ($hasil['final'] !== 'Approved') {
    $mpdf->SetWatermarkText($hasil['final'] === 'Rejected' ? 'REJECTED' : 'BELUM APPROVED', 0.08);
    $mpdf->showWatermarkText = true;
}
$mpdf->WriteHTML($hasil['html'], \Mpdf\HTMLParserMode::HTML_BODY);
$mpdf->Output('Checksheet_' . nama_file_aman($row['engine_no']) . '_' . $id . '.pdf', 'I');
