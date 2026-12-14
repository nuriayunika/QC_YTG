<?php
/**
 * Pembuat PDF checksheet (mPDF) — dipakai download_pdf.php dan batch_pdf.php.
 * Layout mengikuti PDF lama QC YTG: header, info, checklist 2 kolom per kategori,
 * kartu approval Foreman / Supervisor / Manager, lalu halaman foto dokumentasi.
 */
require_once __DIR__ . '/checksheet_helper.php';
require_once __DIR__ . '/vendor/autoload.php';

function pdf_css() {
    return '
    body, div, span, table, td, th, h1, h2 { font-family: dejavusanscondensed; }
    body { color: #222; font-size: 8pt; }
    .header-table { width:100%; border-collapse:collapse; margin-bottom:4px; }
    .header-title { text-align:center; vertical-align:middle; }
    .header-title h1 { font-size:14pt; font-weight:bold; color:#7B1D1D; letter-spacing:1px; margin:0; }
    .header-title h2 { font-size:9pt; font-weight:normal; color:#555; margin:2px 0 0; }
    .header-right { width:130px; text-align:right; vertical-align:top; font-size:7.5pt; color:#888; }
    .logo-box { width:62px; height:38px; background:#f5e6e6; border:1px solid #ddd; font-size:7pt; color:#7B1D1D; text-align:center; font-weight:bold; }
    .divider { border:none; border-top:2px solid #7B1D1D; margin:3px 0; }
    .info-table { width:100%; border-collapse:collapse; margin-bottom:4px; }
    .info-table td { padding:1.5px 5px; font-size:8pt; vertical-align:top; border:0.5px solid #e3e3e3; }
    .info-label { color:#7B1D1D; font-weight:bold; background:#fdf5f5; width:95px; }
    .section-title { background:#7B1D1D; color:#fff; font-weight:bold; font-size:8pt; padding:3px 8px; margin:4px 0 2px 0; letter-spacing:0.5px; }
    table.chk-table { width:100%; border-collapse:collapse; margin-bottom:4px; }
    table.chk-table th { background:#7B1D1D; color:#fff; font-size:7pt; padding:2px 5px; text-align:left; border:0.5px solid #5a1414; }
    table.chk-table td { padding:1px 5px; border:0.5px solid #ddd; font-size:7pt; vertical-align:middle; line-height:1.05; }
    td.cat { background:#f5e6e6; color:#5a1414; font-weight:bold; font-size:7.5pt; }
    .r-OK { color:#198754; font-weight:bold; }
    .r-NG { color:#dc3545; font-weight:bold; }
    .r-Rework { color:#b7791f; font-weight:bold; }
    .r-na { color:#6b7280; font-weight:bold; }
    table.note-table { width:100%; border-collapse:collapse; margin-bottom:4px; }
    table.note-table td, table.note-table th { border:0.5px solid #ddd; padding:2px 5px; font-size:7.5pt; }
    table.note-table th { background:#f5e6e6; color:#5a1414; text-align:left; }
    .pdf-footer { text-align:center; font-size:7pt; color:#aaa; margin-top:6px; border-top:0.5px solid #eee; padding-top:3px; }
    ';
}

function pdf_e($s) {
    return htmlspecialchars((string)($s ?? ''), ENT_QUOTES, 'UTF-8');
}

function pdf_val($row, $key) {
    return isset($row[$key]) && $row[$key] !== '' && $row[$key] !== null ? pdf_e($row[$key]) : '-';
}

function pdf_kartu_approval($role, $apv, $menunggu) {
    if ($apv && $apv['status'] === 'approved') {
        $st = '<div style="color:#198754;font-weight:bold;font-size:9pt;">&#10003; APPROVED</div>';
    } elseif ($apv && $apv['status'] === 'rejected') {
        $st = '<div style="color:#dc3545;font-weight:bold;font-size:9pt;">&#10007; REJECTED</div>';
    } else {
        $st = '<div style="color:#b7791f;font-weight:bold;font-size:9pt;">' . ($menunggu ? 'MENUNGGU' : 'BELUM') . '</div>';
    }
    $nama  = $apv ? '<div style="color:#7B1D1D;font-weight:bold;font-size:9.5pt;margin:1px 0;">' . pdf_e($apv['approved_by']) . '</div>'
                  : '<div style="color:#ccc;font-size:9pt;margin:1px 0;">&mdash;</div>';
    $waktu = $apv && $apv['created_at'] ? '<div style="color:#888;font-size:7.5pt;margin-top:2px;">' . date('d/m/Y H:i', strtotime($apv['created_at'])) . '</div>' : '';
    $note  = $apv && $apv['status'] === 'rejected' && $apv['rejection_note'] ? '<div style="color:#dc3545;font-size:7pt;margin-top:2px;">' . pdf_e($apv['rejection_note']) . '</div>' : '';
    return '<td style="border:0.5px solid #ddd;padding:4px 6px;text-align:center;width:33%;vertical-align:top;">'
         . '<div style="color:#888;font-size:7.5pt;text-transform:uppercase;letter-spacing:0.5px;">' . pdf_e($role) . '</div>'
         . $nama . $st . $waktu . $note . '</td>';
}

/**
 * HTML body satu checksheet. $row = baris checksheet_data.
 * Mengembalikan ['html' => ..., 'final' => 'Approved'|'Pending'|'Rejected'].
 */
function pdf_html_checksheet($koneksi, array $row) {
    $id       = (int)$row['id'];
    $kategori = ambil_checklist_cs($koneksi, $id);
    $apv      = ambil_approvals($koneksi, [$id])[$id] ?? [];
    $status   = status_checksheet($apv);

    // Checklist dibagi dua kolom kurang lebih seimbang. Kalau satu kategori terpotong
    // ke kolom kanan, judulnya diulang dengan tanda "(lanjutan)".
    $total = 0;
    foreach ($kategori as $k) $total += count($k['items']);
    $setengah = (int)ceil($total / 2);
    $kol = ['kiri' => '', 'kanan' => ''];
    $jalan = 0;
    $masalah = [];
    foreach ($kategori as $k) {
        $judul = (int)$k['no'] . '. ' . pdf_e(strtoupper($k['name']));
        $kol_kategori = $jalan < $setengah ? 'kiri' : 'kanan';
        $kol[$kol_kategori] .= '<tr><td colspan="3" class="cat">' . $judul . '</td></tr>';
        foreach ($k['items'] as $it) {
            $r   = (string)$it['result'];
            $cls = $r === '-' ? 'r-na' : 'r-' . preg_replace('/[^A-Za-z]/', '', $r);
            $sisi = $jalan < $setengah ? 'kiri' : 'kanan';
            if ($sisi !== $kol_kategori) {
                $kol[$sisi] .= '<tr><td colspan="3" class="cat">' . $judul . ' <span style="font-weight:normal;">(lanjutan)</span></td></tr>';
                $kol_kategori = $sisi;
            }
            $kol[$sisi] .= '<tr><td style="text-align:center;width:28px;">' . (int)$k['no'] . '.' . (int)$it['order'] . '</td>'
                      . '<td>' . pdf_e($it['label']) . '</td>'
                      . '<td style="text-align:center;width:52px;"><span class="' . $cls . '">' . ($r === '' ? '(kosong)' : pdf_e($r)) . '</span></td></tr>';
            if (in_array($r, ['NG', 'Rework'], true) || ($it['repair_note'] ?? '') !== '') $masalah[] = [$k, $it];
            $jalan++;
        }
    }

    $tgl = date('d/m/Y', strtotime($row['inspect_date']));
    $h  = '<table class="header-table"><tr>'
        . '<td style="width:130px;"><div class="logo-box"><br>QC YTG</div></td>'
        . '<td class="header-title"><h1>FINAL CHECK SHEET GENERATOR SET</h1><h2>Quality Control &mdash; Factory Assembly Checksheet</h2></td>'
        . '<td class="header-right">No. ' . $id . '<br>Dicetak ' . date('d/m/Y H:i') . '</td>'
        . '</tr></table><hr class="divider">';

    $h .= '<table class="info-table">'
        . '<tr><td class="info-label">Date of Report</td><td>' . $tgl . '</td><td class="info-label">Model</td><td>' . pdf_val($row, 'model') . '</td>'
        . '<td class="info-label">Voltage</td><td>' . pdf_val($row, 'voltage') . '</td><td class="info-label">Frequency</td><td>' . pdf_val($row, 'frequency') . '</td></tr>'
        . '<tr><td class="info-label">Destination</td><td>' . pdf_val($row, 'destination') . '</td><td class="info-label">Engine Model</td><td>' . pdf_val($row, 'engine_model') . '</td>'
        . '<td class="info-label">Engine No.</td><td><b>' . pdf_val($row, 'engine_no') . '</b></td><td class="info-label">Generator No.</td><td>' . pdf_val($row, 'generator_no') . '</td></tr>'
        . '<tr><td class="info-label">Frame No.</td><td>' . pdf_val($row, 'frame_no') . '</td><td class="info-label">Operator</td><td>' . pdf_val($row, 'operator_name') . '</td>'
        . '<td class="info-label">Remarks</td><td colspan="3">' . (!empty($row['noted']) ? nl2br(pdf_e($row['noted'])) : '-') . '</td></tr>'
        . '</table>';

    $h .= '<div class="section-title">CHECKLIST PEMERIKSAAN</div>'
        . '<table style="width:100%;border-collapse:collapse;"><tr>'
        . '<td style="width:50%;vertical-align:top;padding-right:4px;"><table class="chk-table"><thead><tr><th style="width:28px;">#</th><th>Item</th><th style="width:52px;">Hasil</th></tr></thead><tbody>' . $kol['kiri'] . '</tbody></table></td>'
        . '<td style="width:50%;vertical-align:top;padding-left:4px;"><table class="chk-table"><thead><tr><th style="width:28px;">#</th><th>Item</th><th style="width:52px;">Hasil</th></tr></thead><tbody>' . $kol['kanan'] . '</tbody></table></td>'
        . '</tr></table>';

    if ($masalah) {
        $h .= '<div class="section-title">CATATAN ITEM NG / REWORK</div><table class="note-table"><tr><th style="width:40px;">#</th><th style="width:35%;">Item</th><th style="width:60px;">Hasil</th><th>Catatan</th></tr>';
        foreach ($masalah as [$k, $it]) {
            $h .= '<tr><td>' . (int)$k['no'] . '.' . (int)$it['order'] . '</td><td>' . pdf_e($it['label']) . '</td><td>' . pdf_e($it['result']) . '</td><td>' . pdf_e($it['repair_note'] ?: '-') . '</td></tr>';
        }
        $h .= '</table>';
    }
    if ((int)$row['is_reworked'] === 1) {
        $h .= '<div style="font-size:7.5pt;color:#b7791f;margin:2px 0;">Data ini pernah di-rework oleh ' . pdf_e($row['reworked_by'] ?: '-')
            . ($row['reworked_at'] ? ' pada ' . date('d/m/Y H:i', strtotime($row['reworked_at'])) : '') . '.</div>';
    }

    $h .= '<table style="width:100%;border-collapse:collapse;margin-top:6px;"><tr>';
    foreach (array_keys(LEVEL_APPROVAL) as $role) {
        $h .= pdf_kartu_approval($role, $apv[$role] ?? null, $status['next'] === $role);
    }
    $h .= '</tr></table>';

    // Halaman foto
    $foto = [];
    for ($n = 1; $n <= JUMLAH_FOTO; $n++) {
        $abs = path_foto($row['foto_' . $n] ?? '');
        if ($abs) $foto[$n] = str_replace('\\', '/', $abs);
    }
    if ($foto) {
        $h .= '<pagebreak /><div class="section-title">FOTO DOKUMENTASI &mdash; Engine No. ' . pdf_e($row['engine_no']) . '</div>'
            . '<table style="width:100%;border-collapse:collapse;"><tr>';
        $i = 0;
        foreach ($foto as $n => $path) {
            if ($i > 0 && $i % 3 === 0) $h .= '</tr><tr>';
            $h .= '<td style="text-align:center;padding:5px;width:33%;vertical-align:top;">'
                . '<img src="' . pdf_e($path) . '" style="max-width:100%;height:200px;border:1px solid #ddd;">'
                . '<div style="font-size:7.5pt;color:#888;margin-top:3px;">Foto ' . $n . '</div></td>';
            $i++;
        }
        $h .= '</tr></table>';
    }

    $h .= '<div class="pdf-footer">Dokumen ini digenerate otomatis oleh sistem QC YTG &mdash; ' . date('d/m/Y H:i:s') . '</div>';
    return ['html' => $h, 'final' => $status['final']];
}

function buat_mpdf() {
    @ini_set('pcre.backtrack_limit', '50000000');
    $tmp = sys_get_temp_dir() . '/mpdf';
    if (!is_dir($tmp)) @mkdir($tmp, 0777, true);
    $mpdf = new \Mpdf\Mpdf([
        'mode'          => 'utf-8',
        'format'        => 'A4-L',
        'margin_top'    => 10,
        'margin_bottom' => 10,
        'margin_left'   => 10,
        'margin_right'  => 10,
        'tempDir'       => $tmp,
        'default_font'  => 'dejavusanscondensed',
    ]);
    $mpdf->img_dpi = 96;
    $mpdf->WriteHTML(pdf_css(), \Mpdf\HTMLParserMode::HEADER_CSS);
    return $mpdf;
}

function nama_file_aman($s) {
    $s = preg_replace('/[^A-Za-z0-9_-]+/', '_', (string)$s);
    return trim($s, '_') ?: 'data';
}
