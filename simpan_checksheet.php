<?php
/**
 * Simpan checksheet baru / hasil rework (AJAX dari form operator, jawaban JSON).
 *
 * Baru   : semua item checklist wajib dipilih (OK / NG / -), 5 foto wajib.
 *          Engine No. tidak boleh sudah punya checksheet (kalau checksheet terakhirnya
 *          direject, perbaiki lewat "Edit & Rework", bukan input baru).
 * Rework : hanya untuk checksheet yang sedang direject. Item NG bisa diubah (OK / Rework / NG / -),
 *          item lain terkunci (kalau tidak ada item NG sama sekali, semua item boleh diubah).
 *          Foto opsional (yang tidak diganti tetap dipakai). Setelah disimpan, semua approval
 *          dihapus sehingga alur approval mulai lagi dari Foreman.
 */
require_once __DIR__ . '/checksheet_helper.php';

$akun = wajib_login_json();

function gagal($pesan, $extra = []) {
    echo json_encode(['status' => 'error', 'message' => $pesan] + $extra);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') gagal('Metode tidak valid.');
if (empty($_POST) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    gagal('Ukuran total foto terlalu besar untuk server (batas ' . ini_get('post_max_size') . '). Kecilkan resolusi kamera lalu coba lagi.');
}
if (!csrf_cek($_POST['csrf_token'] ?? '')) gagal('Sesi formulir kedaluwarsa. Muat ulang halaman lalu isi lagi.');
if ($akun['jabatan'] !== 'operator') gagal('Hanya Operator Checksheet yang bisa mengisi checksheet.');

// ---------------------------------------------------------------
// Header
// ---------------------------------------------------------------
$edit_id     = (int)($_POST['edit_id'] ?? 0);
$model       = trim((string)($_POST['model'] ?? ''));
$voltage     = trim((string)($_POST['voltage'] ?? ''));
$frequency   = trim((string)($_POST['frequency'] ?? ''));
$destination = trim((string)($_POST['destination'] ?? ''));
$engine_no   = trim((string)($_POST['engine_no'] ?? ''));
$generator   = trim((string)($_POST['generator_no'] ?? ''));
$frame_no    = trim((string)($_POST['frame_no'] ?? ''));
$noted       = trim((string)($_POST['noted'] ?? ''));
$hasil_post  = (array)($_POST['result'] ?? []);
$note_post   = (array)($_POST['repair_note'] ?? []);

$models = ambil_models($koneksi);
$err = [];
if (!isset($models[$model]))                         $err[] = 'Model belum dipilih / tidak terdaftar.';
if (!in_array($voltage, PILIHAN_VOLTAGE, true))      $err[] = 'Voltage belum dipilih.';
if (!in_array($frequency, PILIHAN_FREQUENCY, true))  $err[] = 'Frequency belum dipilih.';
if ($destination === '' || mb_strlen($destination) > 255) $err[] = 'Destination wajib diisi (maks. 255 karakter).';
if ($engine_no === '' || mb_strlen($engine_no) > 100)     $err[] = 'Engine No. wajib diisi (maks. 100 karakter).';
if ($generator === '' || mb_strlen($generator) > 100)     $err[] = 'Generator No. wajib diisi (maks. 100 karakter).';
if ($frame_no === '' || mb_strlen($frame_no) > 100)       $err[] = 'Frame No. wajib diisi (maks. 100 karakter).';
if (mb_strlen($noted) > 2000)                             $err[] = 'Remarks maksimal 2000 karakter.';
if ($err) gagal(implode(' ', $err));
$engine_model = $models[$model];

/** Ambil catatan perbaikan untuk satu item (maks. 500 karakter). */
function catatan_item($note_post, $code) {
    return mb_substr(trim((string)($note_post[$code] ?? '')), 0, 500);
}

// ---------------------------------------------------------------
// Foto: validasi dulu semua sebelum menyentuh database
// ---------------------------------------------------------------
$foto_baru = [];
for ($n = 1; $n <= JUMLAH_FOTO; $n++) {
    $file = $_FILES['foto_' . $n] ?? null;
    $cek  = cek_upload_foto($file);
    if ($cek === '') {
        $foto_baru[$n] = $file;
    } elseif ($cek !== 'kosong') {
        gagal("Foto $n: $cek.");
    } elseif ($edit_id === 0) {
        gagal("Foto $n wajib diisi.");
    }
}

/** Status checksheet lain dengan Engine No. yang sama (selain $kecuali). */
function cek_engine_dipakai($koneksi, $engine_no, $kecuali = 0) {
    $stmt = mysqli_prepare($koneksi,
        "SELECT id FROM checksheet_data WHERE engine_no = ? AND id <> ? ORDER BY id DESC");
    mysqli_stmt_bind_param($stmt, 'si', $engine_no, $kecuali);
    mysqli_stmt_execute($stmt);
    $ids = array_column(mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC), 'id');
    mysqli_stmt_close($stmt);
    if (!$ids) return null;
    $apv = ambil_approvals($koneksi, $ids);
    foreach ($ids as $id) {
        return ['id' => (int)$id, 'final' => status_checksheet($apv[(int)$id] ?? [])['final']];
    }
}

