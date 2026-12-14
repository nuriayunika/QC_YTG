<?php
/**
 * Kelola Master — daftar Model (beserta Engine Model) dan item Checklist per kategori.
 * Hanya Superadmin. Perubahan hanya berlaku untuk checksheet BARU: checksheet lama
 * menyimpan salinan nama item & hasilnya sendiri, jadi tidak ikut berubah.
 */
require_once __DIR__ . '/checksheet_helper.php';

$akun = wajib_login();
if ($akun['level_akses'] !== 'superadmin') {
    http_response_code(403);
    die('<div style="font-family:Arial;padding:40px;text-align:center;color:#7B1D1D;">Akses ditolak. Halaman ini hanya untuk Superadmin.<br><br><a href="index.php">Kembali ke Dashboard</a></div>');
}

function selesai($tipe, $pesan, $tab = 'model') {
    $_SESSION['flash'] = ['tipe' => $tipe, 'pesan' => $pesan];
    header('location:kelola_master.php#' . $tab);
    exit();
}

function jalankan($koneksi, $sql, $types, ...$params) {
    $stmt = mysqli_prepare($koneksi, $sql);
    mysqli_stmt_bind_param($stmt, $types, ...$params);
    mysqli_stmt_execute($stmt);
    $n = mysqli_stmt_affected_rows($stmt);
    mysqli_stmt_close($stmt);
    return $n;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_cek($_POST['csrf_token'] ?? '')) selesai('danger', 'Sesi formulir kedaluwarsa. Silakan coba lagi.');
    $aksi = (string)($_POST['aksi'] ?? '');

    try {
        // ---------------- MODEL ----------------
        if ($aksi === 'simpan_model') {
            $id   = (int)($_POST['id'] ?? 0);
            $nama = trim((string)($_POST['model_name'] ?? ''));
            $eng  = trim((string)($_POST['engine_model'] ?? ''));
            if ($nama === '' || $eng === '' || mb_strlen($nama) > 50 || mb_strlen($eng) > 50) {
                selesai('danger', 'Nama model dan Engine Model wajib diisi (maks. 50 karakter).');
            }
            $stmt = mysqli_prepare($koneksi, "SELECT id FROM models WHERE model_name = ? AND id <> ?");
            mysqli_stmt_bind_param($stmt, 'si', $nama, $id);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_store_result($stmt);
            $dobel = mysqli_stmt_num_rows($stmt) > 0;
            mysqli_stmt_close($stmt);
            if ($dobel) selesai('danger', "Model $nama sudah ada.");

            if ($id > 0) {
                jalankan($koneksi, "UPDATE models SET model_name = ?, engine_model = ? WHERE id = ?", 'ssi', $nama, $eng, $id);
                selesai('success', "Model $nama berhasil diperbarui.");
            }
            jalankan($koneksi, "INSERT INTO models (model_name, engine_model) VALUES (?, ?)", 'ss', $nama, $eng);
            selesai('success', "Model $nama berhasil ditambahkan.");
        }
        if ($aksi === 'hapus_model') {
            $id = (int)($_POST['id'] ?? 0);
            jalankan($koneksi, "DELETE FROM models WHERE id = ?", 'i', $id);
            selesai('success', 'Model berhasil dihapus. Checksheet lama dengan model ini tetap tersimpan.');
        }

        // ---------------- CHECKLIST ----------------
        if ($aksi === 'tambah_item') {
            $label = trim((string)($_POST['item_label'] ?? ''));
            $kat   = (string)($_POST['category_no'] ?? '');
            if ($label === '' || mb_strlen($label) > 150) selesai('danger', 'Nama item wajib diisi (maks. 150 karakter).', 'checklist');

            if ($kat === 'baru') {
                $kat_nama = trim((string)($_POST['category_name_baru'] ?? ''));
                if ($kat_nama === '' || mb_strlen($kat_nama) > 100) selesai('danger', 'Nama kategori baru wajib diisi (maks. 100 karakter).', 'checklist');
                $kat_no = (int)mysqli_fetch_row(mysqli_query($koneksi, "SELECT COALESCE(MAX(category_no), 0) + 1 FROM checklist_master"))[0];
            } else {
                $kat_no = (int)$kat;
                $stmt = mysqli_prepare($koneksi, "SELECT category_name FROM checklist_master WHERE category_no = ? LIMIT 1");
                mysqli_stmt_bind_param($stmt, 'i', $kat_no);
                mysqli_stmt_execute($stmt);
                $r = mysqli_fetch_row(mysqli_stmt_get_result($stmt));
                mysqli_stmt_close($stmt);
                if (!$r) selesai('danger', 'Kategori tidak ditemukan.', 'checklist');
                $kat_nama = $r[0];
            }
            $stmt = mysqli_prepare($koneksi, "SELECT COALESCE(MAX(item_order), 0) + 1 FROM checklist_master WHERE category_no = ?");
            mysqli_stmt_bind_param($stmt, 'i', $kat_no);
            mysqli_stmt_execute($stmt);
            $urut = (int)mysqli_fetch_row(mysqli_stmt_get_result($stmt))[0];
            mysqli_stmt_close($stmt);
            $kode = $kat_no . '-' . $urut;
            jalankan($koneksi,
                "INSERT INTO checklist_master (item_code, category_no, category_name, item_order, item_label) VALUES (?, ?, ?, ?, ?)",
                'sisis', $kode, $kat_no, $kat_nama, $urut, $label);
            selesai('success', "Item \"$label\" ditambahkan ke kategori $kat_nama.", 'checklist');
        }
        if ($aksi === 'ubah_item') {
            $kode  = (string)($_POST['item_code'] ?? '');
            $label = trim((string)($_POST['item_label'] ?? ''));
            if ($label === '' || mb_strlen($label) > 150) selesai('danger', 'Nama item wajib diisi (maks. 150 karakter).', 'checklist');
            jalankan($koneksi, "UPDATE checklist_master SET item_label = ? WHERE item_code = ?", 'ss', $label, $kode);
            selesai('success', 'Item berhasil diperbarui.', 'checklist');
        }
        if ($aksi === 'hapus_item') {
            $kode = (string)($_POST['item_code'] ?? '');
            jalankan($koneksi, "DELETE FROM checklist_master WHERE item_code = ?", 's', $kode);
            selesai('success', 'Item berhasil dihapus dari master.', 'checklist');
        }
        if ($aksi === 'ubah_kategori') {
            $kat_no = (int)($_POST['category_no'] ?? 0);
            $nama   = trim((string)($_POST['category_name'] ?? ''));
            if ($nama === '' || mb_strlen($nama) > 100) selesai('danger', 'Nama kategori wajib diisi (maks. 100 karakter).', 'checklist');
            jalankan($koneksi, "UPDATE checklist_master SET category_name = ? WHERE category_no = ?", 'si', $nama, $kat_no);
            selesai('success', "Kategori $kat_no diganti nama menjadi $nama.", 'checklist');
        }
    } catch (mysqli_sql_exception $ex) {
        selesai('danger', 'Gagal menyimpan: ' . $ex->getMessage(), $aksi === 'simpan_model' || $aksi === 'hapus_model' ? 'model' : 'checklist');
    }
    selesai('danger', 'Aksi tidak dikenal.');
}

