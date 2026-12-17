<?php
/**
 * Batch Download PDF — gabungkan banyak checksheet jadi satu PDF.
 * Tampilan & alur sama dengan Batch PDF QC Product: kartu engine dikelompokkan per model,
 * tab model, cari, 50 per halaman, pilihan tersimpan di sessionStorage, dan peringatan
 * sebelum download. Hanya checksheet yang sudah APPROVED LENGKAP (sampai Manager) yang
 * dimasukkan ke PDF.
 * Akses: Supervisor, Manager, atau level Admin/Superadmin.
 */
require_once __DIR__ . '/pdf_helper.php';

$akun = wajib_login();
$hak  = hak_saya();
if (!$hak['batch_pdf']) {
    http_response_code(403);
    die('<div style="font-family:Arial;padding:40px;text-align:center;color:#1D4E79;">Akses ditolak. Batch PDF hanya untuk Supervisor, Manager, Admin, dan Superadmin.<br><br><a href="index.php">Kembali ke Dashboard</a></div>');
}

/** id yang dipilih (dari POST), dibersihkan. */
function id_terpilih() {
    $ids = array_map('intval', (array)($_POST['ids'] ?? []));
    return array_values(array_unique(array_filter($ids, fn($i) => $i > 0)));
}

/** [id => ['row' => ..., 'final' => ...]] untuk id yang ada di database. */
function ambil_terpilih($koneksi, array $ids) {
    if (!$ids) return [];
    $rows = mysqli_fetch_all(mysqli_query($koneksi,
        "SELECT * FROM checksheet_data WHERE id IN (" . implode(',', $ids) . ") ORDER BY model, engine_no"), MYSQLI_ASSOC);
    $apv = ambil_approvals($koneksi, array_column($rows, 'id'));
    $out = [];
    foreach ($rows as $r) {
        $out[(int)$r['id']] = ['row' => $r, 'final' => status_checksheet($apv[(int)$r['id']] ?? [])['final']];
    }
    return $out;
}

// ---- CEK APPROVAL SEBELUM DOWNLOAD (AJAX) ----
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'check_approval') {
    header('Content-Type: application/json');
    if (!csrf_cek($_POST['csrf_token'] ?? '')) {
        echo json_encode(['status' => 'error', 'message' => 'Sesi kedaluwarsa. Muat ulang halaman.']);
        exit;
    }
    $data = ambil_terpilih($koneksi, id_terpilih());
    $warnings = [];
    $siap = 0;
    foreach ($data as $d) {
        if ($d['final'] === 'Approved') { $siap++; continue; }
        $warnings[] = 'Engine <b>' . e($d['row']['engine_no']) . '</b> (' . e($d['row']['model']) . ') – status ' . e($d['final']) . ', tidak ikut di PDF';
    }
    echo json_encode(['status' => 'ok', 'warnings' => $warnings, 'siap' => $siap]);
    exit;
}

// ---- GENERATE PDF ----
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'download') {
    if (!csrf_cek($_POST['csrf_token'] ?? '')) die('Sesi kedaluwarsa. Kembali dan muat ulang halaman.');
    $data = array_filter(ambil_terpilih($koneksi, id_terpilih()), fn($d) => $d['final'] === 'Approved');
    if (!$data) die('<div style="font-family:Arial;padding:40px;text-align:center;color:#1D4E79;">Tidak ada checksheet yang sudah approved lengkap di pilihan Anda.<br><br><a href="batch_pdf.php">Kembali</a></div>');
    session_write_close();
    @set_time_limit(300);

    $mpdf = buat_mpdf();
    $mpdf->SetTitle('Batch Final Check Sheet Generator Set');
    $pertama = true;
    foreach ($data as $d) {
        if (!$pertama) $mpdf->AddPage('L');
        $pertama = false;
        $mpdf->WriteHTML(pdf_html_checksheet($koneksi, $d['row'])['html'], \Mpdf\HTMLParserMode::HTML_BODY);
    }
    $mpdf->Output('Batch_Checksheet_YTG_' . count($data) . '_engine_' . date('Ymd_His') . '.pdf', 'D');
    exit;
}

// ---- TAMPILAN ----
$search_q     = trim((string)($_GET['q'] ?? ''));
$active_model = (string)($_GET['model'] ?? '__all__');
$hanya_ok     = ($_GET['status'] ?? 'approved') !== 'semua';

$rows = mysqli_fetch_all(mysqli_query($koneksi,
    "SELECT id, model, engine_model, engine_no, generator_no, inspect_date FROM checksheet_data ORDER BY id DESC"), MYSQLI_ASSOC);
