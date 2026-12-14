<?php
/**
 * Dashboard QC YTG — Final Check Sheet Generator Set.
 * Arsitektur & tampilan mengikuti modul Final Inspection di QC Product:
 *   Operator  : isi checksheet, rework data yang direject, lihat riwayat & status.
 *   Approver  : Foreman -> Supervisor -> Manager (Review / Detail / Approve / Reject).
 *   Monitor   : Admin/Superadmin non-approver (mis. Admin Sistem) melihat dashboard, baca saja.
 */
require_once __DIR__ . '/checksheet_helper.php';

$akun        = wajib_login();
$hak         = hak_saya();
$level_akses = $akun['level_akses'];
$role_apv    = $hak['role_approval'];        // 'Foreman' | 'Supervisor' | 'Manager' | null
$is_operator = $hak['operator'];
$lihat_tabel = $is_operator || $hak['approver'] || $hak['monitor'];
$menunggu    = $role_apv ? jumlah_menunggu($koneksi, $role_apv) : 0;
$models      = ambil_models($koneksi);
$master      = ambil_master_checklist($koneksi);
$jml_item    = array_sum(array_map(fn($k) => count($k['items']), $master));

/**
 * Tabel approval checksheet dengan filter ala Excel (server-side), paginasi 50 baris,
 * pipeline Foreman -> Supervisor -> Manager, dan tombol aksi sesuai jabatan.
 */
