<?php
/**
 * Helper data checksheet QC YTG: master, status approval, filter dashboard & foto.
 * Dipakai index.php, simpan_checksheet.php, proses_approve.php, export, PDF.
 */
require_once __DIR__ . '/auth.php';

const PILIHAN_VOLTAGE   = ['110V / 220V', '127V / 220V', '220V / 380V'];
const PILIHAN_FREQUENCY = ['50Hz', '60Hz'];
const JUMLAH_FOTO       = 5;
const FOTO_DIR          = 'uploads/checksheet';   // relatif ke folder aplikasi
const FOTO_MAKS_BYTE    = 15 * 1024 * 1024;      // 15 MB per foto sebelum dikompres

// Hasil checklist yang boleh dipilih operator. "Rework" hanya saat memperbaiki data yang direject.
const HASIL_INPUT  = ['OK', 'NG', '-'];
const HASIL_REWORK = ['OK', 'NG', 'Rework', '-'];

/** Daftar model: [model_name => engine_model]. */
function ambil_models($koneksi) {
    $out = [];
    $q = mysqli_query($koneksi, "SELECT model_name, engine_model FROM models ORDER BY model_name");
    while ($r = mysqli_fetch_assoc($q)) $out[$r['model_name']] = $r['engine_model'];
    return $out;
}

/**
 * Master checklist dikelompokkan per kategori:
 * [ ['no'=>1, 'name'=>'Welding', 'items'=>[ ['code'=>'1-1','order'=>1,'label'=>'Common Bed'], ...]], ... ]
 */