$apv = ambil_approvals($koneksi, array_column($rows, 'id'));

$semua = [];
foreach ($rows as $r) {
    $r['final'] = status_checksheet($apv[(int)$r['id']] ?? [])['final'];
    if ($hanya_ok && $r['final'] !== 'Approved') continue;
    if ($search_q !== '') {
        $hay = strtolower($r['engine_no'] . ' ' . $r['model'] . ' ' . $r['engine_model'] . ' ' . $r['generator_no']);
        if (strpos($hay, strtolower($search_q)) === false) continue;
    }
    $semua[$r['model'] ?: '(Tanpa Model)'][] = $r;
}
ksort($semua, SORT_NATURAL);
$jumlah_per_model = array_map('count', $semua);
$total_semua = array_sum($jumlah_per_model);

$tampil = $active_model === '__all__' ? $semua : (isset($semua[$active_model]) ? [$active_model => $semua[$active_model]] : []);
$flat = [];
foreach ($tampil as $m => $list) foreach ($list as $r) { $r['_grup'] = $m; $flat[] = $r; }

$per_page = 50;
$total    = count($flat);
$pages    = max(1, (int)ceil($total / $per_page));
$page     = max(1, min($pages, (int)($_GET['epage'] ?? 1)));
$offset   = ($page - 1) * $per_page;
$grup_halaman = [];
foreach (array_slice($flat, $offset, $per_page) as $r) $grup_halaman[$r['_grup']][] = $r;