$flash  = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$models = mysqli_fetch_all(mysqli_query($koneksi,
    "SELECT m.id, m.model_name, m.engine_model,
            (SELECT COUNT(*) FROM checksheet_data c WHERE c.model = m.model_name) AS dipakai
       FROM models m ORDER BY m.model_name"), MYSQLI_ASSOC);
$master = ambil_master_checklist($koneksi);
$jml_item = array_sum(array_map(fn($k) => count($k['items']), $master));
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Kelola Master - <?php echo e(NAMA_APLIKASI); ?></title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root { --maroon: #7B1D1D; --maroon-dk: #5a1414; --maroon-lt: #a83232; --maroon-xlt: #f5e6e6; }
        body { background-color: #ebebeb; font-family: 'Segoe UI', sans-serif; font-size: 13px; }
        .top-navbar {
            background: linear-gradient(135deg, var(--maroon-dk) 0%, var(--maroon) 60%, var(--maroon-lt) 100%);
            padding: 10px 24px; box-shadow: 0 4px 15px rgba(123,29,29,0.25); margin-bottom: 16px;
            position: sticky; top: 0; z-index: 1000;
        }
        .nav-btn { font-size: 12px; font-weight: 600; border-radius: 6px; padding: 6px 14px;
            border: 1.5px solid rgba(255,255,255,0.4); background: rgba(255,255,255,0.15); color: #fff; }
        .nav-btn:hover, .nav-btn.active { background: #fff; color: var(--maroon); }
        .page-card { border: none; border-radius: 12px; box-shadow: 0 2px 12px rgba(123,29,29,0.1); }
        .page-card > .card-header { background: linear-gradient(135deg, var(--maroon-dk) 0%, var(--maroon) 60%, var(--maroon-lt) 100%);
            color: #fff; border-radius: 12px 12px 0 0; }
        .tbl th { background: var(--maroon-xlt); color: var(--maroon-dk); font-size: 12px; white-space: nowrap; }
        .tbl td { vertical-align: middle; font-size: 12.5px; }
        .cat-row td { background: #fbf3f3; color: var(--maroon-dk); font-weight: 700; }
        .btn-maroon { background: var(--maroon); color: #fff; font-weight: 600; }
        .btn-maroon:hover { background: var(--maroon-dk); color: #fff; }
        .sec { display: none; }
        .sec.aktif { display: block; }
    </style>
</head>
<body>

<div class="top-navbar d-flex justify-content-between align-items-center flex-wrap gap-2">
    <div class="d-flex align-items-center gap-2">
        <a href="index.php" class="btn nav-btn"><i class="fa-solid fa-arrow-left me-1"></i>Dashboard</a>
        <span class="text-white fw-bold ms-2" style="letter-spacing:1px;"><i class="fa-solid fa-database me-1"></i>KELOLA MASTER</span>
        <button type="button" class="btn nav-btn ms-3" id="tab-model" onclick="bukaTab('model')"><i class="fa-solid fa-gear me-1"></i>Model (<?php echo count($models); ?>)</button>
        <button type="button" class="btn nav-btn" id="tab-checklist" onclick="bukaTab('checklist')"><i class="fa-solid fa-list-check me-1"></i>Checklist (<?php echo $jml_item; ?>)</button>
    </div>
    <div class="d-flex align-items-center gap-2">
        <span class="text-white" style="font-size:12px;"><i class="fa-solid fa-user-gear me-1"></i><?php echo e($akun['nama_lengkap']); ?></span>
        <a href="logout.php" class="btn nav-btn" onclick="return confirm('Yakin ingin keluar?')"><i class="fa-solid fa-right-from-bracket me-1"></i>LOG OUT</a>
    </div>
</div>

<div class="container-fluid pb-4" style="max-width:1200px;">
    <?php if ($flash): ?>
    <div class="alert alert-<?php echo e($flash['tipe']); ?> alert-dismissible fade show py-2" role="alert">
        <?php echo e($flash['pesan']); ?>
        <button type="button" class="btn-close py-2" data-bs-dismiss="alert" aria-label="Tutup"></button>
    </div>
    <?php endif; ?>
    <div class="alert alert-light border py-2" style="font-size:12px;">
        <i class="fa-solid fa-circle-info me-1 text-secondary"></i>
        Perubahan master hanya berlaku untuk checksheet <strong>baru</strong>. Checksheet yang sudah disimpan memakai salinan item &amp; model saat diisi, jadi tidak ikut berubah.
    </div>

    <!-- ================= MODEL ================= -->
    <div class="sec" id="sec-model">
        <div class="card page-card">
            <div class="card-header py-2 d-flex justify-content-between align-items-center">
                <h6 class="m-0 fw-bold"><i class="fa-solid fa-gear me-2"></i>DAFTAR MODEL GENERATOR SET</h6>
                <button type="button" class="btn btn-sm btn-light fw-bold" style="color:var(--maroon);" onclick="formModel(null)"><i class="fa-solid fa-plus me-1"></i>Tambah Model</button>
            </div>
            <div class="card-body p-0">
                <table class="table table-hover tbl mb-0">
                    <thead><tr><th style="width:50px;">No</th><th>Model</th><th>Engine Model</th><th>Dipakai</th><th style="width:150px;" class="text-center">Aksi</th></tr></thead>
                    <tbody>
                    <?php foreach ($models as $i => $m): ?>
                        <tr>
                            <td class="text-muted"><?php echo $i + 1; ?></td>
                            <td class="fw-bold"><?php echo e($m['model_name']); ?></td>
                            <td><?php echo e($m['engine_model']); ?></td>
                            <td><?php echo (int)$m['dipakai']; ?> checksheet</td>
                            <td class="text-center text-nowrap">
                                <button type="button" class="btn btn-sm btn-outline-secondary" onclick='formModel(<?php echo e(json_encode($m)); ?>)'><i class="fa-solid fa-pen-to-square me-1"></i>Ubah</button>
                                <button type="button" class="btn btn-sm btn-outline-danger" onclick='hapus("hapus_model", {id: <?php echo (int)$m['id']; ?>}, <?php echo e(json_encode('Hapus model ' . $m['model_name'] . '?')); ?>)'><i class="fa-solid fa-trash"></i></button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$models): ?><tr><td colspan="5" class="text-center text-muted py-4">Belum ada model.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- ================= CHECKLIST ================= -->
    <div class="sec" id="sec-checklist">
        <div class="card page-card mb-3">
            <div class="card-header py-2"><h6 class="m-0 fw-bold"><i class="fa-solid fa-plus me-2"></i>TAMBAH ITEM CHECKLIST</h6></div>
            <div class="card-body">
                <form method="POST" action="kelola_master.php" class="row g-2 align-items-end">
                    <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                    <input type="hidden" name="aksi" value="tambah_item">
                    <div class="col-md-4">
                        <label class="form-label fw-semibold mb-1">Kategori</label>
                        <select name="category_no" id="pilihKategori" class="form-select form-select-sm" onchange="document.getElementById('boxKatBaru').style.display = this.value === 'baru' ? '' : 'none'">
                            <?php foreach ($master as $k): ?>
                            <option value="<?php echo (int)$k['no']; ?>"><?php echo (int)$k['no'] . '. ' . e($k['name']); ?></option>
                            <?php endforeach; ?>
                            <option value="baru">+ Kategori baru...</option>
                        </select>
                    </div>
                    <div class="col-md-3" id="boxKatBaru" style="display:none;">
                        <label class="form-label fw-semibold mb-1">Nama Kategori Baru</label>
                        <input type="text" name="category_name_baru" class="form-control form-control-sm" maxlength="100">
                    </div>
                    <div class="col-md">
                        <label class="form-label fw-semibold mb-1">Nama Item</label>
                        <input type="text" name="item_label" class="form-control form-control-sm" maxlength="150" required>
                    </div>
                    <div class="col-md-auto">
                        <button type="submit" class="btn btn-sm btn-maroon"><i class="fa-solid fa-plus me-1"></i>Tambah</button>
                    </div>
                </form>
            </div>
        </div>

        <div class="card page-card">
            <div class="card-header py-2"><h6 class="m-0 fw-bold"><i class="fa-solid fa-list-check me-2"></i>MASTER CHECKLIST (<?php echo $jml_item; ?> item, <?php echo count($master); ?> kategori)</h6></div>
            <div class="card-body p-0">
                <table class="table table-hover tbl mb-0">
                    <thead><tr><th style="width:70px;">#</th><th>Item</th><th style="width:90px;">Kode</th><th style="width:150px;" class="text-center">Aksi</th></tr></thead>
                    <tbody>
                    <?php foreach ($master as $k): ?>
                        <tr class="cat-row">
                            <td><?php echo (int)$k['no']; ?></td>
                            <td colspan="2"><?php echo e($k['name']); ?> <span class="text-muted fw-normal" style="font-size:11px;">(<?php echo count($k['items']); ?> item)</span></td>
                            <td class="text-center">
                                <button type="button" class="btn btn-sm btn-outline-secondary" onclick='formKategori(<?php echo (int)$k['no']; ?>, <?php echo e(json_encode($k['name'])); ?>)'><i class="fa-solid fa-pen me-1"></i>Ganti Nama</button>
                            </td>
                        </tr>
                        <?php foreach ($k['items'] as $it): ?>
                        <tr>
                            <td class="text-muted"><?php echo (int)$k['no'] . '.' . (int)$it['order']; ?></td>
                            <td><?php echo e($it['label']); ?></td>
                            <td><code><?php echo e($it['code']); ?></code></td>
                            <td class="text-center text-nowrap">
                                <button type="button" class="btn btn-sm btn-outline-secondary" onclick='formItem(<?php echo e(json_encode($it['code'])); ?>, <?php echo e(json_encode($it['label'])); ?>)'><i class="fa-solid fa-pen-to-square me-1"></i>Ubah</button>
                                <button type="button" class="btn btn-sm btn-outline-danger" onclick='hapus("hapus_item", {item_code: <?php echo e(json_encode($it['code'])); ?>}, <?php echo e(json_encode('Hapus item "' . $it['label'] . '" dari master?')); ?>)'><i class="fa-solid fa-trash"></i></button>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                    <?php if (!$master): ?><tr><td colspan="4" class="text-center text-muted py-4">Master checklist masih kosong.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- MODAL FORM SERBAGUNA -->
<div class="modal fade" id="modalForm" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form class="modal-content" method="POST" action="kelola_master.php" autocomplete="off">
            <div class="modal-header py-2" style="background:var(--maroon); color:#fff;">
                <h6 class="modal-title fw-bold" id="judulForm"></h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>
            <div class="modal-body" id="isiForm"></div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-sm btn-maroon"><i class="fa-solid fa-floppy-disk me-1"></i>Simpan</button>
            </div>
        </form>
    </div>
</div>
<form method="POST" action="kelola_master.php" id="formHapus" class="d-none">
    <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
    <input type="hidden" name="aksi" id="hapusAksi">
    <div id="hapusIsi"></div>
</form>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
const CSRF = <?php echo json_encode(csrf_token()); ?>;
const esc = s => String(s ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');

function bukaTab(nama) {
    document.querySelectorAll('.sec').forEach(s => s.classList.toggle('aktif', s.id === 'sec-' + nama));
    document.getElementById('tab-model').classList.toggle('active', nama === 'model');
    document.getElementById('tab-checklist').classList.toggle('active', nama === 'checklist');
    history.replaceState(null, '', '#' + nama);
}
bukaTab(location.hash === '#checklist' ? 'checklist' : 'model');

function tampilForm(judul, html) {
    document.getElementById('judulForm').textContent = judul;
    document.getElementById('isiForm').innerHTML = '<input type="hidden" name="csrf_token" value="' + esc(CSRF) + '">' + html;
    bootstrap.Modal.getOrCreateInstance(document.getElementById('modalForm')).show();
}
function formModel(m) {
    tampilForm(m ? 'Ubah Model' : 'Tambah Model',
        '<input type="hidden" name="aksi" value="simpan_model"><input type="hidden" name="id" value="' + (m ? m.id : 0) + '">' +
        '<label class="form-label fw-semibold mb-1">Nama Model</label><input type="text" name="model_name" class="form-control form-control-sm mb-2" maxlength="50" required value="' + esc(m ? m.model_name : '') + '" placeholder="Contoh: YTG 5.0 SE">' +
        '<label class="form-label fw-semibold mb-1">Engine Model</label><input type="text" name="engine_model" class="form-control form-control-sm" maxlength="50" required value="' + esc(m ? m.engine_model : '') + '" placeholder="Contoh: TF90M-E2GN">' +
        (m && parseInt(m.dipakai, 10) > 0 ? '<div class="form-text">Model ini sudah dipakai ' + m.dipakai + ' checksheet. Mengganti nama tidak mengubah checksheet lama.</div>' : ''));
}
function formItem(kode, label) {
    tampilForm('Ubah Item ' + kode,
        '<input type="hidden" name="aksi" value="ubah_item"><input type="hidden" name="item_code" value="' + esc(kode) + '">' +
        '<label class="form-label fw-semibold mb-1">Nama Item</label><input type="text" name="item_label" class="form-control form-control-sm" maxlength="150" required value="' + esc(label) + '">');
}
function formKategori(no, nama) {
    tampilForm('Ganti Nama Kategori ' + no,
        '<input type="hidden" name="aksi" value="ubah_kategori"><input type="hidden" name="category_no" value="' + no + '">' +
        '<label class="form-label fw-semibold mb-1">Nama Kategori</label><input type="text" name="category_name" class="form-control form-control-sm" maxlength="100" required value="' + esc(nama) + '">');
}
function hapus(aksi, data, tanya) {
    if (!confirm(tanya)) return;
    document.getElementById('hapusAksi').value = aksi;
    document.getElementById('hapusIsi').innerHTML = Object.keys(data).map(k => '<input type="hidden" name="' + esc(k) + '" value="' + esc(data[k]) + '">').join('');
    document.getElementById('formHapus').submit();
}
</script>
</body>
</html>