$file_tersimpan = [];   // dihapus lagi kalau transaksi gagal
$file_lama      = [];   // dihapus setelah commit (foto yang diganti saat rework)

mysqli_begin_transaction($koneksi);
try {
    if ($edit_id === 0) {
        // =========================================================
        // CHECKSHEET BARU
        // =========================================================
        $dipakai = cek_engine_dipakai($koneksi, $engine_no);
        if ($dipakai) {
            mysqli_rollback($koneksi);
            gagal($dipakai['final'] === 'Rejected'
                ? "Engine No. $engine_no sudah punya checksheet yang direject. Perbaiki lewat tombol \"Edit & Rework\" di panel Data Perlu Rework."
                : "Engine No. $engine_no sudah punya checksheet (status {$dipakai['final']}). Tidak boleh input dua kali.");
        }

        $master  = ambil_master_checklist($koneksi);
        $baris   = [];
        $kosong  = [];
        foreach ($master as $kat) {
            foreach ($kat['items'] as $it) {
                $r = (string)($hasil_post[$it['code']] ?? '');
                if (!in_array($r, HASIL_INPUT, true)) { $kosong[] = $kat['name'] . ' - ' . $it['label']; continue; }
                $baris[] = [$it['code'], $kat['no'], $kat['name'], $it['order'], $it['label'], $r,
                            $r === 'NG' ? catatan_item($note_post, $it['code']) : null];
            }
        }
        if (!$baris) {
            mysqli_rollback($koneksi);
            gagal('Master checklist kosong. Hubungi Superadmin.');
        }
        if ($kosong) {
            mysqli_rollback($koneksi);
            gagal('Hasil checklist belum dipilih untuk ' . count($kosong) . ' item: ' . implode(', ', array_slice($kosong, 0, 5)) . (count($kosong) > 5 ? ', ...' : '') . '.');
        }

        $tgl  = date('Y-m-d');
        $nik  = $akun['nik'];
        $nama = $akun['nama_lengkap'];
        $stmt = mysqli_prepare($koneksi,
            "INSERT INTO checksheet_data (inspect_date, model, voltage, frequency, destination, engine_model,
                                          engine_no, generator_no, frame_no, noted, operator_nik, operator_name)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $noted_db = $noted === '' ? null : $noted;
        mysqli_stmt_bind_param($stmt, 'ssssssssssss', $tgl, $model, $voltage, $frequency, $destination, $engine_model,
                               $engine_no, $generator, $frame_no, $noted_db, $nik, $nama);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        $cs_id = (int)mysqli_insert_id($koneksi);

        $stmt = mysqli_prepare($koneksi,
            "INSERT INTO checksheet_checklist (cs_id, item_code, category_no, category_name, item_order, item_name, result, repair_note)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        foreach ($baris as [$code, $kno, $kname, $order, $label, $r, $note]) {
            mysqli_stmt_bind_param($stmt, 'isisisss', $cs_id, $code, $kno, $kname, $order, $label, $r, $note);
            mysqli_stmt_execute($stmt);
        }
        mysqli_stmt_close($stmt);

        $kolom = [];
        foreach ($foto_baru as $n => $file) {
            $path = simpan_foto($file, $cs_id, $n);
            $file_tersimpan[] = $path;
            $kolom['foto_' . $n] = $path;
        }
        $set = implode(', ', array_map(fn($k) => "`$k` = ?", array_keys($kolom)));
        $stmt = mysqli_prepare($koneksi, "UPDATE checksheet_data SET $set WHERE id = ?");
        $vals = array_values($kolom);
        $vals[] = $cs_id;
        mysqli_stmt_bind_param($stmt, str_repeat('s', count($kolom)) . 'i', ...$vals);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        mysqli_commit($koneksi);
        echo json_encode(['status' => 'ok', 'mode' => 'baru', 'id' => $cs_id, 'message' => 'Checksheet berhasil disimpan.']);
        exit;
    }

    // =========================================================
    // REWORK
    // =========================================================
    $stmt = mysqli_prepare($koneksi, "SELECT * FROM checksheet_data WHERE id = ? FOR UPDATE");
    mysqli_stmt_bind_param($stmt, 'i', $edit_id);
    mysqli_stmt_execute($stmt);
    $lama = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    if (!$lama) {
        mysqli_rollback($koneksi);
        gagal('Data yang mau di-rework tidak ditemukan.');
    }
    $st = status_checksheet(ambil_approvals($koneksi, [$edit_id])[$edit_id] ?? []);
    if ($st['final'] !== 'Rejected') {
        mysqli_rollback($koneksi);
        gagal('Data ini tidak sedang direject, jadi tidak bisa di-rework. Muat ulang halaman.');
    }

    $dipakai = cek_engine_dipakai($koneksi, $engine_no, $edit_id);
    if ($dipakai) {
        mysqli_rollback($koneksi);
        gagal("Engine No. $engine_no sudah dipakai checksheet lain (status {$dipakai['final']}).");
    }

    // Item yang boleh diubah: yang NG. Kalau tidak ada NG sama sekali, semua item boleh diubah.
    $stmt = mysqli_prepare($koneksi, "SELECT id, item_code, item_name, result, repair_note FROM checksheet_checklist WHERE cs_id = ?");
    mysqli_stmt_bind_param($stmt, 'i', $edit_id);
    mysqli_stmt_execute($stmt);
    $items = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);
    $adaNG = (bool)array_filter($items, fn($i) => $i['result'] === 'NG');

    $ubah   = [];
    $kosong = [];
    foreach ($items as $it) {
        $boleh = !$adaNG || $it['result'] === 'NG';
        if (!$boleh) continue;
        $r = (string)($hasil_post[$it['item_code']] ?? '');
        if (!in_array($r, HASIL_REWORK, true)) { $kosong[] = $it['item_name']; continue; }
        $note = in_array($r, ['NG', 'Rework'], true) ? catatan_item($note_post, $it['item_code']) : null;
        $ubah[] = [$r, $note === '' ? null : $note, (int)$it['id']];
    }
    if ($kosong) {
        mysqli_rollback($koneksi);
        gagal('Hasil checklist belum dipilih untuk: ' . implode(', ', array_slice($kosong, 0, 5)) . (count($kosong) > 5 ? ', ...' : '') . '.');
    }

    $nama = $akun['nama_lengkap'];
    $noted_db = $noted === '' ? null : $noted;
    $stmt = mysqli_prepare($koneksi,
        "UPDATE checksheet_data
            SET model = ?, voltage = ?, frequency = ?, destination = ?, engine_model = ?, engine_no = ?,
                generator_no = ?, frame_no = ?, noted = ?, is_reworked = 1, reworked_by = ?, reworked_at = NOW()
          WHERE id = ?");
    mysqli_stmt_bind_param($stmt, 'ssssssssssi', $model, $voltage, $frequency, $destination, $engine_model, $engine_no,
                           $generator, $frame_no, $noted_db, $nama, $edit_id);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);

    $stmt = mysqli_prepare($koneksi, "UPDATE checksheet_checklist SET result = ?, repair_note = ? WHERE id = ? AND cs_id = ?");
    foreach ($ubah as [$r, $note, $row_id]) {
        mysqli_stmt_bind_param($stmt, 'ssii', $r, $note, $row_id, $edit_id);
        mysqli_stmt_execute($stmt);
    }
    mysqli_stmt_close($stmt);

    foreach ($foto_baru as $n => $file) {
        $path = simpan_foto($file, $edit_id, $n);
        $file_tersimpan[] = $path;
        $kol = 'foto_' . $n;
        $stmt = mysqli_prepare($koneksi, "UPDATE checksheet_data SET `$kol` = ? WHERE id = ?");
        mysqli_stmt_bind_param($stmt, 'si', $path, $edit_id);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        if (!empty($lama[$kol])) $file_lama[] = $lama[$kol];
    }

    // Alur approval mulai lagi dari Foreman
    $stmt = mysqli_prepare($koneksi, "DELETE FROM approvals WHERE checksheet_id = ?");
    mysqli_stmt_bind_param($stmt, 'i', $edit_id);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);

    mysqli_commit($koneksi);
} catch (Throwable $t) {
    mysqli_rollback($koneksi);
    foreach ($file_tersimpan as $p) { $abs = path_foto($p); if ($abs) @unlink($abs); }
    error_log('[QC YTG simpan] ' . $t->getMessage());
    gagal($t instanceof RuntimeException ? $t->getMessage() : 'Gagal menyimpan ke database. Coba lagi.');
}

foreach ($file_lama as $p) { $abs = path_foto($p); if ($abs) @unlink($abs); }
echo json_encode(['status' => 'ok', 'mode' => 'rework', 'id' => $edit_id, 'message' => 'Rework berhasil disimpan. Menunggu approval ulang dari Foreman.']);