function qs(array $ubah) {
    global $search_q, $active_model, $hanya_ok;
    $p = array_merge(['q' => $search_q, 'model' => $active_model, 'status' => $hanya_ok ? '' : 'semua'], $ubah);
    $p = array_filter($p, fn($v) => $v !== '' && $v !== '__all__' && $v !== 1 && $v !== null);
    return 'batch_pdf.php' . ($p ? '?' . http_build_query($p) : '');
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Batch Download PDF - <?php echo e(NAMA_APLIKASI); ?></title>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<link rel="stylesheet" href="<?php echo aset('tema.css'); ?>">
<link rel="icon" type="image/svg+xml" href="<?php echo aset('ikon.svg'); ?>">
<style>
    body { background:var(--latar); font-family:'Segoe UI',sans-serif; }
    .top-navbar { padding:10px 24px; margin-bottom:20px; }
    .engine-card { cursor:pointer; transition:all 0.2s; border:2px solid #dee2e6; border-radius:8px; padding:10px 14px; background:#fff; margin-bottom:8px; }
    .engine-card:hover { border-color:var(--tema); background:var(--tema-samar); }
    .engine-card.selected { border-color:var(--tema); background:var(--tema-samar); box-shadow:0 0 0 3px rgba(var(--tema-rgb), 0.2); }
    .engine-card input[type=checkbox] { accent-color:var(--tema); width:16px; height:16px; }
    .btn-download { background:var(--tema); color:#fff; font-weight:700; border:none; padding:12px 32px; border-radius:8px; font-size:14px; width:100%; }
    .btn-download:disabled { background:#ccc; cursor:not-allowed; }
    .engine-group { margin-bottom:14px; }
    .engine-group-header { padding:6px 10px; background:var(--tema-samar); border-left:3px solid var(--tema); border-radius:4px; margin-bottom:6px; }
    .model-tab-btn { background:#fff; border:1px solid #dee2e6; color:#555; font-size:12px; font-weight:600; padding:6px 14px; border-radius:20px; text-decoration:none; display:inline-block; }
    .model-tab-btn:hover { border-color:var(--tema); color:var(--tema); }
    .model-tab-btn.active { background:var(--tema); border-color:var(--tema); color:#fff; }
    .st-badge { font-size:9px; padding:2px 6px; border-radius:4px; }
    .model-tab-btn .badge { background:#eee !important; color:#666; }
    .model-tab-btn.active .badge { background:rgba(255,255,255,0.25) !important; color:#fff; }
</style>
</head>
<body>
<div class="top-navbar d-flex justify-content-between align-items-center">
    <div class="d-flex align-items-center gap-3">
        <span class="plat-ytg"><?php echo e(NAMA_APLIKASI); ?></span>
        <a href="index.php" class="btn btn-sm" style="background:rgba(255,255,255,0.2);color:#fff;border:1px solid rgba(255,255,255,0.4);">
            <i class="fa-solid fa-arrow-left me-1"></i>Kembali
        </a>
        <h5 class="text-white fw-bold m-0"><i class="fa-solid fa-file-pdf me-2"></i>Batch Download PDF</h5>
    </div>
    <div class="text-white" style="font-size:12px;">
        <i class="fa-solid fa-user me-1"></i><?php echo e($akun['nama_lengkap']); ?>
        <span style="background:rgba(255,255,255,0.2);padding:2px 8px;border-radius:4px;margin-left:6px;font-size:10px;"><?php echo e(strtoupper(label_jabatan($akun['jabatan']))); ?></span>
    </div>
</div>

<div class="container-fluid px-4">
    <div class="row g-3">
        <div class="col-md-8">
            <div class="card shadow-sm">
                <div class="card-header d-flex justify-content-between align-items-center py-2" style="background:var(--tema);">
                    <h6 class="text-white fw-bold m-0"><i class="fa-solid fa-list me-2"></i>Pilih Checksheet</h6>
                    <div class="d-flex gap-2">
                        <button class="btn btn-sm" style="background:rgba(255,255,255,0.2);color:#fff;font-size:11px;" onclick="selectAll()">Pilih Semua (halaman ini)</button>
                        <button class="btn btn-sm" style="background:rgba(255,255,255,0.2);color:#fff;font-size:11px;" onclick="clearAll()">Bersihkan</button>
                    </div>
                </div>
                <div class="card-body p-3">
                    <div class="d-flex flex-wrap gap-2 mb-3">
                        <a href="<?php echo e(qs(['model' => '__all__', 'epage' => null])); ?>" class="model-tab-btn<?php echo $active_model === '__all__' ? ' active' : ''; ?>">
                            Semua <span class="badge" style="background:rgba(0,0,0,0.12);"><?php echo $total_semua; ?></span>
                        </a>
                        <?php foreach ($jumlah_per_model as $m => $n): ?>
                        <a href="<?php echo e(qs(['model' => $m, 'epage' => null])); ?>" class="model-tab-btn<?php echo $active_model === $m ? ' active' : ''; ?>">
                            <?php echo e($m); ?> <span class="badge" style="background:rgba(0,0,0,0.12);"><?php echo $n; ?></span>
                        </a>
                        <?php endforeach; ?>
                    </div>
                    <form method="GET" class="d-flex gap-2 mb-3 flex-wrap">
                        <input type="hidden" name="model" value="<?php echo e($active_model); ?>">
                        <input type="text" name="q" class="form-control form-control-sm" style="max-width:320px;" placeholder="Cari engine no / generator no / model..." autocomplete="off" value="<?php echo e($search_q); ?>">
                        <select name="status" class="form-select form-select-sm" style="max-width:230px;" onchange="this.form.submit()">
                            <option value="approved" <?php echo $hanya_ok ? 'selected' : ''; ?>>Hanya yang Approved lengkap</option>
                            <option value="semua" <?php echo $hanya_ok ? '' : 'selected'; ?>>Semua status</option>
                        </select>
                        <button type="submit" class="btn btn-sm fw-bold" style="background:var(--tema);color:#fff;white-space:nowrap;"><i class="fa-solid fa-magnifying-glass me-1"></i>Cari</button>
                        <?php if ($search_q !== ''): ?>
                        <a href="<?php echo e(qs(['q' => '', 'epage' => null])); ?>" class="btn btn-sm btn-outline-secondary fw-bold"><i class="fa-solid fa-xmark me-1"></i>Reset</a>
                        <?php endif; ?>
                    </form>

                    <div id="engine-list">
                    <?php foreach ($grup_halaman as $m => $list): ?>
                    <div class="engine-group">
                        <div class="engine-group-header d-flex align-items-center gap-2">
                            <i class="fa-solid fa-gear" style="color:var(--tema);font-size:11px;"></i>
                            <span style="font-size:12px;font-weight:700;color:var(--tema);"><?php echo e($m); ?></span>
                            <span class="text-muted" style="font-size:11px;"><?php echo e($list[0]['engine_model']); ?></span>
                            <span class="badge" style="background:#eee;color:#666;font-size:10px;"><?php echo count($list); ?> checksheet</span>
                        </div>
                        <?php foreach ($list as $r):
                            $warna = $r['final'] === 'Approved' ? '#198754' : ($r['final'] === 'Rejected' ? '#dc3545' : '#ffc107');
                        ?>
                        <div class="engine-card d-flex align-items-center gap-3" onclick="toggleEngine(this)">
                            <input type="checkbox" class="engine-checkbox" value="<?php echo (int)$r['id']; ?>" data-label="<?php echo e($r['engine_no']); ?>" onclick="event.stopPropagation();" onchange="onCheckboxChange(this)">
                            <div class="flex-grow-1">
                                <div class="fw-bold" style="font-size:13px;color:#333;"><?php echo e($r['engine_no']); ?></div>
                                <div style="font-size:11px;color:#666;">Gen. <?php echo e($r['generator_no']); ?> &nbsp;&middot;&nbsp; <?php echo e(date('d/m/Y', strtotime($r['inspect_date']))); ?></div>
                            </div>
                            <span class="st-badge" style="background:<?php echo $warna; ?>;color:<?php echo $r['final'] === 'Pending' ? '#212529' : '#fff'; ?>;"><?php echo e($r['final']); ?></span>
                            <a href="download_pdf.php?id=<?php echo (int)$r['id']; ?>" target="_blank" onclick="event.stopPropagation();" class="text-danger" title="Lihat PDF satu checksheet"><i class="fa-solid fa-file-pdf"></i></a>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endforeach; ?>
                    <?php if (!$rows): ?>
                    <div class="text-center text-muted py-4"><i class="fa-solid fa-inbox fa-2x mb-2 d-block"></i>Belum ada data checksheet.</div>
                    <?php elseif (!$flat): ?>
                    <div class="text-center text-muted py-4">
                        <i class="fa-solid fa-magnifying-glass fa-2x mb-2 d-block opacity-50"></i>
                        Tidak ada hasil<?php if ($search_q !== ''): ?> untuk "<strong><?php echo e($search_q); ?></strong>"<?php endif; ?><?php if ($hanya_ok): ?> yang sudah approved lengkap<?php endif; ?>.
                    </div>
                    <?php endif; ?>
                    </div>

                    <?php if ($total > 0): ?>
                    <div class="d-flex justify-content-between align-items-center mt-3 pt-2 border-top">
                        <div class="text-muted" style="font-size:11px;">Menampilkan <?php echo $offset + 1; ?>&ndash;<?php echo min($offset + $per_page, $total); ?> dari <?php echo $total; ?> checksheet</div>
                        <div class="d-flex gap-2">
                            <a href="<?php echo e(qs(['epage' => $page - 1])); ?>" class="btn btn-sm btn-outline-secondary fw-bold <?php echo $page <= 1 ? 'disabled' : ''; ?>"><i class="fa-solid fa-chevron-left me-1"></i>Prev</a>
                            <span class="btn btn-sm" style="background:var(--tema-samar);color:var(--tema);font-weight:700;pointer-events:none;">Hal. <?php echo $page; ?> / <?php echo $pages; ?></span>
                            <a href="<?php echo e(qs(['epage' => $page + 1])); ?>" class="btn btn-sm fw-bold <?php echo $page >= $pages ? 'btn-secondary disabled' : ''; ?>" style="<?php echo $page >= $pages ? '' : 'background:var(--tema);color:#fff;'; ?>">Next<i class="fa-solid fa-chevron-right ms-1"></i></a>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="col-md-4">
            <div class="card shadow-sm" style="position:sticky;top:20px;">
                <div class="card-header py-2" style="background:var(--tema);">
                    <h6 class="text-white fw-bold m-0"><i class="fa-solid fa-file-pdf me-2"></i>Download</h6>
                </div>
                <div class="card-body p-3">
                    <div id="selected-info" class="text-muted mb-3" style="font-size:12px;">Belum ada checksheet yang dipilih.</div>
                    <div id="selected-list" class="mb-3" style="max-height:220px;overflow-y:auto;"></div>
                    <div id="warning-box" style="display:none; background:#fff3cd; border:1px solid #ffc107; border-radius:8px; padding:12px; margin-bottom:12px;">
                        <div style="font-weight:700; color:#856404; margin-bottom:6px; font-size:12px;"><i class="fa-solid fa-triangle-exclamation me-1"></i>Ada checksheet yang belum approved lengkap:</div>
                        <ul id="warning-list" style="margin:0; padding-left:16px; font-size:11px; color:#856404;"></ul>
                        <div class="mt-2 d-flex gap-2">
                            <button id="btn-confirm-download" type="button" class="btn btn-sm fw-bold" style="background:var(--tema);color:#fff;font-size:11px;"><i class="fa-solid fa-file-pdf me-1"></i>Tetap Download (yang approved saja)</button>
                            <button type="button" class="btn btn-sm btn-secondary fw-bold" style="font-size:11px;" onclick="document.getElementById('warning-box').style.display='none'">Batal</button>
                        </div>
                    </div>
                    <form method="POST" id="download-form">
                        <input type="hidden" name="action" value="download">
                        <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                        <div id="hidden-inputs"></div>
                        <button type="button" class="btn-download" id="btn-download" disabled onclick="checkAndDownload()">
                            <i class="fa-solid fa-download me-2"></i>Download PDF
                        </button>
                    </form>
                    <div class="mt-3 p-2 rounded" style="background:var(--tema-samar);font-size:11px;color:#666;">
                        <i class="fa-solid fa-circle-info me-1" style="color:var(--tema);"></i>
                        Satu PDF berisi Final Check Sheet tiap engine yang dipilih (checklist, approval & foto).
                        Hanya checksheet yang sudah di-approve sampai <strong>Manager</strong> yang dimasukkan.
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
var STORAGE_KEY = 'ytg_batchpdf_selected';
var CSRF = <?php echo json_encode(csrf_token()); ?>;

function loadSelected() {
    try { return JSON.parse(sessionStorage.getItem(STORAGE_KEY) || '{}') || {}; } catch (e) { return {}; }
}
function saveSelected(obj) {
    try { sessionStorage.setItem(STORAGE_KEY, JSON.stringify(obj)); } catch (e) {}
}
function toggleEngine(card) {
    var cb = card.querySelector('.engine-checkbox');
    cb.checked = !cb.checked;
    onCheckboxChange(cb);
}
function onCheckboxChange(cb) {
    var sel = loadSelected();
    if (cb.checked) sel[cb.value] = cb.dataset.label; else delete sel[cb.value];
    saveSelected(sel);
    updateSelected();
}
function updateSelected() {
    var sel = loadSelected(), ids = Object.keys(sel);
    document.querySelectorAll('.engine-checkbox').forEach(function(cb) {
        cb.checked = sel.hasOwnProperty(cb.value);
        cb.closest('.engine-card').classList.toggle('selected', cb.checked);
    });
    var info = document.getElementById('selected-info'), list = document.getElementById('selected-list');
    var hidden = document.getElementById('hidden-inputs'), btn = document.getElementById('btn-download');
    hidden.innerHTML = ''; list.innerHTML = '';
    document.getElementById('warning-box').style.display = 'none';
    if (!ids.length) { info.textContent = 'Belum ada checksheet yang dipilih.'; btn.disabled = true; return; }
    info.innerHTML = '<strong>' + ids.length + '</strong> checksheet dipilih';
    btn.disabled = false;
    ids.forEach(function(id) {
        var inp = document.createElement('input');
        inp.type = 'hidden'; inp.name = 'ids[]'; inp.value = id;
        hidden.appendChild(inp);
        var tag = document.createElement('span');
        tag.className = 'badge me-1 mb-1';
        tag.style.cssText = 'background:var(--tema);color:#fff;font-size:11px;';
        tag.textContent = sel[id];
        list.appendChild(tag);
    });
}
function selectAll() {
    var sel = loadSelected();
    document.querySelectorAll('.engine-checkbox').forEach(function(cb){ sel[cb.value] = cb.dataset.label; });
    saveSelected(sel);
    updateSelected();
}
function clearAll() { saveSelected({}); updateSelected(); }
document.addEventListener('DOMContentLoaded', updateSelected);

function checkAndDownload() {
    var ids = Object.keys(loadSelected());
    if (!ids.length) return;
    var fd = new FormData();
    fd.append('action', 'check_approval');
    fd.append('csrf_token', CSRF);
    ids.forEach(function(id){ fd.append('ids[]', id); });
    fetch('batch_pdf.php', { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function(r){ return r.json(); })
        .then(function(data) {
            if (data.status !== 'ok') { alert(data.message || 'Gagal memeriksa data.'); return; }
            if (data.warnings && data.warnings.length) {
                document.getElementById('warning-list').innerHTML = data.warnings.map(function(w){ return '<li>' + w + '</li>'; }).join('');
                document.getElementById('warning-box').style.display = 'block';
                var b = document.getElementById('btn-confirm-download');
                b.disabled = data.siap === 0;
                b.title = data.siap === 0 ? 'Tidak ada yang approved lengkap' : '';
                b.onclick = function() { document.getElementById('warning-box').style.display = 'none'; document.getElementById('download-form').submit(); };
            } else {
                document.getElementById('download-form').submit();
            }
        })
        .catch(function(){ alert('Koneksi ke server gagal.'); });
}
</script>
</body>
</html>