function ambil_master_checklist($koneksi) {
    $kat = [];
    $q = mysqli_query($koneksi,
        "SELECT item_code, category_no, category_name, item_order, item_label
           FROM checklist_master ORDER BY category_no, item_order");
    while ($r = mysqli_fetch_assoc($q)) {
        $no = (int)$r['category_no'];
        if (!isset($kat[$no])) $kat[$no] = ['no' => $no, 'name' => $r['category_name'], 'items' => []];
        $kat[$no]['items'][] = ['code' => $r['item_code'], 'order' => (int)$r['item_order'], 'label' => $r['item_label']];
    }
    return array_values($kat);
}

/** Checklist tersimpan milik satu checksheet, dikelompokkan seperti ambil_master_checklist(). */
function ambil_checklist_cs($koneksi, $cs_id) {
    $stmt = mysqli_prepare($koneksi,
        "SELECT item_code, category_no, category_name, item_order, item_name, result, repair_note
           FROM checksheet_checklist WHERE cs_id = ? ORDER BY category_no, item_order, id");
    mysqli_stmt_bind_param($stmt, 'i', $cs_id);
    mysqli_stmt_execute($stmt);
    $q = mysqli_stmt_get_result($stmt);
    $kat = [];
    while ($r = mysqli_fetch_assoc($q)) {
        $no = (int)$r['category_no'];
        if (!isset($kat[$no])) $kat[$no] = ['no' => $no, 'name' => $r['category_name'], 'items' => []];
        $kat[$no]['items'][] = [
            'code' => $r['item_code'], 'order' => (int)$r['item_order'], 'label' => $r['item_name'],
            'result' => $r['result'], 'repair_note' => $r['repair_note'],
        ];
    }
    mysqli_stmt_close($stmt);
    return array_values($kat);
}

/** Baris approvals untuk banyak checksheet sekaligus: [cs_id => [role => row]]. */
function ambil_approvals($koneksi, array $ids) {
    $ids = array_values(array_unique(array_map('intval', $ids)));
    if (!$ids) return [];
    $out = [];
    $q = mysqli_query($koneksi,
        "SELECT checksheet_id, role, approved_by, approved_by_nik, status, rejection_note, created_at
           FROM approvals WHERE checksheet_id IN (" . implode(',', $ids) . ") ORDER BY id");
    while ($r = mysqli_fetch_assoc($q)) $out[(int)$r['checksheet_id']][$r['role']] = $r;
    return $out;
}

/**
 * Ringkasan status dari baris approvals satu checksheet:
 *   levels   : [role => 'approved'|'rejected'|'pending']
 *   final    : 'Approved' | 'Rejected' | 'Pending'
 *   reject   : baris approvals yang reject (atau null)
 *   next     : role yang sedang ditunggu (atau null kalau selesai / rejected)
 */
function status_checksheet(array $apv) {
    $levels = [];
    $reject = null;
    $next   = null;
    foreach (array_keys(LEVEL_APPROVAL) as $role) {
        $st = $apv[$role]['status'] ?? 'pending';
        $levels[$role] = $st;
        if ($st === 'rejected' && !$reject) $reject = $apv[$role];
        if ($st === 'pending' && $next === null) $next = $role;
    }
    if ($reject) {
        $final = 'Rejected';
        $next  = null;
    } elseif ($next === null) {
        $final = 'Approved';
    } else {
        $final = 'Pending';
    }
    return ['levels' => $levels, 'final' => $final, 'reject' => $reject, 'next' => $next];
}

/**
 * Bisakah $role memproses (approve/reject) checksheet dengan approvals $apv sekarang?
 * Mengembalikan [bool, alasan_kalau_tidak].
 */
function boleh_proses($role, array $apv) {
    if (!$role || !isset(LEVEL_APPROVAL[$role])) return [false, 'Jabatan Anda tidak punya level approval.'];
    $s = status_checksheet($apv);
    if ($s['final'] === 'Rejected') return [false, 'Data ini sudah direject dan menunggu rework operator.'];
    if ($s['levels'][$role] !== 'pending') return [false, 'Level ' . $role . ' sudah memproses data ini.'];
    if ($s['next'] !== $role) return [false, 'Masih menunggu approval ' . $s['next'] . '.'];
    return [true, ''];
}

/**
 * Bangun WHERE dashboard approval dari parameter GET (dipakai index.php & export).
 * Nama parameter: flt_engineno_cs, flt_model_cs[], flt_operator_cs[], flt_datefrom_cs,
 * flt_dateto_cs, flt_status_cs (saya|pending|approved|rejected).
 * Mengembalikan ['sql' => 'WHERE ...' atau '', 'types' => 'ss..', 'params' => [...], 'aktif' => bool, 'nilai' => [...]].
 */
function filter_approval(array $get, $role_saya = null) {
    $p = 'cs';
    $engine = trim((string)($get['flt_engineno_' . $p] ?? ''));
    $models = array_values(array_filter(array_map('strval', (array)($get['flt_model_' . $p] ?? [])), 'strlen'));
    $ops    = array_values(array_filter(array_map('strval', (array)($get['flt_operator_' . $p] ?? [])), 'strlen'));
    $dari   = trim((string)($get['flt_datefrom_' . $p] ?? ''));
    $sampai = trim((string)($get['flt_dateto_' . $p] ?? ''));
    $status = (string)($get['flt_status_' . $p] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dari))   $dari = '';
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $sampai)) $sampai = '';
    if (!in_array($status, ['saya', 'pending', 'approved', 'rejected'], true)) $status = '';
    if ($status === 'saya' && !isset(LEVEL_APPROVAL[(string)$role_saya])) $status = '';

    $w = []; $types = ''; $params = [];
    if ($engine !== '') { $w[] = 'c.engine_no LIKE ?'; $types .= 's'; $params[] = '%' . $engine . '%'; }
    if ($models) { $w[] = 'c.model IN (' . implode(',', array_fill(0, count($models), '?')) . ')'; $types .= str_repeat('s', count($models)); array_push($params, ...$models); }
    if ($ops)    { $w[] = 'c.operator_name IN (' . implode(',', array_fill(0, count($ops), '?')) . ')'; $types .= str_repeat('s', count($ops)); array_push($params, ...$ops); }
    if ($dari !== '')   { $w[] = 'c.inspect_date >= ?'; $types .= 's'; $params[] = $dari; }
    if ($sampai !== '') { $w[] = 'c.inspect_date <= ?'; $types .= 's'; $params[] = $sampai; }
    if ($status !== '') $w[] = sql_status($status, $role_saya);

    return [
        'sql'    => $w ? 'WHERE ' . implode(' AND ', $w) : '',
        'types'  => $types,
        'params' => $params,
        'aktif'  => (bool)$w,
        'nilai'  => compact('engine', 'models', 'ops', 'dari', 'sampai', 'status'),
    ];
}