function renderApprovalTable($koneksi, $hak) {
    $role   = $hak['role_approval'];
    $levels = array_keys(LEVEL_APPROVAL);
    $myIdx  = $role ? array_search($role, $levels, true) : -1;
    $pfx    = 'cs';

    $f    = filter_approval($_GET, $role);
    $nil  = $f['nilai'];

    // Pilihan filter checkbox diambil dari SEMUA data (bukan yang sudah difilter)
    $modelOptions = array_column(mysqli_fetch_all(mysqli_query($koneksi,
        "SELECT DISTINCT model FROM checksheet_data WHERE model <> '' ORDER BY model"), MYSQLI_ASSOC), 'model');
    $operatorOptions = array_column(mysqli_fetch_all(mysqli_query($koneksi,
        "SELECT DISTINCT operator_name FROM checksheet_data WHERE operator_name IS NOT NULL AND operator_name <> '' ORDER BY operator_name"), MYSQLI_ASSOC), 'operator_name');

    // Jumlah per status (mengikuti filter lain, tanpa filter status)
    $tanpaStatus = $_GET;
    unset($tanpaStatus['flt_status_' . $pfx]);
    $fs = filter_approval($tanpaStatus, $role);
    $hitung = function ($status) use ($koneksi, $fs, $role) {
        $where = $fs['sql'];
        if ($status !== '') $where .= ($where ? ' AND ' : 'WHERE ') . sql_status($status, $role);
        $r = query_param($koneksi, "SELECT COUNT(*) AS n FROM checksheet_data c $where", $fs['types'], $fs['params']);
        return (int)mysqli_fetch_assoc($r)['n'];
    };
    $tabStatus = ['' => ['Semua', 'fa-list', $hitung('')]];
    if ($role) $tabStatus['saya'] = ['Menunggu Saya', 'fa-bell', $hitung('saya')];
    $tabStatus['pending']  = ['Dalam Proses', 'fa-hourglass-half', $hitung('pending')];
    $tabStatus['approved'] = ['Approved', 'fa-circle-check', $hitung('approved')];
    $tabStatus['rejected'] = ['Rejected', 'fa-circle-xmark', $hitung('rejected')];

    // Paginasi
    $pageKey = 'pg_' . $pfx;
    $perPage = 50;
    $total   = (int)mysqli_fetch_assoc(query_param($koneksi,
        "SELECT COUNT(*) AS n FROM checksheet_data c {$f['sql']}", $f['types'], $f['params']))['n'];
    $pages   = max(1, (int)ceil($total / $perPage));
    $cur     = min($pages, max(1, (int)($_GET[$pageKey] ?? 1)));
    $offset  = ($cur - 1) * $perPage;

    $rows = mysqli_fetch_all(query_param($koneksi,
        "SELECT c.id, c.inspect_date, c.model, c.engine_model, c.engine_no, c.generator_no, c.operator_name,
                c.is_reworked, c.reworked_by, c.reworked_at,
                (SELECT COUNT(*) FROM checksheet_checklist k WHERE k.cs_id = c.id AND k.result = 'NG') AS jml_ng
           FROM checksheet_data c {$f['sql']}
          ORDER BY c.id DESC LIMIT $perPage OFFSET $offset", $f['types'], $f['params']), MYSQLI_ASSOC);
    $allApv = ambil_approvals($koneksi, array_column($rows, 'id'));

    $warnaAktif = fn($aktif) => $aktif ? '#ffc107' : 'rgba(255,255,255,0.6)';
    $urlDengan = function (array $ubah) {
        $q = $_GET;
        foreach ($ubah as $k => $v) { if ($v === null) unset($q[$k]); else $q[$k] = $v; }
        return 'index.php' . ($q ? '?' . http_build_query($q) : '');
    };
?>
    <div class="d-flex justify-content-between align-items-center mb-2 flex-wrap gap-2">
        <div class="btn-group btn-group-sm status-tabs flex-wrap" role="group">
            <?php foreach ($tabStatus as $key => [$label, $ikon, $n]): ?>
            <a href="<?php echo e($urlDengan(['flt_status_' . $pfx => $key === '' ? null : $key, $pageKey => null])); ?>"
               onclick="saveTabState('approval');"
               class="btn <?php echo $nil['status'] === $key ? 'active' : ''; ?> <?php echo $key === 'saya' && $n > 0 ? 'tab-saya' : ''; ?>">
                <i class="fa-solid <?php echo e($ikon); ?> me-1"></i><?php echo e($label); ?>
                <span class="badge rounded-pill ms-1"><?php echo $n; ?></span>
            </a>
            <?php endforeach; ?>
        </div>
        <div class="d-flex gap-2 align-items-center">
            <?php if ($f['aktif']): ?>
            <a href="index.php" onclick="saveTabState('approval');" class="btn btn-sm btn-outline-secondary fw-bold">
                <i class="fa-solid fa-xmark me-1"></i>Reset Semua Filter
            </a>
            <?php endif; ?>
            <?php if ($hak['export']):
                $exportBase = 'export_approval_csv.php?' . http_build_query(array_diff_key($_GET, [$pageKey => 1, 'format' => 1]) + ['format' => '']);
            ?>
            <div class="dropdown">
                <button class="btn btn-sm fw-bold dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false" style="background:#198754;color:#fff;">
                    <i class="fa-solid fa-file-export me-1"></i>Export<?php echo $f['aktif'] ? ' (sesuai filter)' : ''; ?>
                </button>
                <ul class="dropdown-menu dropdown-menu-end">
                    <li><a class="dropdown-item" href="<?php echo e($exportBase . 'csv'); ?>"><i class="fa-solid fa-file-csv me-2 text-success"></i>Export CSV (.csv)</a></li>
                    <li><a class="dropdown-item" href="<?php echo e($exportBase . 'xlsx'); ?>"><i class="fa-solid fa-file-excel me-2 text-success"></i>Export Excel (.xlsx)</a></li>
                </ul>
            </div>
            <?php endif; ?>
        </div>
    </div>
    <div class="table-responsive" style="min-height:260px;">
    <table class="table table-bordered table-hover approval-table mb-0">
        <thead>
            <tr>
                <th style="width:40px;">#</th>
                <th style="position:relative;">
                    Tgl Inspect
                    <span class="excel-filter-btn" onclick="toggleFilterPanel('fp_date_<?php echo $pfx; ?>')">
                        <i class="fa-solid fa-filter" style="font-size:10px; color:<?php echo $warnaAktif($nil['dari'] !== '' || $nil['sampai'] !== ''); ?>;"></i>
                    </span>
                    <div id="fp_date_<?php echo $pfx; ?>" class="excel-filter-panel" style="display:none; min-width:220px;">
                        <label class="d-block mb-1" style="font-size:11px;font-weight:600;">Dari tanggal</label>
                        <input type="date" id="datefrom_<?php echo $pfx; ?>" class="form-control form-control-sm mb-2" value="<?php echo e($nil['dari']); ?>">
                        <label class="d-block mb-1" style="font-size:11px;font-weight:600;">Sampai tanggal</label>
                        <input type="date" id="dateto_<?php echo $pfx; ?>" class="form-control form-control-sm mb-2" value="<?php echo e($nil['sampai']); ?>">
                        <div class="excel-filter-footer">
                            <button type="button" class="btn btn-sm fw-bold" style="background:#7B1D1D;color:#fff;" onclick="applyExcelDateFilter('<?php echo $pfx; ?>')">Terapkan</button>
                            <button type="button" class="btn btn-sm btn-outline-secondary" onclick="closeFilterPanel(this)">Batal</button>
                        </div>
                    </div>
                </th>
                <th style="position:relative;">
                    Engine No.
                    <span class="excel-filter-btn" onclick="toggleFilterPanel('fp_engineno_<?php echo $pfx; ?>')">
                        <i class="fa-solid fa-magnifying-glass" style="font-size:10px; color:<?php echo $warnaAktif($nil['engine'] !== ''); ?>;"></i>
                    </span>
                    <div id="fp_engineno_<?php echo $pfx; ?>" class="excel-filter-panel" style="display:none; min-width:200px;">
                        <label class="d-block mb-1" style="font-size:11px;font-weight:600;">Cari Engine No.</label>
                        <input type="text" id="engineno_<?php echo $pfx; ?>" class="form-control form-control-sm mb-2"
                               placeholder="Ketik nomor engine..." value="<?php echo e($nil['engine']); ?>"
                               onkeydown="if(event.key==='Enter'){applyExcelSearch('<?php echo $pfx; ?>');}">
                        <div class="excel-filter-footer">
                            <button type="button" class="btn btn-sm fw-bold" style="background:#7B1D1D;color:#fff;" onclick="applyExcelSearch('<?php echo $pfx; ?>')">Cari</button>
                            <button type="button" class="btn btn-sm btn-outline-secondary" onclick="closeFilterPanel(this)">Batal</button>
                        </div>
                    </div>
                </th>
                <th style="position:relative;">
                    Model
                    <span class="excel-filter-btn" onclick="toggleFilterPanel('fp_model_<?php echo $pfx; ?>')">
                        <i class="fa-solid fa-filter" style="font-size:10px; color:<?php echo $warnaAktif((bool)$nil['models']); ?>;"></i>
                    </span>
                    <div id="fp_model_<?php echo $pfx; ?>" class="excel-filter-panel" style="display:none;">
                        <input type="text" class="excel-filter-search form-control form-control-sm mb-1" placeholder="Cari model..." oninput="filterPanelSearch(this)">
                        <div class="excel-filter-actions mb-1">
                            <a href="#" onclick="checkAllInPanel(this);return false;">Pilih Semua</a> &middot;
                            <a href="#" onclick="uncheckAllInPanel(this);return false;">Kosongkan</a>
                        </div>
                        <div class="excel-filter-list">
                            <?php foreach ($modelOptions as $mo): ?>
                            <label><input type="checkbox" value="<?php echo e($mo); ?>" <?php echo in_array($mo, $nil['models'], true) ? 'checked' : ''; ?>> <?php echo e($mo); ?></label>
                            <?php endforeach; ?>
                        </div>
                        <div class="excel-filter-footer">
                            <button type="button" class="btn btn-sm fw-bold" style="background:#7B1D1D;color:#fff;" onclick="applyExcelFilter('<?php echo $pfx; ?>', 'flt_model_<?php echo $pfx; ?>', this)">Terapkan</button>
                            <button type="button" class="btn btn-sm btn-outline-secondary" onclick="closeFilterPanel(this)">Batal</button>
                        </div>
                    </div>
                </th>
                <th>Generator No.</th>
                <th style="position:relative;">
                    Operator
                    <span class="excel-filter-btn" onclick="toggleFilterPanel('fp_operator_<?php echo $pfx; ?>')">
                        <i class="fa-solid fa-filter" style="font-size:10px; color:<?php echo $warnaAktif((bool)$nil['ops']); ?>;"></i>
                    </span>
                    <div id="fp_operator_<?php echo $pfx; ?>" class="excel-filter-panel" style="display:none;">
                        <input type="text" class="excel-filter-search form-control form-control-sm mb-1" placeholder="Cari operator..." oninput="filterPanelSearch(this)">
                        <div class="excel-filter-actions mb-1">
                            <a href="#" onclick="checkAllInPanel(this);return false;">Pilih Semua</a> &middot;
                            <a href="#" onclick="uncheckAllInPanel(this);return false;">Kosongkan</a>
                        </div>
                        <div class="excel-filter-list">
                            <?php foreach ($operatorOptions as $oo): ?>
                            <label><input type="checkbox" value="<?php echo e($oo); ?>" <?php echo in_array($oo, $nil['ops'], true) ? 'checked' : ''; ?>> <?php echo e($oo); ?></label>
                            <?php endforeach; ?>
                        </div>
                        <div class="excel-filter-footer">
                            <button type="button" class="btn btn-sm fw-bold" style="background:#7B1D1D;color:#fff;" onclick="applyExcelFilter('<?php echo $pfx; ?>', 'flt_operator_<?php echo $pfx; ?>', this)">Terapkan</button>
                            <button type="button" class="btn btn-sm btn-outline-secondary" onclick="closeFilterPanel(this)">Batal</button>
                        </div>
                    </div>
                </th>
                <th>Pipeline Approval</th>
                <th>Status</th>
                <th style="width:200px;">Aksi</th>
            </tr>
        </thead>
        <tbody>
        <?php
        $no = $offset + 1;
        foreach ($rows as $row):
            $id  = (int)$row['id'];
            $apv = $allApv[$id] ?? [];
            $s   = status_checksheet($apv);
            $myStatus = $role ? $s['levels'][$role] : 'pending';
            $prereqOk = true;
            for ($i = 0; $i < $myIdx; $i++) {
                if ($s['levels'][$levels[$i]] !== 'approved') $prereqOk = false;
            }
            $badgeClass = $s['final'] === 'Approved' ? 'badge-approved' : ($s['final'] === 'Rejected' ? 'badge-rejected' : 'badge-pending');
            $badgeIcon  = $s['final'] === 'Approved' ? 'fa-circle-check' : ($s['final'] === 'Rejected' ? 'fa-circle-xmark' : 'fa-clock');
            $tombolReview = '<button class="btn btn-sm btn-review" onclick="lihatDetail(' . $id . ', true)"><i class="fa-solid fa-eye me-1"></i>Review</button>';
            $tombolPdf    = '<a class="btn btn-sm btn-review" href="download_pdf.php?id=' . $id . '" target="_blank" title="Download PDF"><i class="fa-solid fa-file-pdf text-danger"></i></a>';
        ?>
            <tr>
                <td class="text-center"><?php echo $no++; ?></td>
                <td><?php echo e(date('d/m/Y', strtotime($row['inspect_date']))); ?></td>
                <td class="fw-bold"><?php echo e($row['engine_no']); ?></td>
                <td><?php echo e($row['model']); ?><div class="text-muted" style="font-size:10px;"><?php echo e($row['engine_model']); ?></div></td>
                <td><?php echo e($row['generator_no']); ?></td>
                <td><?php echo e($row['operator_name'] ?: '-'); ?></td>
                <td>
                    <div class="d-flex align-items-start flex-wrap gap-1">
                    <?php foreach ($levels as $i => $lvl):
                        $st  = $s['levels'][$lvl];
                        $cls = $st === 'approved' ? 'done' : ($st === 'rejected' ? 'reject' : 'active');
                        $ico = $st === 'approved' ? 'fa-check' : ($st === 'rejected' ? 'fa-xmark' : 'fa-hourglass-half');
                        $a   = $apv[$lvl] ?? null;
                    ?>
                        <div class="d-flex flex-column align-items-center" <?php echo $a ? 'title="' . e($a['approved_by']) . '"' : ''; ?>>
                            <span class="pipeline-step <?php echo $cls; ?>"><i class="fa-solid <?php echo $ico; ?> me-1"></i><?php echo e($lvl); ?></span>
                            <?php if ($a && !empty($a['created_at'])): ?>
                            <span class="text-muted" style="font-size:9px;margin-top:2px;"><?php echo e(date('d/m/y H:i', strtotime($a['created_at']))); ?></span>
                            <?php endif; ?>
                        </div>
                        <?php if ($i < count($levels) - 1): ?><span class="pipeline-arrow" style="margin-top:6px;"><i class="fa-solid fa-chevron-right"></i></span><?php endif; ?>
                    <?php endforeach; ?>
                    </div>
                    <?php if ($s['reject'] && $s['reject']['rejection_note'] !== null && $s['reject']['rejection_note'] !== ''): ?>
                    <div class="mt-1 text-danger" style="font-size:10px;">
                        <i class="fa-solid fa-triangle-exclamation me-1"></i><?php echo e($s['reject']['rejection_note']); ?>
                    </div>
                    <?php endif; ?>
                </td>
                <td class="text-center">
                    <span class="badge <?php echo $badgeClass; ?> px-2 py-1" style="font-size:11px;">
                        <i class="fa-solid <?php echo $badgeIcon; ?> me-1"></i><?php echo e($s['final']); ?>
                    </span>
                    <?php if ((int)$row['jml_ng'] > 0): ?>
                    <div class="mt-1"><span class="badge bg-danger-subtle text-danger border border-danger-subtle" style="font-size:9px;"><?php echo (int)$row['jml_ng']; ?> item NG</span></div>
                    <?php endif; ?>
                    <?php if ((int)$row['is_reworked'] === 1): ?>
                    <div class="mt-1">
                        <span class="badge px-2 py-1" style="font-size:9px; background:#997404; color:#fff;"><i class="fa-solid fa-rotate me-1"></i>Rework</span>
                        <?php if (!empty($row['reworked_by'])): ?>
                        <div class="text-muted" style="font-size:9px; margin-top:2px;">
                            oleh <?php echo e($row['reworked_by']); ?><?php echo !empty($row['reworked_at']) ? ' · ' . e(date('d/m/y H:i', strtotime($row['reworked_at']))) : ''; ?>
                        </div>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                </td>
                <td class="text-center">
                    <?php if (!$role): ?>
                        <div class="d-flex gap-1 justify-content-center"><?php echo $tombolReview . $tombolPdf; ?></div>
                    <?php elseif ($myStatus === 'approved' || $myStatus === 'rejected'): ?>
                        <div class="d-flex flex-column align-items-center gap-1">
                            <span class="badge <?php echo $myStatus === 'approved' ? 'badge-approved' : 'badge-rejected'; ?> px-2 py-1" style="font-size:10px;">
                                <i class="fa-solid <?php echo $myStatus === 'approved' ? 'fa-check' : 'fa-xmark'; ?> me-1"></i>Sudah <?php echo $myStatus === 'approved' ? 'Approved' : 'Rejected'; ?>
                            </span>
                            <div class="d-flex gap-1"><?php echo $tombolReview . $tombolPdf; ?></div>
                        </div>
                    <?php elseif ($s['final'] === 'Rejected'): ?>
                        <div class="d-flex flex-column align-items-center gap-1">
                            <span class="badge badge-waiting px-2 py-1" style="font-size:10px;"><i class="fa-solid fa-ban me-1"></i>Ada yang Direject</span>
                            <div class="d-flex gap-1"><?php echo $tombolReview . $tombolPdf; ?></div>
                        </div>
                    <?php elseif (!$prereqOk): ?>
                        <div class="d-flex flex-column align-items-center gap-1">
                            <span class="badge badge-waiting px-2 py-1" style="font-size:10px;"><i class="fa-solid fa-lock me-1"></i>Tunggu Level Sebelumnya</span>
                            <div class="d-flex gap-1"><?php echo $tombolReview; ?></div>
                        </div>
                    <?php else: ?>
                        <div class="d-flex gap-1 justify-content-center">
                            <button class="btn btn-sm fw-bold" style="background:#5a1414;color:#fff;border:none;" onclick="lihatDetail(<?php echo $id; ?>, false)">
                                <i class="fa-solid fa-magnifying-glass me-1"></i>Detail
                            </button>
                            <button class="btn btn-success btn-sm fw-bold" onclick="doApprove(<?php echo $id; ?>)">
                                <i class="fa-solid fa-check me-1"></i>Approve
                            </button>
                            <button class="btn btn-danger btn-sm fw-bold" onclick="openRejectModal(<?php echo $id; ?>)">
                                <i class="fa-solid fa-xmark me-1"></i>Reject
                            </button>
                        </div>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?>
            <tr>
                <td colspan="9" class="text-center text-muted py-5">
                    <i class="fa-solid fa-inbox fa-2x mb-2 d-block"></i>
                    <?php echo $f['aktif'] ? 'Tidak ada data yang cocok dengan filter.' : 'Belum ada checksheet yang disubmit operator.'; ?>
                </td>
            </tr>
        <?php endif; ?>
        </tbody>
    </table>
    </div>
    <?php if ($total > 0): ?>
    <div class="d-flex justify-content-between align-items-center mt-2 px-1" style="font-size:12px;">
        <span class="text-muted">
            Menampilkan <?php echo $offset + 1; ?>–<?php echo min($offset + $perPage, $total); ?> dari <?php echo $total; ?> data
            (Halaman <?php echo $cur; ?> / <?php echo $pages; ?>)
        </span>
        <div class="d-flex gap-2">
            <a href="<?php echo e($urlDengan([$pageKey => max(1, $cur - 1)])); ?>" onclick="saveTabState('approval');"
               class="btn btn-sm <?php echo $cur <= 1 ? 'btn-secondary disabled' : 'btn-outline-secondary'; ?> fw-bold">
                <i class="fa-solid fa-chevron-left me-1"></i>Previous
            </a>
            <a href="<?php echo e($urlDengan([$pageKey => min($pages, $cur + 1)])); ?>" onclick="saveTabState('approval');"
               class="btn btn-sm <?php echo $cur >= $pages ? 'btn-secondary disabled' : 'btn-outline-secondary'; ?> fw-bold">
                Next<i class="fa-solid fa-chevron-right ms-1"></i>
            </a>
        </div>
    </div>
    <?php endif; ?>
<?php
} // end renderApprovalTable
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo e(NAMA_APLIKASI); ?> - <?php echo e(JUDUL_DOKUMEN); ?></title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="style.css">
    <style>
        :root {
            --maroon: #7B1D1D; --maroon-dk: #5a1414; --maroon-lt: #a83232; --maroon-xlt: #f5e6e6;
            --gray-dk: #3d3d3d; --gray-md: #6c757d; --gray-lt: #f0f0f0; --gray-bd: #d0d0d0;
        }
        body { background-color: #ebebeb; font-family: 'Segoe UI', sans-serif; }
        .module-section { display: none; }
        .module-section.active-module { display: block !important; }

        /* NAVBAR */
        .top-navbar {
            background: linear-gradient(135deg, var(--maroon-dk) 0%, var(--maroon) 60%, var(--maroon-lt) 100%);
            padding: 10px 24px; box-shadow: 0 4px 15px rgba(123,29,29,0.25);
            margin: 0 0 12px 0; width: 100%; position: sticky; top: 0; z-index: 1030;
        }
        .app-brand { color: #fff; line-height: 1.1; margin-right: 8px; }
        .app-brand .nama { font-weight: 800; font-size: 14px; letter-spacing: .5px; }
        .app-brand .sub  { font-size: 9px; opacity: .75; letter-spacing: .5px; text-transform: uppercase; }
        .qc-nav-btn {
            font-size: 12px; font-weight: 600; border-radius: 6px; padding: 6px 16px;
            border: 1.5px solid rgba(255,255,255,0.3); background: rgba(255,255,255,0.12);
            color: rgba(255,255,255,0.85); transition: all 0.2s ease; letter-spacing: 0.3px; position: relative;
        }
        .qc-nav-btn:hover { background: rgba(255,255,255,0.22); color: #fff; border-color: rgba(255,255,255,0.5); }
        .qc-nav-btn.active { background: #fff; color: var(--maroon); border-color: #fff; box-shadow: 0 2px 8px rgba(0,0,0,0.15); }
        .qc-nav-btn .badge-tunggu { position: absolute; top: -7px; right: -7px; font-size: 10px; background: #f5c518; color: #3d1010; }
        .nav-sep { width: 1px; background: rgba(255,255,255,0.3); height: 24px; margin: 0 4px; align-self: center; }
        .user-pill {
            background: rgba(255,255,255,0.15); border: 1px solid rgba(255,255,255,0.25);
            border-radius: 8px; padding: 5px 12px; display: flex; align-items: center; gap: 8px;
        }
        .user-pill .user-name { font-size: 12px; font-weight: 700; color: #fff; }
        .user-pill .role-badge {
            background: rgba(0,0,0,0.25); color: #fff; font-size: 9px; font-weight: 700; padding: 2px 7px;
            border-radius: 4px; text-transform: uppercase; letter-spacing: 0.5px;
        }
        .user-pill .role-badge.level-superadmin { background: #f5c518; color: #3d1010; }
        .user-pill .role-badge.level-admin      { background: #fff; color: var(--maroon); }
        .btn-logout {
            background: rgba(255,255,255,0.15); border: 1.5px solid rgba(255,255,255,0.4); color: #fff;
            font-size: 11px; font-weight: 700; border-radius: 6px; padding: 6px 14px; transition: all 0.2s;
        }
        .btn-logout:hover { background: #fff; color: var(--maroon); }

        /* FORM */
        .card-maroon-head { background: linear-gradient(135deg,#5a1414 0%,#7B1D1D 60%,#a83232 100%); border-radius: 6px 6px 0 0; }
        .lbl { font-size: 12px; font-weight: 500; color: #555; }
        .form-readonly { font-size: 12px; background: #f7f7f7 !important; color: #666; }
        .cs-table thead th { background: linear-gradient(90deg,#5a1414,#7B1D1D); color: #fff; font-size: 11px; vertical-align: middle; }
        .cs-table td { vertical-align: middle; font-size: 12px; }
        .cs-cat-row td { background: var(--maroon-xlt); color: var(--maroon-dk); font-weight: 700; font-size: 12px; }
        .cs-item-row.row-ng td { background: #fff5f5; }
        .cs-item-row.row-locked td { color: #888; }
        .hasil-sel { min-width: 90px; font-weight: 700; text-align: center; }
        .hasil-sel.locked { pointer-events: none; background: #f0f0f0; opacity: .75; }
        .foto-slot { border: 1.5px dashed #c9c9c9; border-radius: 8px; padding: 8px; background: #fafafa; text-align: center; height: 100%; }
        .foto-slot.terisi { border-style: solid; border-color: #198754; background: #f3fbf6; }
        .foto-slot.wajib-kosong { border-color: #dc3545; background: #fff5f5; }
        .foto-slot img { width: 100%; height: 130px; object-fit: cover; border-radius: 6px; display: none; cursor: pointer; }
        .foto-slot.ada-preview img { display: block; }
        .foto-slot .judul { font-size: 11px; font-weight: 700; color: var(--maroon); margin-bottom: 6px; }
        .progress-isi { height: 6px; }
        .btn-submit-cs {
            background: linear-gradient(135deg, var(--maroon) 0%, var(--maroon-lt) 100%); color: #fff; font-weight: 700;
            font-size: 13px; border: none; border-radius: 10px; padding: 10px 24px; letter-spacing: 0.5px;
            box-shadow: 0 4px 15px rgba(123,29,29,0.3); transition: all 0.2s;
        }
        .btn-submit-cs:hover { background: linear-gradient(135deg, var(--maroon-dk) 0%, var(--maroon) 100%); color: #fff; transform: translateY(-1px); }
        .btn-submit-cs:disabled { opacity: .6; transform: none; }

        /* APPROVAL */
        .pipeline-step { display:inline-flex; align-items:center; gap:4px; font-size:10px; font-weight:600; padding:3px 8px; border-radius:20px; border:1px solid #dee2e6; background:#f8f9fa; color:#6c757d; white-space:nowrap; }
        .pipeline-step.done   { background:#d1e7dd; color:#0a3622; border-color:#a3cfbb; }
        .pipeline-step.active { background:#fff3cd; color:#664d03; border-color:#ffc107; }
        .pipeline-step.reject { background:#f8d7da; color:#58151c; border-color:#f1aeb5; }
        .pipeline-arrow { color:#adb5bd; font-size:9px; margin:0 2px; }
        .approval-table th { font-size:11px; vertical-align:middle; background:linear-gradient(90deg,#5a1414,#7B1D1D); color:#fff; }
        .approval-table td { font-size:12px; vertical-align:middle; }
        .approval-table tr:hover td { background-color:#fdf5f5; transition: background 0.15s; }
        .excel-filter-btn { cursor:pointer; margin-left:4px; padding:2px 4px; }
        .excel-filter-panel {
            position:absolute; top:100%; left:0; z-index:2000; background:#fff; border:1px solid #d0d0d0; border-radius:6px;
            box-shadow:0 6px 18px rgba(0,0,0,0.2); padding:10px; min-width:200px; max-width:260px; margin-top:4px;
            color:#333; font-weight:normal; text-transform:none; letter-spacing:normal;
        }
        .excel-filter-list { max-height:180px; overflow-y:auto; border:1px solid #eee; border-radius:4px; padding:4px 6px; }
        .excel-filter-list label { display:block; font-size:12px; font-weight:normal; padding:2px 0; cursor:pointer; }
        .excel-filter-actions { font-size:11px; }
        .excel-filter-actions a { color:#7B1D1D; text-decoration:none; cursor:pointer; }
        .excel-filter-footer { display:flex; gap:6px; margin-top:8px; }
        .excel-filter-footer .btn { flex:1; font-size:11px; padding:4px 8px; }
        .badge-pending  { background-color:#ffc107; color:#212529; }
        .badge-approved { background-color:#198754; color:#fff; }
        .badge-rejected { background-color:#dc3545; color:#fff; }
        .badge-waiting  { background-color:#6c757d; color:#fff; }
        .btn-review { background:#e9ecef; color:#333; font-size:10px; padding:2px 8px; }
        .status-tabs .btn { font-size: 12px; background: #fff; border: 1px solid #ddd; color: #555; }
        .status-tabs .btn.active { background: var(--maroon); color: #fff; border-color: var(--maroon); }
        .status-tabs .btn .badge { background: rgba(0,0,0,.12); color: inherit; }
        .status-tabs .btn.tab-saya:not(.active) { border-color: #f5c518; }
        .status-tabs .btn.tab-saya .badge { background: #f5c518; color: #3d1010; }
        #modalRejectReason .modal-header { background: linear-gradient(90deg, var(--maroon-dk), var(--maroon)); color:#fff; }
        .detail-cat { background: var(--maroon-xlt); color: var(--maroon-dk); font-weight: 700; font-size: 12px; }
        .res-badge { font-size: 11px; font-weight: 700; min-width: 54px; display: inline-block; }
    </style>
</head>
<body>

<!-- ===================================================
     TOP NAVBAR
=================================================== -->
<div class="top-navbar d-flex justify-content-between align-items-center flex-wrap gap-2">
    <div class="d-flex gap-2 align-items-center flex-wrap">
        <div class="app-brand">
            <div class="nama"><i class="fa-solid fa-bolt me-1"></i><?php echo e(NAMA_APLIKASI); ?></div>
            <div class="sub"><?php echo e(JUDUL_DOKUMEN); ?></div>
        </div>
        <?php if ($is_operator): ?>
            <button type="button" class="btn qc-nav-btn active" id="btn-input" onclick="switchModule('input')">
                <i class="fa-solid fa-clipboard-list me-1"></i>Isi Checksheet
            </button>
            <button type="button" class="btn qc-nav-btn" id="btn-approval" onclick="switchModule('approval')">
                <i class="fa-solid fa-clock-rotate-left me-1"></i>Riwayat &amp; Status
            </button>
        <?php elseif ($lihat_tabel): ?>
            <button type="button" class="btn qc-nav-btn active" id="btn-approval" onclick="switchModule('approval')">
                <i class="fa-solid fa-clipboard-check me-1"></i>Approval Checksheet
                <?php if ($menunggu > 0): ?><span class="badge rounded-pill badge-tunggu" title="Menunggu approval Anda"><?php echo $menunggu; ?></span><?php endif; ?>
            </button>
        <?php endif; ?>
        <?php if ($hak['batch_pdf']): ?>
            <div class="nav-sep"></div>
            <a href="batch_pdf.php" class="btn qc-nav-btn"><i class="fa-solid fa-file-pdf me-1"></i>Batch PDF</a>
        <?php endif; ?>
        <?php if ($hak['kelola_master']): ?>
            <a href="kelola_master.php" class="btn qc-nav-btn"><i class="fa-solid fa-database me-1"></i>Kelola Master</a>
        <?php endif; ?>
    </div>

    <div class="d-flex align-items-center gap-2">
        <?php if ($hak['kelola_user']): ?>
        <a href="kelola_user.php" class="btn qc-nav-btn"><i class="fa-solid fa-users-gear me-1"></i>Kelola User</a>
        <?php endif; ?>
        <div class="user-pill">
            <i class="fa-solid fa-user-gear text-white opacity-75" style="font-size:13px;"></i>
            <span class="user-name"><?php echo e($akun['nama_lengkap']); ?></span>
            <span class="role-badge"><?php echo e(label_jabatan($akun['jabatan'])); ?></span>
            <span class="role-badge level-<?php echo e($level_akses); ?>"><?php echo e(label_level($level_akses)); ?></span>
        </div>
        <a href="ganti_password.php" class="btn btn-logout" title="Ganti Password"><i class="fa-solid fa-key"></i></a>
        <a href="logout.php" class="btn btn-logout" onclick="return confirm('Yakin ingin keluar?')">
            <i class="fa-solid fa-right-from-bracket me-1"></i>LOG OUT
        </a>
    </div>
</div>

<?php if ($is_operator): ?>
<!-- ===================================================
     OPERATOR — FORM INPUT CHECKSHEET
=================================================== -->
<div id="sec-input" class="module-section active-module">
    <div class="container-fluid pb-3">

        <!-- PANEL: DATA PERLU REWORK -->
        <div class="card mb-3 shadow-sm" id="cs_rework_panel" style="display:none;">
            <div class="card-header py-2 d-flex align-items-center justify-content-between flex-wrap gap-2" style="background:linear-gradient(90deg,#664d03,#997404);">
                <h6 class="m-0 fw-bold text-white"><i class="fa-solid fa-triangle-exclamation me-2"></i>DATA PERLU REWORK</h6>
                <div class="d-flex gap-2">
                    <input type="text" class="form-control form-control-sm rework-search-box" data-target="cs_rework_list" placeholder="Cari Engine No..." style="max-width:180px; font-size:12px;">
                    <button type="button" class="btn btn-sm fw-bold rework-search-btn" data-target="cs_rework_list" style="background:#fff;color:#664d03;">Cari</button>
                </div>
            </div>
            <div class="card-body p-2" id="cs_rework_list" style="max-height:280px; overflow-y:auto;"></div>
        </div>

        <form id="form-cs" enctype="multipart/form-data" autocomplete="off" novalidate>
            <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
            <input type="hidden" name="edit_id" id="cs_edit_id" value="">

            <!-- HEADER CARD -->
            <div class="card mb-3 shadow-sm">
                <div class="card-header py-0 border-0 card-maroon-head">
                    <div class="d-flex align-items-center justify-content-between gap-2 py-2 px-2">
                        <div class="d-flex align-items-center gap-2">
                            <i class="fa-solid fa-clipboard-list text-white" style="font-size:16px;"></i>
                            <h5 class="card-title m-0 fw-bold text-white" style="letter-spacing:0.8px;">FINAL CHECK SHEET GENERATOR SET</h5>
                        </div>
                        <span class="badge bg-warning text-dark" id="cs_mode_badge" style="display:none;"><i class="fa-solid fa-rotate me-1"></i>MODE REWORK</span>
                    </div>
                </div>
                <div class="card-body p-3">
                    <div class="row g-3">
                        <div class="col-md-4">
                            <div class="row mb-1">
                                <label class="col-sm-5 col-form-label col-form-label-sm lbl">Date of Report</label>
                                <div class="col-sm-7"><input type="text" id="cs_tanggal" class="form-control form-control-sm form-readonly" value="<?php echo date('d/m/Y'); ?>" readonly></div>
                            </div>
                            <div class="row mb-1">
                                <label class="col-sm-5 col-form-label col-form-label-sm lbl">Model <span class="text-danger">*</span></label>
                                <div class="col-sm-7">
                                    <select name="model" id="cs_model" class="form-select form-select-sm fw-bold cs-wajib" data-label="Model">
                                        <option value="">- Pilih Model -</option>
                                        <?php foreach ($models as $mn => $em): ?>
                                        <option value="<?php echo e($mn); ?>" data-engine="<?php echo e($em); ?>"><?php echo e($mn); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>
                            <div class="row mb-1">
                                <label class="col-sm-5 col-form-label col-form-label-sm lbl">Engine Model</label>
                                <div class="col-sm-7"><input type="text" id="cs_engine_model" class="form-control form-control-sm form-readonly" placeholder="Otomatis dari Model" readonly></div>
                            </div>
                            <div class="row mb-1">
                                <label class="col-sm-5 col-form-label col-form-label-sm lbl">Voltage <span class="text-danger">*</span></label>
                                <div class="col-sm-7">
                                    <select name="voltage" id="cs_voltage" class="form-select form-select-sm cs-wajib" data-label="Voltage">
                                        <option value="">- Pilih Voltage -</option>
                                        <?php foreach (PILIHAN_VOLTAGE as $v): ?><option value="<?php echo e($v); ?>"><?php echo e($v); ?></option><?php endforeach; ?>
                                    </select>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="row mb-1">
                                <label class="col-sm-5 col-form-label col-form-label-sm lbl">Frequency <span class="text-danger">*</span></label>
                                <div class="col-sm-7">
                                    <select name="frequency" id="cs_frequency" class="form-select form-select-sm cs-wajib" data-label="Frequency">
                                        <option value="">- Pilih Frequency -</option>
                                        <?php foreach (PILIHAN_FREQUENCY as $v): ?><option value="<?php echo e($v); ?>"><?php echo e($v); ?></option><?php endforeach; ?>
                                    </select>
                                </div>
                            </div>
                            <div class="row mb-1">
                                <label class="col-sm-5 col-form-label col-form-label-sm lbl">Destination <span class="text-danger">*</span></label>
                                <div class="col-sm-7"><input type="text" name="destination" id="cs_destination" class="form-control form-control-sm cs-wajib" data-label="Destination" maxlength="255" placeholder="Tujuan pengiriman"></div>
                            </div>
                            <div class="row mb-1">
                                <label class="col-sm-5 col-form-label col-form-label-sm lbl">Engine No. <span class="text-danger">*</span></label>
                                <div class="col-sm-7"><input type="text" name="engine_no" id="cs_engine_no" class="form-control form-control-sm fw-bold cs-wajib" data-label="Engine No." maxlength="100" placeholder="Ketik No. Mesin..."></div>
                            </div>
                            <div class="row mb-1">
                                <label class="col-sm-5 col-form-label col-form-label-sm lbl">Generator No. <span class="text-danger">*</span></label>
                                <div class="col-sm-7"><input type="text" name="generator_no" id="cs_generator_no" class="form-control form-control-sm cs-wajib" data-label="Generator No." maxlength="100" placeholder="Ketik No. Generator..."></div>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="row mb-1">
                                <label class="col-sm-4 col-form-label col-form-label-sm lbl">Frame No. <span class="text-danger">*</span></label>
                                <div class="col-sm-8"><input type="text" name="frame_no" id="cs_frame_no" class="form-control form-control-sm cs-wajib" data-label="Frame No." maxlength="100" placeholder="Nomor frame"></div>
                            </div>
                            <div class="row mb-1">
                                <label class="col-sm-4 col-form-label col-form-label-sm lbl">Operator</label>
                                <div class="col-sm-8"><input type="text" class="form-control form-control-sm form-readonly" value="<?php echo e($akun['nama_lengkap']); ?>" readonly></div>
                            </div>
                            <div class="row mb-1">
                                <label class="col-sm-4 col-form-label col-form-label-sm lbl">Remarks</label>
                                <div class="col-sm-8"><textarea name="noted" id="cs_noted" class="form-control form-control-sm" rows="3" maxlength="2000" placeholder="Catatan tambahan (opsional)..."></textarea></div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- CHECKLIST -->
            <div class="card mb-3 shadow-sm">
                <div class="card-body p-2">
                    <div class="d-flex align-items-center justify-content-between mb-2 px-1 flex-wrap gap-2">
                        <span class="fw-bold" style="font-size:13px; color:var(--maroon);">
                            <i class="fa-solid fa-list-check me-1"></i>CHECKLIST PEMERIKSAAN
                        </span>
                        <div class="d-flex align-items-center gap-2" style="min-width:240px;">
                            <span class="text-muted" style="font-size:11px; white-space:nowrap;" id="cs_item_count">0 / <?php echo $jml_item; ?> item terisi</span>
                            <div class="progress progress-isi flex-grow-1"><div class="progress-bar bg-success" id="cs_progress" style="width:0%"></div></div>
                        </div>
                    </div>
                    <div class="alert alert-warning py-1 px-2 mb-2" id="cs_rework_hint" style="display:none; font-size:11px;"></div>
                    <?php if (!$master): ?>
                    <div class="alert alert-danger mb-0">Master checklist masih kosong. Hubungi Superadmin.</div>
                    <?php else: ?>
                    <div class="table-responsive">
                    <table class="table table-sm table-bordered m-0 align-middle cs-table">
                        <thead>
                            <tr>
                                <th style="width:55px;" class="text-center">#</th>
                                <th>Inspection Item</th>
                                <th style="width:260px;" class="text-center">Hasil</th>
                            </tr>
                        </thead>
                        <tbody id="cs_tbody">
                        <?php foreach ($master as $kat): ?>
                            <tr class="cs-cat-row"><td class="text-center"><?php echo (int)$kat['no']; ?></td><td colspan="2"><?php echo e($kat['name']); ?></td></tr>
                            <?php foreach ($kat['items'] as $it): ?>
                            <tr class="cs-item-row" data-code="<?php echo e($it['code']); ?>">
                                <td class="text-center text-muted fw-bold"><?php echo (int)$kat['no'] . '.' . (int)$it['order']; ?></td>
                                <td class="fw-semibold item-label"><?php echo e($it['label']); ?></td>
                                <td>
                                    <select name="result[<?php echo e($it['code']); ?>]" class="form-select form-select-sm hasil-sel mx-auto" style="max-width:130px;">
                                        <option value="">Pilih</option>
                                        <option value="OK">OK</option>
                                        <option value="NG">NG</option>
                                        <option value="-">- (N/A)</option>
                                    </select>
                                    <textarea name="repair_note[<?php echo e($it['code']); ?>]" class="form-control form-control-sm mt-1 repair-note" style="font-size:10px; display:none;" rows="2" maxlength="500" placeholder="Catatan masalah / apa yang diperbaiki..."></textarea>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- FOTO DOKUMENTASI -->
            <div class="card mb-3 shadow-sm">
                <div class="card-header py-2" style="background:linear-gradient(90deg,#5a1414,#7B1D1D);">
                    <h6 class="m-0 fw-bold text-white" style="letter-spacing:0.5px;">
                        <i class="fa-solid fa-camera me-2"></i>FOTO DOKUMENTASI <span id="cs_foto_note" style="font-weight:400; font-size:11px;">(wajib <?php echo JUMLAH_FOTO; ?> foto)</span>
                    </h6>
                </div>
                <div class="card-body p-3">
                    <div class="row g-2">
                        <?php for ($n = 1; $n <= JUMLAH_FOTO; $n++): ?>
                        <div class="col-6 col-md">
                            <div class="foto-slot" id="slot_foto_<?php echo $n; ?>">
                                <div class="judul">Foto <?php echo $n; ?></div>
                                <img id="prev_foto_<?php echo $n; ?>" alt="Preview Foto <?php echo $n; ?>" onclick="window.open(this.src)">
                                <input type="file" name="foto_<?php echo $n; ?>" id="cs_foto_<?php echo $n; ?>" class="form-control form-control-sm mt-2 cs-foto"
                                       accept="image/jpeg,image/png,image/webp" capture="environment" data-n="<?php echo $n; ?>" style="font-size:10px;">
                                <div class="text-muted mt-1 foto-ket" style="font-size:10px;"></div>
                            </div>
                        </div>
                        <?php endfor; ?>
                    </div>
                </div>
            </div>

            <!-- STANDARD LIMIT SAMPLE FOR REFERENCES -->
            <div class="card mb-3 shadow-sm">
                <div class="card-header py-2" style="background:linear-gradient(90deg,#5a1414,#7B1D1D);">
                    <h6 class="m-0 fw-bold text-white" style="letter-spacing:0.5px;"><i class="fa-solid fa-image me-2"></i>STANDARD LIMIT SAMPLE FOR REFERENCES</h6>
                </div>
                <div class="card-body p-3">
                    <div class="row g-2">
                        <?php
                        $ref_any_missing = false;
                        for ($rf = 1; $rf <= 4; $rf++):
                            $ref_found = null;
                            foreach (['jpg', 'jpeg', 'png', 'webp'] as $ext) {
                                $cand = 'reference_photos/foto' . $rf . '.' . $ext;
                                if (is_file(__DIR__ . '/' . $cand)) { $ref_found = $cand; break; }
                            }
                            if (!$ref_found) $ref_any_missing = true;
                        ?>
                        <div class="col-6 col-md-3">
                            <?php if ($ref_found): ?>
                            <a href="<?php echo e($ref_found); ?>" target="_blank">
                                <img src="<?php echo e($ref_found); ?>" alt="Contoh Foto <?php echo $rf; ?>" class="w-100 rounded border" style="aspect-ratio:1/1; object-fit:cover;">
                            </a>
                            <div class="text-center text-muted mt-1" style="font-size:10px;">Contoh Foto <?php echo $rf; ?></div>
                            <?php else: ?>
                            <div class="border rounded d-flex flex-column align-items-center justify-content-center text-muted" style="aspect-ratio:1/1; background:#f5f5f5;">
                                <i class="fa-solid fa-camera fa-lg mb-1" style="opacity:0.4;"></i>
                                <span style="font-size:10px;">Contoh Foto <?php echo $rf; ?></span>
                            </div>
                            <?php endif; ?>
                        </div>
                        <?php endfor; ?>
                    </div>
                    <?php if ($ref_any_missing): ?>
                    <div class="text-muted mt-2" style="font-size:11px;">
                        <i class="fa-solid fa-circle-info me-1"></i>Placeholder sementara — foto contoh asli akan dipasang setelah tersedia (folder <code>reference_photos/</code>, nama <code>foto1.jpg</code> s/d <code>foto4.jpg</code>).
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- SUBMIT -->
            <div class="card shadow-sm bg-light mb-3">
                <div class="card-body d-flex justify-content-end align-items-center p-3 gap-3 flex-wrap">
                    <button type="button" class="btn btn-outline-danger btn-sm fw-bold" onclick="resetCsForm(true)">
                        <i class="fa-solid fa-rotate-left me-1"></i>Reset Form
                    </button>
                    <button type="submit" class="btn-submit-cs" id="btn_cs_submit">
                        <i class="fa-solid fa-paper-plane me-2"></i>SIMPAN CHECKSHEET
                    </button>
                </div>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php if ($lihat_tabel): ?>
<!-- ===================================================
     DASHBOARD APPROVAL / RIWAYAT
=================================================== -->
<div id="sec-approval" class="module-section <?php echo $is_operator ? '' : 'active-module'; ?>">
    <div class="container-fluid pb-3">
        <?php if ($hak['monitor']): ?>
        <div class="alert alert-secondary py-2 mb-3" style="font-size:12px;">
            <i class="fa-solid fa-eye me-1"></i>
            <strong>Mode Monitoring (<?php echo e(label_level($level_akses)); ?>)</strong> —
            Anda melihat semua data approval. Tombol Approve/Reject hanya muncul untuk jabatan approver (Foreman / Supervisor / Manager).
        </div>
        <?php elseif ($is_operator): ?>
        <div class="alert alert-light border py-2 mb-3" style="font-size:12px;">
            <i class="fa-solid fa-circle-info me-1 text-secondary"></i>
            Riwayat semua checksheet beserta status approval-nya (baca saja). Data yang direject diperbaiki lewat panel <strong>Data Perlu Rework</strong> di menu Isi Checksheet.
        </div>
        <?php endif; ?>
        <div class="card shadow-sm">
            <div class="card-header py-2 d-flex align-items-center justify-content-between flex-wrap gap-2 card-maroon-head">
                <h5 class="card-title m-0 fw-bold text-white"><i class="fa-solid fa-clipboard-check me-2"></i><?php echo $is_operator ? 'RIWAYAT' : 'APPROVAL'; ?> – FINAL CHECK SHEET GENERATOR SET</h5>
                <span class="badge" style="font-size:11px; background:rgba(255,255,255,0.2); color:#fff;">
                    Level: <strong><?php echo e(implode(' → ', array_keys(LEVEL_APPROVAL))); ?></strong>
                    <?php if ($role_apv): ?> · Anda: <strong><?php echo e($role_apv); ?></strong><?php endif; ?>
                </span>
            </div>
            <div class="card-body p-3">
                <?php renderApprovalTable($koneksi, $hak); ?>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<?php if (!$is_operator && !$lihat_tabel): ?>
<div class="container-fluid pt-3">
    <div class="alert alert-warning">
        <i class="fa-solid fa-circle-exclamation me-1"></i>
        Jabatan <strong><?php echo e(label_jabatan($akun['jabatan'])); ?></strong> dengan level
        <strong><?php echo e(label_level($level_akses)); ?></strong> belum punya menu di QC YTG.
        <?php if ($hak['kelola_user']): ?>Gunakan menu Kelola User di kanan atas.<?php else: ?>Hubungi Admin.<?php endif; ?>
    </div>
</div>
<?php endif; ?>

<!-- MODAL DETAIL DATA -->
<div class="modal fade" id="modalDetailData" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header py-2" style="background:linear-gradient(135deg,#5a1414,#7B1D1D);">
                <h5 class="modal-title fw-bold text-white"><i class="fa-solid fa-magnifying-glass me-2"></i><span id="modalDetailTitleText">Detail Data</span></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-3" id="modalDetailBody"></div>
            <div class="modal-footer" id="modalDetailFooter">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Tutup</button>
            </div>
        </div>
    </div>
</div>

<!-- MODAL REJECT -->
<div class="modal fade" id="modalRejectReason" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold"><i class="fa-solid fa-triangle-exclamation me-2"></i>Alasan Penolakan</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p class="text-muted mb-2" style="font-size:13px;">Isi alasan penolakan. Catatan ini akan terlihat oleh operator dan dikirim ke emailnya.</p>
                <textarea id="rejectReasonText" class="form-control" style="font-size:12px;" rows="4" maxlength="1000" placeholder="Contoh: Item Painting NG, foto frame kurang jelas..."></textarea>
                <div id="rejectReasonError" class="text-danger mt-1" style="font-size:12px; display:none;">
                    <i class="fa-solid fa-circle-exclamation me-1"></i>Alasan tidak boleh kosong.
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Batal</button>
                <button type="button" class="btn btn-danger fw-bold" id="btnKonfirmasiReject" onclick="submitReject()">
                    <i class="fa-solid fa-xmark me-1"></i>Konfirmasi Reject
                </button>
            </div>
        </div>
    </div>
</div>

<!-- MODAL VALIDASI -->
<div class="modal fade" id="validasiModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header" style="background:linear-gradient(135deg,#5a1414,#7B1D1D);">
                <h5 class="modal-title fw-bold text-white"><i class="fa-solid fa-triangle-exclamation me-2"></i><span id="validasiModalJudul">Data Belum Lengkap</span></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" id="validasiModalBody" style="font-size:13px;"></div>
            <div class="modal-footer">
                <button type="button" class="btn fw-bold" data-bs-dismiss="modal" style="background:#7B1D1D; color:#fff; border:none;">
                    <i class="fa-solid fa-pen me-1"></i>Lengkapi Data
                </button>
            </div>
        </div>
    </div>
</div>

<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
const CSRF        = <?php echo json_encode(csrf_token()); ?>;
const IS_OPERATOR = <?php echo $is_operator ? 'true' : 'false'; ?>;
const ROLE_APV    = <?php echo json_encode($role_apv); ?>;
const JUMLAH_FOTO = <?php echo JUMLAH_FOTO; ?>;
const JML_ITEM    = <?php echo (int)$jml_item; ?>;

// ---------------------------------------------------------------
// Umum
// ---------------------------------------------------------------
function escHtml(str) {
    return String(str === null || str === undefined ? '' : str)
        .replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#39;');
}
function showToast(type, msg) {
    var bg = type==='success'?'#198754':type==='warning'?'#ffc107':'#dc3545';
    var tc = type==='warning'?'#212529':'#fff';
    var d  = document.createElement('div');
    d.style.cssText='position:fixed;top:20px;right:20px;z-index:9999;padding:12px 20px;border-radius:6px;font-weight:600;font-size:13px;box-shadow:0 4px 12px rgba(0,0,0,.2);max-width:420px;transition:opacity .3s;';
    d.style.backgroundColor=bg; d.style.color=tc;
    d.innerHTML='<i class="fa-solid fa-'+(type==='success'?'circle-check':type==='warning'?'triangle-exclamation':'circle-xmark')+' me-2"></i>'+escHtml(msg);
    document.body.appendChild(d);
    setTimeout(function(){ d.style.opacity='0'; setTimeout(function(){ d.remove(); },300); }, type==='danger' ? 4500 : 2800);
}
function tampilModalPesan(judul, html) {
    document.getElementById('validasiModalJudul').textContent = judul;
    document.getElementById('validasiModalBody').innerHTML = html;
    bootstrap.Modal.getOrCreateInstance(document.getElementById('validasiModal')).show();
}

// Jaga sesi tetap hidup selama halaman terbuka (operator bisa lama mengisi form)
setInterval(function() {
    $.get('ping_session.php', function(res) {
        if (res && res.status === 'expired') showToast('danger', 'Sesi login sudah habis, silakan login ulang untuk melanjutkan.');
    }, 'json');
}, 5 * 60 * 1000);

// ---------------------------------------------------------------
// Pindah menu (Isi Checksheet / Riwayat / Approval)
// ---------------------------------------------------------------
function switchModule(name) {
    document.querySelectorAll('.qc-nav-btn').forEach(function(b){ b.classList.remove('active'); });
    document.querySelectorAll('.module-section').forEach(function(s){ s.classList.remove('active-module'); });
    var btn = document.getElementById('btn-' + name);
    if (btn) btn.classList.add('active');
    var sec = document.getElementById('sec-' + name);
    if (sec) sec.classList.add('active-module');
}
function saveTabState(name) { sessionStorage.setItem('ytgTab', name); }
function reloadKeepTab() { saveTabState('approval'); location.reload(); }

$(function() {
    var params = new URLSearchParams(window.location.search);
    var adaFilter = false;
    params.forEach(function(v, k){ if (k.indexOf('flt_') === 0 || k.indexOf('pg_') === 0) adaFilter = true; });
    var tab = sessionStorage.getItem('ytgTab');
    sessionStorage.removeItem('ytgTab');
    if (IS_OPERATOR && (tab === 'approval' || adaFilter)) switchModule('approval');
    if (window.location.hash === '#riwayat' && IS_OPERATOR) switchModule('approval');

    if (params.get('cs_success') === '1') {
        showToast('success', 'Checksheet berhasil disimpan! Menunggu approval Foreman.');
        history.replaceState(null, '', window.location.pathname);
    }
    if (params.get('cs_rework_success') === '1') {
        showToast('success', 'Rework berhasil disimpan! Menunggu approval ulang dari Foreman.');
        history.replaceState(null, '', window.location.pathname);
    }
});

// ---------------------------------------------------------------
// Filter ala Excel (server-side lewat parameter GET)
// ---------------------------------------------------------------
function toggleFilterPanel(id) {
    document.querySelectorAll('.excel-filter-panel').forEach(function(p){ if (p.id !== id) p.style.display = 'none'; });
    var panel = document.getElementById(id);
    if (panel) panel.style.display = (panel.style.display === 'none' || !panel.style.display) ? 'block' : 'none';
}
function closeFilterPanel(btn) { btn.closest('.excel-filter-panel').style.display = 'none'; }
function filterPanelSearch(input) {
    var q = input.value.toLowerCase();
    input.closest('.excel-filter-panel').querySelectorAll('.excel-filter-list label').forEach(function(lbl) {
        lbl.style.display = lbl.textContent.toLowerCase().indexOf(q) !== -1 ? '' : 'none';
    });
}
function checkAllInPanel(link) {
    link.closest('.excel-filter-panel').querySelectorAll('.excel-filter-list label').forEach(function(lbl) {
        if (lbl.style.display !== 'none') lbl.querySelector('input').checked = true;
    });
}
function uncheckAllInPanel(link) {
    link.closest('.excel-filter-panel').querySelectorAll('.excel-filter-list input').forEach(function(cb){ cb.checked = false; });
}
document.addEventListener('click', function(e) {
    if (!e.target.closest('.excel-filter-panel') && !e.target.closest('.excel-filter-btn')) {
        document.querySelectorAll('.excel-filter-panel').forEach(function(p){ p.style.display = 'none'; });
    }
});
function navigateWithFilter(filterPfx, updates) {
    saveTabState('approval');
    var params = new URLSearchParams(window.location.search);
    Object.keys(updates).forEach(function(key) {
        var hapus = [];
        params.forEach(function(v, k){ if (k === key || k === key + '[]') hapus.push(k); });
        hapus.forEach(function(k){ params.delete(k); });
    });
    params.delete('pg_' + filterPfx);
    Object.keys(updates).forEach(function(key) {
        var val = updates[key];
        if (Array.isArray(val)) val.forEach(function(v){ params.append(key + '[]', v); });
        else if (val !== '' && val !== null && val !== undefined) params.set(key, val);
    });
    var qs = params.toString();
    window.location.href = 'index.php' + (qs ? '?' + qs : '');
}
function applyExcelFilter(filterPfx, paramName, btn) {
    var checked = [];
    btn.closest('.excel-filter-panel').querySelectorAll('.excel-filter-list input:checked').forEach(function(cb){ checked.push(cb.value); });
    var u = {}; u[paramName] = checked;
    navigateWithFilter(filterPfx, u);
}
function applyExcelDateFilter(filterPfx) {
    var u = {};
    u['flt_datefrom_' + filterPfx] = document.getElementById('datefrom_' + filterPfx).value;
    u['flt_dateto_' + filterPfx]   = document.getElementById('dateto_' + filterPfx).value;
    navigateWithFilter(filterPfx, u);
}
function applyExcelSearch(filterPfx) {
    var u = {}; u['flt_engineno_' + filterPfx] = document.getElementById('engineno_' + filterPfx).value.trim();
    navigateWithFilter(filterPfx, u);
}

// ---------------------------------------------------------------
// Approve / Reject (role diambil server dari jabatan login)
// ---------------------------------------------------------------
function doApprove(id) {
    if (!confirm('Yakin ingin APPROVE data ini sebagai ' + ROLE_APV + '?')) return;
    $.post('proses_approve.php', { action: 'approve', id: id, csrf_token: CSRF }, function(res) {
        if (res.status === 'ok') { showToast('success', 'Data berhasil di-approve!'); setTimeout(reloadKeepTab, 1200); }
        else showToast('danger', 'Gagal: ' + (res.message || 'error'));
    }, 'json').fail(function(xhr) { showToast('danger', 'Koneksi gagal (' + xhr.status + ').'); });
}
var _rejectId = 0;
function openRejectModal(id) {
    _rejectId = id;
    document.getElementById('rejectReasonText').value = '';
    document.getElementById('rejectReasonError').style.display = 'none';
    bootstrap.Modal.getOrCreateInstance(document.getElementById('modalRejectReason')).show();
}
function submitReject() {
    var reason = document.getElementById('rejectReasonText').value.trim();
    if (!reason) { document.getElementById('rejectReasonError').style.display = 'block'; return; }
    var btn = document.getElementById('btnKonfirmasiReject');
    btn.disabled = true;
    $.post('proses_approve.php', { action: 'reject', id: _rejectId, reason: reason, csrf_token: CSRF }, function(res) {
        bootstrap.Modal.getOrCreateInstance(document.getElementById('modalRejectReason')).hide();
        if (res.status === 'ok') { showToast('warning', 'Data berhasil di-reject.'); setTimeout(reloadKeepTab, 1200); }
        else showToast('danger', 'Gagal: ' + (res.message || 'error'));
    }, 'json').fail(function() { showToast('danger', 'Koneksi gagal.'); })
      .always(function() { btn.disabled = false; });
}

// ---------------------------------------------------------------
// Detail / Review checksheet
// ---------------------------------------------------------------
function infoItem(label, value) {
    return '<div class="col-md-3 col-6 mb-1"><div style="font-size:10px;color:#7B1D1D;font-weight:600;">' + escHtml(label) +
           '</div><div style="font-size:12px;color:#333;">' + (value ? escHtml(value) : '-') + '</div></div>';
}
function badgeHasil(r) {
    var map = { 'OK': ['#198754', '#fff'], 'NG': ['#dc3545', '#fff'], 'Rework': ['#e0a800', '#212529'], '-': ['#adb5bd', '#fff'] };
    var c = map[r] || ['#f0f0f0', '#666'];
    return '<span class="badge res-badge" style="background:' + c[0] + ';color:' + c[1] + ';">' + escHtml(r || '-') + '</span>';
}
function lihatDetail(id, readOnly) {
    var modal = bootstrap.Modal.getOrCreateInstance(document.getElementById('modalDetailData'));
    document.getElementById('modalDetailTitleText').textContent = readOnly ? 'Review Data (Read Only)' : 'Detail Data';
    document.getElementById('modalDetailBody').innerHTML = '<div class="text-center py-4"><div class="spinner-border" style="color:#7B1D1D;"></div><div class="mt-2 text-muted">Memuat data...</div></div>';
    document.getElementById('modalDetailFooter').innerHTML = '<button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Tutup</button>';
    modal.show();

    $.get('get_detail_approval.php', { id: id }, function(res) {
        if (!res || res.status !== 'ok') {
            document.getElementById('modalDetailBody').innerHTML = '<div class="alert alert-danger">Gagal memuat data: ' + escHtml(res && res.message ? res.message : 'respon tidak valid') + '</div>';
            return;
        }
        var row = res.row, html = '';
        html += '<div class="row g-2 mb-2">';
        html += infoItem('Date of Report', row.inspect_date_fmt) + infoItem('Model', row.model) + infoItem('Engine Model', row.engine_model) + infoItem('Engine No.', row.engine_no);
        html += infoItem('Generator No.', row.generator_no) + infoItem('Frame No.', row.frame_no) + infoItem('Voltage', row.voltage) + infoItem('Frequency', row.frequency);
        html += infoItem('Destination', row.destination) + infoItem('Operator', row.operator_name) + infoItem('Disubmit', row.created_at_fmt);
        html += infoItem('Rework', parseInt(row.is_reworked, 10) === 1 ? ('Ya, oleh ' + (row.reworked_by || '-') + ' · ' + row.reworked_at_fmt) : 'Tidak');
        html += '</div>';
        if (row.noted) html += '<div class="alert alert-light border py-2 mb-2" style="font-size:12px;"><strong>Remarks:</strong> ' + escHtml(row.noted).replace(/\n/g, '<br>') + '</div>';

        // Ringkasan hasil
        var hitung = { 'OK': 0, 'NG': 0, 'Rework': 0, '-': 0 };
        res.checklist.forEach(function(k){ k.items.forEach(function(it){ if (hitung[it.result] !== undefined) hitung[it.result]++; }); });
        html += '<div class="d-flex gap-2 flex-wrap mb-2" style="font-size:12px;">';
        Object.keys(hitung).forEach(function(k){ html += '<span>' + badgeHasil(k) + ' <strong>' + hitung[k] + '</strong></span>'; });
        html += '</div>';

        // Checklist per kategori
        html += '<div class="table-responsive mb-3"><table class="table table-sm table-bordered mb-0" style="font-size:12px;">';
        html += '<thead><tr style="background:linear-gradient(90deg,#5a1414,#7B1D1D);color:#fff;"><th style="width:55px;" class="text-center">#</th><th>Inspection Item</th><th style="width:90px;" class="text-center">Hasil</th><th>Catatan</th></tr></thead><tbody>';
        res.checklist.forEach(function(k) {
            html += '<tr class="detail-cat"><td class="text-center">' + k.no + '</td><td colspan="3">' + escHtml(k.name) + '</td></tr>';
            k.items.forEach(function(it) {
                var ng = it.result === 'NG';
                html += '<tr' + (ng ? ' style="background:#fff5f5;"' : '') + '><td class="text-center text-muted">' + k.no + '.' + it.order + '</td>' +
                        '<td>' + escHtml(it.label) + '</td><td class="text-center">' + badgeHasil(it.result) + '</td>' +
                        '<td class="' + (ng ? 'text-danger' : 'text-muted') + '" style="font-size:11px;">' + escHtml(it.repair_note || '') + '</td></tr>';
            });
        });
        html += '</tbody></table></div>';

        // Foto
        html += '<div class="fw-bold mb-1" style="color:#7B1D1D;font-size:12px;"><i class="fa-solid fa-camera me-1"></i>Foto Dokumentasi</div><div class="row g-2 mb-3">';
        res.foto.forEach(function(f) {
            html += '<div class="col-6 col-md"><div class="border rounded p-1 text-center" style="font-size:10px;">' +
                    (f.url ? '<img src="' + escHtml(f.url) + '" style="width:100%;height:120px;object-fit:cover;border-radius:4px;cursor:pointer;" onclick="window.open(this.src)">' :
                             '<div class="text-muted d-flex align-items-center justify-content-center" style="height:120px;background:#f5f5f5;">Tidak ada foto</div>') +
                    '<div class="mt-1 text-muted">Foto ' + f.n + '</div></div></div>';
        });
        html += '</div>';

        // Riwayat approval
        html += '<div class="fw-bold mb-1" style="color:#7B1D1D;font-size:12px;"><i class="fa-solid fa-signature me-1"></i>Approval</div>';
        html += '<table class="table table-sm table-bordered mb-0" style="font-size:12px;"><thead><tr class="table-light"><th>Level</th><th>Status</th><th>Oleh</th><th>Waktu</th><th>Catatan</th></tr></thead><tbody>';
        res.approvals.forEach(function(a) {
            var st = a.status === 'approved' ? '<span class="badge badge-approved">Approved</span>' :
                     a.status === 'rejected' ? '<span class="badge badge-rejected">Rejected</span>' :
                     (res.next === a.role ? '<span class="badge badge-pending">Menunggu</span>' : '<span class="badge badge-waiting">Belum</span>');
            html += '<tr><td class="fw-semibold">' + escHtml(a.role) + '</td><td>' + st + '</td><td>' + escHtml(a.oleh || '-') + '</td><td>' + escHtml(a.waktu || '-') + '</td><td class="text-danger">' + escHtml(a.catatan || '') + '</td></tr>';
        });
        html += '</tbody></table>';
        document.getElementById('modalDetailBody').innerHTML = html;

        var footer = '<a class="btn btn-outline-danger me-auto" href="download_pdf.php?id=' + id + '" target="_blank"><i class="fa-solid fa-file-pdf me-1"></i>Download PDF</a>';
        footer += '<button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Tutup</button>';
        if (!readOnly) {
            footer += '<button class="btn btn-success fw-bold ms-2" onclick="bootstrap.Modal.getInstance(document.getElementById(\'modalDetailData\')).hide(); doApprove(' + id + ');"><i class="fa-solid fa-check me-1"></i>Approve</button>';
            footer += '<button class="btn btn-danger fw-bold ms-2" onclick="bootstrap.Modal.getInstance(document.getElementById(\'modalDetailData\')).hide(); openRejectModal(' + id + ');"><i class="fa-solid fa-xmark me-1"></i>Reject</button>';
        }
        document.getElementById('modalDetailFooter').innerHTML = footer;
    }, 'json').fail(function(xhr) {
        document.getElementById('modalDetailBody').innerHTML = '<div class="alert alert-danger">Gagal memuat data (' + xhr.status + '). Coba lagi.</div>';
    });
}

<?php if ($is_operator): ?>
// ---------------------------------------------------------------
// FORM OPERATOR
// ---------------------------------------------------------------
var REWORK_MODE = false;

function warnaHasil(sel) {
    var v = sel.value;
    sel.style.setProperty('color', v === 'NG' ? '#dc3545' : (v === 'OK' ? '#198754' : (v === 'Rework' ? '#b58900' : '#333')), 'important');
}
function updateProgress() {
    var sels = document.querySelectorAll('#cs_tbody .hasil-sel:not(:disabled)');
    var isi = 0;
    sels.forEach(function(s){ if (s.value !== '') isi++; });
    document.getElementById('cs_item_count').textContent = isi + ' / ' + sels.length + ' item terisi';
    document.getElementById('cs_progress').style.width = (sels.length ? Math.round(isi * 100 / sels.length) : 0) + '%';
}
$(document).on('change', '#cs_tbody .hasil-sel', function() {
    warnaHasil(this);
    var $note = $(this).siblings('.repair-note');
    var v = this.value;
    $(this).closest('tr').toggleClass('row-ng', v === 'NG');
    if (v === 'NG' || v === 'Rework') { $note.slideDown(150); }
    else { $note.slideUp(150, function(){ $note.val(''); }); }
    $(this).css('border-color', '');
    updateProgress();
});
$('#cs_model').on('change', function() {
    $('#cs_engine_model').val($(this).find(':selected').data('engine') || '');
});
$(document).on('input change', '.cs-wajib', function(){ $(this).css('border-color', ''); });

// Preview foto
$(document).on('change', '.cs-foto', function() {
    var n = this.dataset.n, file = this.files[0];
    var slot = document.getElementById('slot_foto_' + n), img = document.getElementById('prev_foto_' + n);
    slot.classList.remove('wajib-kosong');
    if (!file) {
        if (!img.dataset.lama) { img.removeAttribute('src'); slot.classList.remove('ada-preview', 'terisi'); }
        else { img.src = img.dataset.lama; }
        return;
    }
    if (!/^image\/(jpeg|png|webp)$/.test(file.type)) {
        showToast('danger', 'Foto ' + n + ' harus JPG, PNG, atau WEBP.');
        this.value = '';
        return;
    }
    var reader = new FileReader();
    reader.onload = function(e) { img.src = e.target.result; slot.classList.add('ada-preview', 'terisi'); };
    reader.readAsDataURL(file);
});

function resetCsForm(tanya) {
    if (tanya && !confirm('Reset form checksheet? Semua isian akan dikosongkan.')) return;
    var form = document.getElementById('form-cs');
    form.reset();
    REWORK_MODE = false;
    $('#cs_edit_id').val('');
    $('#cs_engine_model').val('');
    $('#cs_tanggal').val('<?php echo date('d/m/Y'); ?>');
    $('#cs_mode_badge, #cs_rework_hint').hide();
    $('#cs_foto_note').text('(wajib ' + JUMLAH_FOTO + ' foto)');
    $('#cs_tbody .hasil-sel').each(function() {
        $(this).removeClass('locked').removeAttr('tabindex').css('border-color', '');
        $(this).find('option[value="Rework"]').remove();
        warnaHasil(this);
    });
    $('#cs_tbody .cs-lama').remove();
    $('#cs_tbody tr').removeClass('row-ng row-locked').show();
    $('#cs_tbody .hasil-sel').prop('disabled', false);
    $('#cs_tbody .repair-note').val('').hide().prop('readonly', false);
    $('.foto-slot').removeClass('ada-preview terisi wajib-kosong');
    $('.foto-slot img').removeAttr('src').removeAttr('data-lama');
    $('.foto-ket').text('');
    $('.cs-wajib').css('border-color', '');
    $('#btn_cs_submit').html('<i class="fa-solid fa-paper-plane me-2"></i>SIMPAN CHECKSHEET').css('background', '');
    updateProgress();
}

function validateCsForm() {
    var kosongHeader = [], kosongItem = [], kosongFoto = [], firstBad = null;
    $('.cs-wajib').each(function() {
        if (!$(this).val() || !$(this).val().trim()) {
            kosongHeader.push($(this).data('label'));
            $(this).css('border-color', '#dc3545');
            firstBad = firstBad || this;
        }
    });
    $('#cs_tbody .hasil-sel:not(:disabled)').each(function() {
        if (this.value === '') {
            kosongItem.push($(this).closest('tr').find('.item-label').text().trim());
            $(this).css('border-color', '#dc3545');
            firstBad = firstBad || this;
        }
    });
    if (!REWORK_MODE) {
        for (var n = 1; n <= JUMLAH_FOTO; n++) {
            var inp = document.getElementById('cs_foto_' + n);
            if (!inp.files || !inp.files.length) {
                kosongFoto.push('Foto ' + n);
                document.getElementById('slot_foto_' + n).classList.add('wajib-kosong');
                firstBad = firstBad || inp;
            }
        }
    }
    if (!kosongHeader.length && !kosongItem.length && !kosongFoto.length) return true;

    var html = '';
    if (kosongHeader.length) html += '<p class="mb-1">Data header wajib diisi:</p><ul class="mb-3" style="padding-left:18px;">' + kosongHeader.map(function(m){ return '<li>' + escHtml(m) + '</li>'; }).join('') + '</ul>';
    if (kosongItem.length) {
        var li = kosongItem.slice(0, 15).map(function(m){ return '<li>' + escHtml(m) + '</li>'; }).join('');
        if (kosongItem.length > 15) li += '<li>... dan ' + (kosongItem.length - 15) + ' item lainnya</li>';
        html += '<p class="mb-1">Hasil checklist wajib dipilih (OK / NG / -) untuk semua item. Belum dipilih:</p><ul class="mb-3" style="padding-left:18px;">' + li + '</ul>';
    }
    if (kosongFoto.length) html += '<p class="mb-1">Foto dokumentasi wajib diisi:</p><ul class="mb-0" style="padding-left:18px;">' + kosongFoto.map(function(m){ return '<li>' + m + '</li>'; }).join('') + '</ul>';
    tampilModalPesan('Data Belum Lengkap', html);
    if (firstBad) firstBad.scrollIntoView({ behavior: 'smooth', block: 'center' });
    return false;
}

$('#form-cs').on('submit', function(e) {
    e.preventDefault();
    if (!validateCsForm()) return;
    var ng = $('#cs_tbody .hasil-sel').filter(function(){ return this.value === 'NG'; }).length;
    var tanya = REWORK_MODE ? 'Simpan hasil REWORK? Approval akan dimulai lagi dari Foreman.' : 'Simpan checksheet ini?';
    if (ng > 0) tanya += '\n\nMasih ada ' + ng + ' item NG.';
    if (!confirm(tanya)) return;

    var btn = document.getElementById('btn_cs_submit');
    var labelAsli = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Menyimpan...';
    fetch('simpan_checksheet.php', { method: 'POST', body: new FormData(this), credentials: 'same-origin' })
        .then(function(r) { return r.json(); })
        .then(function(res) {
            if (res.status === 'ok') {
                window.location.href = 'index.php?' + (res.mode === 'rework' ? 'cs_rework_success=1' : 'cs_success=1');
                return;
            }
            btn.disabled = false; btn.innerHTML = labelAsli;
            tampilModalPesan('Gagal Menyimpan', '<p class="mb-0">' + escHtml(res.message || 'Terjadi kesalahan.') + '</p>');
        })
        .catch(function() {
            btn.disabled = false; btn.innerHTML = labelAsli;
            tampilModalPesan('Gagal Menyimpan', '<p class="mb-0">Koneksi ke server gagal atau sesi habis. Data di form masih ada, coba simpan lagi.</p>');
        });
});

// ---------------------------------------------------------------
// DATA PERLU REWORK
// ---------------------------------------------------------------
function loadReworkList() {
    $.get('ambil_rework_list.php', function(res) {
        if (!res || res.status !== 'ok' || !res.list || !res.list.length) { $('#cs_rework_panel').hide(); return; }
        var html = '<div class="table-responsive"><table class="table table-sm table-bordered mb-0" style="font-size:12px;">';
        html += '<thead style="position:sticky; top:0; z-index:1;"><tr style="background:#f8f9fa;"><th>Engine No.</th><th>Model</th><th>Tgl</th><th>Operator</th><th>Direject oleh</th><th>Alasan</th><th style="width:120px;">Aksi</th></tr></thead><tbody>';
        res.list.forEach(function(it) {
            html += '<tr data-engine-no="' + escHtml(String(it.engine_no).toLowerCase()) + '">' +
                    '<td class="fw-bold">' + escHtml(it.engine_no) + '</td><td>' + escHtml(it.model) + '</td><td>' + escHtml(it.tgl) + '</td>' +
                    '<td>' + escHtml(it.operator_name || '-') + '</td><td>' + escHtml(it.rejected_by) + '<div class="text-muted" style="font-size:10px;">' + escHtml(it.rejected_at) + '</div></td>' +
                    '<td class="text-danger">' + escHtml(it.rejection_note || '-') + '</td>' +
                    '<td><button type="button" class="btn btn-sm fw-bold" style="background:#997404;color:#fff;" onclick="loadForRework(' + it.id + ')"><i class="fa-solid fa-pen me-1"></i>Edit &amp; Rework</button></td></tr>';
        });
        html += '</tbody></table></div>';
        $('#cs_rework_list').html(html);
        $('#cs_rework_panel').show();
    }, 'json').fail(function(){ $('#cs_rework_panel').hide(); });
}
function filterReworkList(targetId) {
    var q = $('.rework-search-box[data-target="' + targetId + '"]').val().trim().toLowerCase();
    $('#' + targetId + ' tbody tr').each(function() {
        $(this).toggle(!q || ($(this).attr('data-engine-no') || '').indexOf(q) !== -1);
    });
}
$(document).on('click', '.rework-search-btn', function(){ filterReworkList($(this).data('target')); });
$(document).on('keypress', '.rework-search-box', function(e){ if (e.which === 13) filterReworkList($(this).data('target')); });

function loadForRework(id) {
    switchModule('input');
    $.get('get_detail_approval.php', { id: id }, function(res) {
        if (!res || res.status !== 'ok') { showToast('danger', 'Gagal memuat data: ' + (res && res.message ? res.message : 'error')); return; }
        resetCsForm(false);
        REWORK_MODE = true;
        var row = res.row;
        $('#cs_edit_id').val(id);
        $('#cs_tanggal').val(row.inspect_date_fmt);
        $('#cs_model').val(row.model).trigger('change');
        if (!$('#cs_model').val()) {   // model lama sudah dihapus dari master
            $('#cs_model').append($('<option>').val(row.model).text(row.model + ' (tidak ada di master)').attr('data-engine', row.engine_model)).val(row.model).trigger('change');
        }
        $('#cs_voltage').val(row.voltage);
        $('#cs_frequency').val(row.frequency);
        $('#cs_destination').val(row.destination);
        $('#cs_engine_no').val(row.engine_no);
        $('#cs_generator_no').val(row.generator_no);
        $('#cs_frame_no').val(row.frame_no);
        $('#cs_noted').val(row.noted || '');

        // Isi checklist dari data tersimpan. Item NG bisa diubah, item lain dikunci
        // (kalau tidak ada item NG sama sekali, semua item boleh diubah).
        var simpan = {};
        res.checklist.forEach(function(k){ k.items.forEach(function(it){ simpan[it.code] = it; }); });
        var adaNG = Object.keys(simpan).some(function(c){ return simpan[c].result === 'NG'; });
        // Item yang tersimpan di data ini tapi sudah dihapus dari master: tampilkan juga,
        // supaya item NG-nya tetap bisa diperbaiki (server memeriksa item dari data tersimpan).
        var adaDiForm = {};
        $('#cs_tbody .cs-item-row').each(function(){ adaDiForm[$(this).data('code')] = true; });
        var hilang = Object.keys(simpan).filter(function(c){ return !adaDiForm[c]; });
        if (hilang.length) {
            $('#cs_tbody').append('<tr class="cs-cat-row cs-lama"><td class="text-center">*</td><td colspan="2">Item lama (sudah tidak ada di master)</td></tr>');
            hilang.forEach(function(c) {
                var $tpl = $('#cs_tbody .cs-item-row').first().clone();
                $tpl.addClass('cs-lama').attr('data-code', c).removeData('code').show();
                $tpl.find('td').first().text(c.replace('-', '.'));
                $tpl.find('.item-label').text(simpan[c].label);
                $tpl.find('.hasil-sel').attr('name', 'result[' + c + ']').prop('disabled', false).removeClass('locked').removeAttr('tabindex').val('');
                $tpl.find('.repair-note').attr('name', 'repair_note[' + c + ']').val('').hide().prop('readonly', false);
                $('#cs_tbody').append($tpl);
            });
        }
        $('#cs_tbody .cs-item-row').each(function() {
            var code = $(this).data('code'), it = simpan[code];
            var $sel = $(this).find('.hasil-sel'), $note = $(this).find('.repair-note');
            if (!$sel.find('option[value="Rework"]').length) $sel.find('option[value="NG"]').after('<option value="Rework">Rework</option>');
            if (!it) { $(this).hide(); $sel.prop('disabled', true); return; }   // item baru di master, tidak ada di data lama
            $sel.val(it.result); warnaHasil($sel[0]);
            $note.val(it.repair_note || '');
            if (it.repair_note || it.result === 'NG' || it.result === 'Rework') $note.show();
            var bisa = !adaNG || it.result === 'NG';
            $(this).toggleClass('row-ng', it.result === 'NG').toggleClass('row-locked', !bisa);
            if (!bisa) { $sel.addClass('locked').attr('tabindex', '-1'); $note.prop('readonly', true); }
        });

        // Judul kategori yang semua itemnya tersembunyi (kategori baru di master) ikut disembunyikan
        $('#cs_tbody .cs-cat-row').each(function() {
            var $isi = $(this).nextUntil('.cs-cat-row');
            if ($isi.length && !$isi.filter(function(){ return this.style.display !== 'none'; }).length) $(this).hide();
        });

        // Foto lama ditampilkan, upload baru opsional
        res.foto.forEach(function(f) {
            var img = document.getElementById('prev_foto_' + f.n), slot = document.getElementById('slot_foto_' + f.n);
            if (f.url) { img.src = f.url; img.dataset.lama = f.url; slot.classList.add('ada-preview', 'terisi'); }
            $(slot).find('.foto-ket').text(f.url ? 'Pilih file hanya jika ingin mengganti' : 'Belum ada foto');
        });
        $('#cs_foto_note').text('(opsional saat rework — foto lama tetap dipakai kalau tidak diganti)');

        var alasan = '';
        res.approvals.forEach(function(a){ if (a.status === 'rejected') alasan = a.role + (a.oleh ? ' (' + a.oleh + ')' : '') + ': ' + (a.catatan || '-'); });
        $('#cs_rework_hint').html('<i class="fa-solid fa-circle-info me-1"></i><strong>Direject ' + escHtml(alasan) + '</strong><br>' +
            (adaNG ? 'Hanya item <strong>NG</strong> yang bisa diubah — ganti ke <strong>Rework</strong> setelah diperbaiki. Item lain terkunci.'
                   : 'Tidak ada item NG, jadi semua item boleh diubah.')).show();
        $('#cs_mode_badge').show();
        $('#btn_cs_submit').html('<i class="fa-solid fa-rotate me-2"></i>UPDATE (REWORK)').css('background', '#997404');
        updateProgress();
        showToast('warning', 'Mode Rework: perbaiki data lalu klik UPDATE (REWORK).');
        $('html, body').animate({ scrollTop: $('#form-cs').offset().top - 80 }, 300);
    }, 'json').fail(function(){ showToast('danger', 'Gagal menghubungi server.'); });
}

$(function() {
    updateProgress();
    loadReworkList();
});
<?php endif; ?>
</script>
</body>
</html>