/** Potongan SQL (alias tabel c = checksheet_data) untuk status turunan dari tabel approvals. */
function sql_status($status, $role_saya = null) {
    $adaReject = "EXISTS (SELECT 1 FROM approvals a WHERE a.checksheet_id = c.id AND a.status = 'rejected')";
    $jmlApprove = "(SELECT COUNT(*) FROM approvals a WHERE a.checksheet_id = c.id AND a.status = 'approved')";
    $total = count(LEVEL_APPROVAL);
    switch ($status) {
        case 'rejected': return $adaReject;
        case 'approved': return "($jmlApprove = $total)";
        case 'pending':  return "(NOT $adaReject AND $jmlApprove < $total)";
        case 'saya':
            // Menunggu saya: belum ada reject, level saya belum memproses, semua level sebelumnya sudah approve
            $urut = array_keys(LEVEL_APPROVAL);
            $idx  = array_search($role_saya, $urut, true);
            $sebelum = array_slice($urut, 0, (int)$idx);
            $role_sql = "'" . $role_saya . "'";   // nilai dari konstanta LEVEL_APPROVAL, aman
            $syarat = "NOT $adaReject AND NOT EXISTS (SELECT 1 FROM approvals a WHERE a.checksheet_id = c.id AND a.role = $role_sql)";
            if ($sebelum) {
                $in = "'" . implode("','", $sebelum) . "'";
                $syarat .= " AND (SELECT COUNT(*) FROM approvals a WHERE a.checksheet_id = c.id AND a.status = 'approved' AND a.role IN ($in)) = " . count($sebelum);
            }
            return "($syarat)";
    }
    return '1=1';
}

/** Jalankan query berparameter dan kembalikan mysqli_result. */
function query_param($koneksi, $sql, $types = '', array $params = []) {
    $stmt = mysqli_prepare($koneksi, $sql);
    if ($types !== '') mysqli_stmt_bind_param($stmt, $types, ...$params);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    mysqli_stmt_close($stmt);
    return $res;
}

/** Jumlah checksheet yang menunggu approval role tertentu (badge di navbar). */
function jumlah_menunggu($koneksi, $role) {
    if (!isset(LEVEL_APPROVAL[(string)$role])) return 0;
    $q = mysqli_query($koneksi, "SELECT COUNT(*) AS n FROM checksheet_data c WHERE " . sql_status('saya', $role));
    return (int)mysqli_fetch_assoc($q)['n'];
}

/** Path absolut foto ke-n sebuah checksheet (null kalau tidak ada / tidak valid). */
function path_foto($relatif) {
    $relatif = (string)$relatif;
    if ($relatif === '' || strpos($relatif, '..') !== false) return null;
    if (strpos(str_replace('\\', '/', $relatif), FOTO_DIR . '/') !== 0) return null;
    $abs = __DIR__ . '/' . $relatif;
    return is_file($abs) ? $abs : null;
}

/** URL foto lewat foto.php (wajib login), atau '' kalau tidak ada. */
function url_foto($cs_id, $n, $relatif) {
    if (!path_foto($relatif)) return '';
    return 'foto.php?id=' . (int)$cs_id . '&n=' . (int)$n . '&v=' . substr(md5((string)$relatif), 0, 8);
}

/**
 * Validasi file upload foto: harus gambar jpg/png/webp asli.
 * Mengembalikan pesan error atau '' kalau valid. File kosong = 'kosong'.
 */
function cek_upload_foto($file) {
    if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return 'kosong';
    if ($file['error'] !== UPLOAD_ERR_OK) {
        return in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
            ? 'ukuran file terlalu besar' : 'upload gagal (kode ' . (int)$file['error'] . ')';
    }
    if ($file['size'] > FOTO_MAKS_BYTE) return 'ukuran file lebih dari 15 MB';
    $info = @getimagesize($file['tmp_name']);
    if (!$info || !in_array($info['mime'] ?? '', ['image/jpeg', 'image/png', 'image/webp'], true)) {
        return 'file bukan gambar JPG/PNG/WEBP';
    }
    return '';
}

/** Simpan foto (resize + kompres). Mengembalikan path relatif yang disimpan di DB. */
function simpan_foto($file, $cs_id, $n) {
    require_once __DIR__ . '/image_helper.php';
    $dir = __DIR__ . '/' . FOTO_DIR;
    if (!is_dir($dir) && !mkdir($dir, 0775, true)) throw new RuntimeException('Folder upload tidak bisa dibuat.');
    $nama = sprintf('cs_%d_foto%d_%s.jpg', $cs_id, $n, bin2hex(random_bytes(6)));
    $hasil = resizeAndSaveImage($file['tmp_name'], $dir . '/' . $nama);
    if (!$hasil || !is_file($hasil)) throw new RuntimeException("Foto $n gagal disimpan.");
    return FOTO_DIR . '/' . basename($hasil);
}
