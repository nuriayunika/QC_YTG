<?php
/**
 * Migrasi database QC YTG versi lama -> versi 2 (arsitektur QC Product / Final Inspection).
 *
 * Jalankan dari command line di folder QC_YTG:
 *   php database/migrasi_v2.php             -> pratinjau, tidak mengubah apa pun
 *   php database/migrasi_v2.php --jalankan  -> jalankan migrasi
 *
 * WAJIB backup dulu:
 *   mysqldump -u <user> -p db_qc_ytg > backup_db_qc_ytg_sebelum_v2.sql
 *
 * Yang dilakukan:
 *   1. users           : kolom disamakan dengan akun gabungan (id_user, nama_lengkap, status,
 *                        jabatan, level_akses, wajib_ganti_password). Role lama -> jabatan & level:
 *                        admin -> admin_sistem (superadmin), supervisor/manager -> admin,
 *                        operator/foreman -> user. Password polos di-enkripsi (bcrypt) dan
 *                        pemiliknya WAJIB GANTI PASSWORD saat login pertama.
 *   2. password_reset  : tabel token "Lupa password".
 *   3. checksheet_results -> checksheet_data (header) + checksheet_checklist (hasil per item,
 *                        dari kolom JSON items) + foto_1..foto_5 (dari kolom JSON photos).
 *                        tanggal -> inspect_date, remarks -> noted, created_by_* -> operator_*,
 *                        last_edited_* -> reworked_by/reworked_at.
 *   4. approvals       : status lama (kolom foreman_status, supervisor_status, manager_status
 *                        + alasan reject) diubah jadi baris per level seperti QC Product.
 *   5. Kolom lama (items, photos, status, *_status, *_by, *_at, *_reject_reason, last_edited_*)
 *      dihapus setelah datanya dipindah.
 *
 * Aman dijalankan ulang: langkah yang sudah selesai dilewati.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../koneksi.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$jalankan = in_array('--jalankan', $argv, true);
$db = $koneksi;
// Mode ketat: data yang tidak muat di kolom jadi error, bukan terpotong diam-diam
mysqli_query($db, "SET SESSION sql_mode = CONCAT_WS(',', NULLIF(@@sql_mode, ''), 'STRICT_TRANS_TABLES')");

function tabel_ada(mysqli $db, string $t): bool {
    $s = mysqli_prepare($db, "SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?");
    mysqli_stmt_bind_param($s, 's', $t);
    mysqli_stmt_execute($s);
    $ada = (bool) mysqli_fetch_row(mysqli_stmt_get_result($s));
    mysqli_stmt_close($s);
    return $ada;
}

function kolom_ada(mysqli $db, string $t, string $c): bool {
    $s = mysqli_prepare($db, "SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?");
    mysqli_stmt_bind_param($s, 'ss', $t, $c);
    mysqli_stmt_execute($s);
    $ada = (bool) mysqli_fetch_row(mysqli_stmt_get_result($s));
    mysqli_stmt_close($s);
    return $ada;
}

function index_ada(mysqli $db, string $t, string $i): bool {
    $s = mysqli_prepare($db, "SELECT 1 FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?");
    mysqli_stmt_bind_param($s, 'ss', $t, $i);
    mysqli_stmt_execute($s);
    $ada = (bool) mysqli_fetch_row(mysqli_stmt_get_result($s));
    mysqli_stmt_close($s);
    return $ada;
}

function fk_ada(mysqli $db, string $t, string $fk): bool {
    $s = mysqli_prepare($db, "SELECT 1 FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND table_name = ? AND constraint_name = ? AND constraint_type = 'FOREIGN KEY'");
    mysqli_stmt_bind_param($s, 'ss', $t, $fk);
    mysqli_stmt_execute($s);
    $ada = (bool) mysqli_fetch_row(mysqli_stmt_get_result($s));
    mysqli_stmt_close($s);
    return $ada;
}

$jumlahLangkah = 0;
/** Cetak langkah; jalankan $kerja kalau mode --jalankan. */
function langkah(string $judul, callable $kerja): void {
    global $jalankan, $jumlahLangkah;
    $jumlahLangkah++;
    echo ($jalankan ? '[JALAN] ' : '[AKAN ] ') . $judul . PHP_EOL;
    if ($jalankan) {
        $info = $kerja();
        if (is_string($info) && $info !== '') echo '        ' . $info . PHP_EOL;
    }
}

echo "Migrasi QC YTG -> versi 2 (database: " . mysqli_fetch_row(mysqli_query($db, 'SELECT DATABASE()'))[0] . ")" . PHP_EOL;
echo $jalankan ? "Mode: JALANKAN" . PHP_EOL . PHP_EOL : "Mode: PRATINJAU (tidak ada yang diubah). Tambahkan --jalankan untuk menjalankan." . PHP_EOL . PHP_EOL;

// =====================================================================
// 1. USERS
// =====================================================================
if (kolom_ada($db, 'users', 'full_name')) {
    langkah('users: ubah kolom (id -> id_user, full_name -> nama_lengkap, is_active -> status) + jabatan, level_akses, wajib_ganti_password', function () use ($db) {
        $panjangEmail = (int) mysqli_fetch_row(mysqli_query($db, "SELECT COALESCE(MAX(CHAR_LENGTH(email)),0) FROM users"))[0];
        $email = $panjangEmail <= 100 ? 'MODIFY email VARCHAR(100) NULL DEFAULT NULL,' : '';
        mysqli_query($db, "ALTER TABLE users
            CHANGE id id_user INT(11) NOT NULL AUTO_INCREMENT,
            CHANGE full_name nama_lengkap VARCHAR(100) NOT NULL,
            MODIFY nik VARCHAR(50) NOT NULL,
            $email
            CHANGE is_active status TINYINT(1) NOT NULL DEFAULT 1,
            ADD jabatan ENUM('operator','foreman','supervisor','manager','admin_sistem') NOT NULL DEFAULT 'operator' AFTER password,
            ADD level_akses ENUM('superadmin','admin','user') NOT NULL DEFAULT 'user' AFTER jabatan,
            ADD wajib_ganti_password TINYINT(1) NOT NULL DEFAULT 0 AFTER status,
            ADD updated_at DATETIME NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP AFTER created_at");
        mysqli_query($db, "UPDATE users SET
            jabatan = CASE role WHEN 'admin' THEN 'admin_sistem' ELSE role END,
            level_akses = CASE role WHEN 'admin' THEN 'superadmin'
                                    WHEN 'supervisor' THEN 'admin'
                                    WHEN 'manager' THEN 'admin'
                                    ELSE 'user' END");
        mysqli_query($db, "ALTER TABLE users DROP COLUMN role");
        return 'jabatan & level akses diisi dari role lama.';
    });
}
if (index_ada($db, 'users', 'username')) {
    langkah('users: hapus index ganda "username" (sudah ada index unik nik)', function () use ($db) {
        mysqli_query($db, "ALTER TABLE users DROP INDEX username");
    });
}

// Enkripsi password yang masih polos
$polos = 0;
$q = mysqli_query($db, "SELECT password FROM users");
while ($r = mysqli_fetch_row($q)) {
    $info = password_get_info((string) $r[0]);
    if ($info['algo'] === null || $info['algo'] === 0) $polos++;
}
if ($polos > 0) {
    langkah("users: enkripsi $polos password polos (bcrypt) + wajib ganti password saat login pertama", function () use ($db) {
        $idCol = kolom_ada($db, 'users', 'id_user') ? 'id_user' : 'id';
        $wajib = kolom_ada($db, 'users', 'wajib_ganti_password');
        $q = mysqli_query($db, "SELECT $idCol AS id, password FROM users");
        $n = 0;
        while ($r = mysqli_fetch_assoc($q)) {
            $info = password_get_info((string) $r['password']);
            if ($info['algo'] !== null && $info['algo'] !== 0) continue;
            $hash = password_hash((string) $r['password'], PASSWORD_DEFAULT);
            $sql = $wajib ? "UPDATE users SET password = ?, wajib_ganti_password = 1 WHERE $idCol = ?"
                          : "UPDATE users SET password = ? WHERE $idCol = ?";
            $s = mysqli_prepare($db, $sql);
            $id = (int) $r['id'];
            mysqli_stmt_bind_param($s, 'si', $hash, $id);
            mysqli_stmt_execute($s);
            mysqli_stmt_close($s);
            $n++;
        }
        return "$n password dienkripsi.";
    });
}

// =====================================================================
// 2. PASSWORD_RESET
// =====================================================================
if (!tabel_ada($db, 'password_reset')) {
    langkah('password_reset: buat tabel token "Lupa password"', function () use ($db) {
        mysqli_query($db, "CREATE TABLE password_reset (
            id          INT(11)     NOT NULL AUTO_INCREMENT,
            id_user     INT(11)     NOT NULL,
            token_hash  CHAR(64)    NOT NULL,
            expires_at  DATETIME    NOT NULL,
            used_at     DATETIME    NULL DEFAULT NULL,
            created_at  DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
            ip          VARCHAR(45) NULL DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uk_token_hash (token_hash),
            KEY idx_user_created (id_user, created_at),
            CONSTRAINT fk_password_reset_user FOREIGN KEY (id_user) REFERENCES users (id_user) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    });
}

// =====================================================================
// 3. HEADER CHECKSHEET
// Tabel lama tetap bernama checksheet_results sampai langkah terakhir, baru di-rename.
// =====================================================================
$H = tabel_ada($db, 'checksheet_data') ? 'checksheet_data' : (tabel_ada($db, 'checksheet_results') ? 'checksheet_results' : null);
if ($H === null) {
    echo PHP_EOL . "Tabel checksheet belum ada. Untuk pasang baru gunakan database/struktur_db_qc_ytg.sql." . PHP_EOL;
    exit(1);
}

$ganti = [
    'tanggal'         => "inspect_date DATE NOT NULL",
    'remarks'         => "noted TEXT NULL",
    'created_by_nik'  => "operator_nik VARCHAR(50) NULL DEFAULT NULL",
    'created_by_name' => "operator_name VARCHAR(100) NULL DEFAULT NULL",
];
foreach ($ganti as $lama => $baru) {
    if (kolom_ada($db, $H, $lama)) {
        langkah("$H: kolom $lama -> " . strtok($baru, ' '), function () use ($db, $H, $lama, $baru) {
            mysqli_query($db, "ALTER TABLE `$H` CHANGE `$lama` $baru");
        });
    }
}
$tambah = [
    'foto_1'      => "VARCHAR(255) NULL DEFAULT NULL",
    'foto_2'      => "VARCHAR(255) NULL DEFAULT NULL",
    'foto_3'      => "VARCHAR(255) NULL DEFAULT NULL",
    'foto_4'      => "VARCHAR(255) NULL DEFAULT NULL",
    'foto_5'      => "VARCHAR(255) NULL DEFAULT NULL",
    'is_reworked' => "TINYINT(1) NOT NULL DEFAULT 0",
    'reworked_by' => "VARCHAR(100) NULL DEFAULT NULL",
    'reworked_at' => "DATETIME NULL DEFAULT NULL",
];
foreach ($tambah as $kol => $def) {
    if (!kolom_ada($db, $H, $kol)) {
        langkah("$H: tambah kolom $kol", function () use ($db, $H, $kol, $def) {
            mysqli_query($db, "ALTER TABLE `$H` ADD `$kol` $def");
        });
    }
}

// =====================================================================
// 4. CHECKLIST PER ITEM (dari JSON items)
// =====================================================================
if (!tabel_ada($db, 'checksheet_checklist')) {
    langkah('checksheet_checklist: buat tabel hasil per item', function () use ($db) {
        mysqli_query($db, "CREATE TABLE checksheet_checklist (
            id             INT(11)      NOT NULL AUTO_INCREMENT,
            cs_id          INT(11)      NOT NULL,
            item_code      VARCHAR(10)  NOT NULL,
            category_no    INT(11)      NOT NULL,
            category_name  VARCHAR(100) NOT NULL,
            item_order     INT(11)      NOT NULL,
            item_name      VARCHAR(150) NOT NULL,
            result         VARCHAR(10)  NOT NULL DEFAULT '',
            repair_note    TEXT         NULL,
            PRIMARY KEY (id),
            KEY idx_cs (cs_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    });
}
if (kolom_ada($db, $H, 'items')) {
    $n = (int) mysqli_fetch_row(mysqli_query($db, "SELECT COUNT(*) FROM `$H`"))[0];
    langkah("checksheet_checklist: pindahkan hasil checklist dari JSON items ($n checksheet)", function () use ($db, $H) {
        $master = [];
        $q = mysqli_query($db, "SELECT * FROM checklist_master ORDER BY category_no, item_order");
        while ($m = mysqli_fetch_assoc($q)) $master[$m['item_code']] = $m;

        $peta = ['ok' => 'OK', 'dash' => '-', 'rework' => 'Rework', 'ng' => 'NG', 'OK' => 'OK', 'NG' => 'NG', '-' => '-', 'Rework' => 'Rework'];
        $ins = mysqli_prepare($db, "INSERT INTO checksheet_checklist
            (cs_id, item_code, category_no, category_name, item_order, item_name, result, repair_note)
            VALUES (?, ?, ?, ?, ?, ?, ?, NULL)");

        $baris = 0; $dilewati = 0;
        $q = mysqli_query($db, "SELECT id, items FROM `$H` ORDER BY id");
        while ($r = mysqli_fetch_assoc($q)) {
            $csId = (int) $r['id'];
            $sudah = (int) mysqli_fetch_row(mysqli_query($db, "SELECT COUNT(*) FROM checksheet_checklist WHERE cs_id = $csId"))[0];
            if ($sudah > 0) { $dilewati++; continue; }

            $items = json_decode((string) $r['items'], true) ?: [];
            $urutan = $master;
            // Item yang ada di data lama tapi sudah dihapus dari master tetap dibawa
            foreach ($items as $code => $v) {
                if (!isset($urutan[$code])) {
                    $urutan[$code] = ['item_code' => $code, 'category_no' => 99, 'category_name' => 'Lainnya',
                                      'item_order' => count($urutan) + 1, 'item_label' => "Item $code (sudah dihapus dari master)"];
                }
            }
            foreach ($urutan as $code => $m) {
                $hasil = $peta[(string) ($items[$code] ?? '')] ?? '';
                $code = (string) $code; $catNo = (int) $m['category_no']; $catName = $m['category_name'];
                $ord = (int) $m['item_order']; $label = $m['item_label'];
                mysqli_stmt_bind_param($ins, 'isisiss', $csId, $code, $catNo, $catName, $ord, $label, $hasil);
                mysqli_stmt_execute($ins);
                $baris++;
            }
        }
        mysqli_stmt_close($ins);
        return "$baris baris item dibuat" . ($dilewati ? ", $dilewati checksheet sudah punya item (dilewati)" : '') . '.';
    });
}

// =====================================================================
// 5. FOTO (dari JSON photos)
// =====================================================================
if (kolom_ada($db, $H, 'photos')) {
    langkah('foto_1..foto_5: pindahkan path foto dari JSON photos', function () use ($db, $H) {
        // Data versi awal menyimpan foto sebagai base64 (data:image/...) di JSON, data berikutnya
        // sebagai path file. Base64 ditulis jadi file di uploads/checksheet/ supaya kolom foto_N
        // cukup berisi path (sama seperti QC Product).
        $dirRel = 'uploads/checksheet/';
        $dirAbs = __DIR__ . '/../' . $dirRel;
        if (!is_dir($dirAbs) && !mkdir($dirAbs, 0755, true)) {
            throw new RuntimeException("Folder $dirRel tidak bisa dibuat.");
        }
        $q = mysqli_query($db, "SELECT id, photos FROM `$H`");
        $upd = mysqli_prepare($db, "UPDATE `$H` SET foto_1 = ?, foto_2 = ?, foto_3 = ?, foto_4 = ?, foto_5 = ? WHERE id = ? AND foto_1 IS NULL AND foto_2 IS NULL AND foto_3 IS NULL AND foto_4 IS NULL AND foto_5 IS NULL");
        $n = 0; $file = 0;
        while ($r = mysqli_fetch_assoc($q)) {
            $id = (int) $r['id'];
            $p = json_decode((string) $r['photos'], true) ?: [];
            $f = [];
            for ($i = 0; $i < 5; $i++) {
                $v = (isset($p[$i]) && is_string($p[$i]) && $p[$i] !== '') ? $p[$i] : null;
                if ($v !== null && preg_match('#^data:image/(jpe?g|png|webp);base64,#i', $v, $m)) {
                    $ext  = strtolower($m[1]) === 'jpeg' ? 'jpg' : strtolower($m[1]);
                    $isi  = base64_decode(substr($v, strlen($m[0])), true);
                    $nama = 'cs_' . $id . '_foto' . ($i + 1) . '_migrasi.' . $ext;
                    if ($isi === false || @getimagesizefromstring($isi) === false || file_put_contents($dirAbs . $nama, $isi) === false) {
                        throw new RuntimeException("Foto " . ($i + 1) . " checksheet #$id gagal disimpan sebagai file.");
                    }
                    $v = $dirRel . $nama;
                    $file++;
                } elseif ($v !== null && strlen($v) > 255) {
                    throw new RuntimeException("Path foto " . ($i + 1) . " checksheet #$id terlalu panjang.");
                }
                $f[$i] = $v;
            }
            mysqli_stmt_bind_param($upd, 'sssssi', $f[0], $f[1], $f[2], $f[3], $f[4], $id);
            mysqli_stmt_execute($upd);
            $n += mysqli_stmt_affected_rows($upd);
        }
        mysqli_stmt_close($upd);
        return "$n checksheet diisi fotonya ($file foto base64 disimpan jadi file di $dirRel).";
    });
}

// =====================================================================
// 6. RIWAYAT EDIT -> REWORK
// =====================================================================
if (kolom_ada($db, $H, 'last_edited_at')) {
    langkah('reworked_by/reworked_at: isi dari last_edited_by_name/last_edited_at', function () use ($db, $H) {
        mysqli_query($db, "UPDATE `$H` SET is_reworked = 1, reworked_by = last_edited_by_name, reworked_at = last_edited_at
                            WHERE last_edited_at IS NOT NULL AND is_reworked = 0");
        return mysqli_affected_rows($db) . ' checksheet ditandai pernah rework.';
    });
}

// =====================================================================
// 7. APPROVALS (baris per level, seperti QC Product)
// =====================================================================
$approvalsLama = tabel_ada($db, 'approvals') && kolom_ada($db, 'approvals', 'entry_id');
if ($approvalsLama) {
    langkah('approvals: simpan tabel lama sementara sebagai approvals_lama', function () use ($db) {
        mysqli_query($db, "RENAME TABLE approvals TO approvals_lama");
    });
}
if (!tabel_ada($db, 'approvals') || $approvalsLama) {
    langkah('approvals: buat tabel baru (checksheet_id, role Foreman/Supervisor/Manager, status, rejection_note)', function () use ($db) {
        mysqli_query($db, "CREATE TABLE IF NOT EXISTS approvals (
            id              INT(11)      NOT NULL AUTO_INCREMENT,
            checksheet_id   INT(11)      NOT NULL,
            role            ENUM('Foreman','Supervisor','Manager') NOT NULL,
            approved_by     VARCHAR(100) NOT NULL,
            approved_by_nik VARCHAR(50)  NULL DEFAULT NULL,
            status          VARCHAR(20)  NOT NULL DEFAULT 'approved',
            rejection_note  TEXT         NULL,
            created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uk_checksheet_role (checksheet_id, role)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    });
}
if (kolom_ada($db, $H, 'foreman_status')) {
    langkah('approvals: isi dari kolom status lama (foreman/supervisor/manager + alasan reject)', function () use ($db, $H) {
        $ins = mysqli_prepare($db, "INSERT IGNORE INTO approvals (checksheet_id, role, approved_by, status, rejection_note, created_at)
                                    VALUES (?, ?, ?, ?, ?, ?)");
        $n = 0;
        $q = mysqli_query($db, "SELECT * FROM `$H`");
        while ($r = mysqli_fetch_assoc($q)) {
            foreach (['foreman' => 'Foreman', 'supervisor' => 'Supervisor', 'manager' => 'Manager'] as $k => $role) {
                $st = $r[$k . '_status'] ?? 'pending';
                if (!in_array($st, ['approved', 'rejected'], true)) continue;
                $id   = (int) $r['id'];
                $oleh = (string) ($r[$k . '_by'] ?: '-');
                $note = $st === 'rejected' ? ($r[$k . '_reject_reason'] ?? null) : null;
                $pada = $r[$k . '_at'] ?: $r['created_at'];
                mysqli_stmt_bind_param($ins, 'isssss', $id, $role, $oleh, $st, $note, $pada);
                mysqli_stmt_execute($ins);
                $n += mysqli_stmt_affected_rows($ins);
            }
        }
        mysqli_stmt_close($ins);
        return "$n baris approval dibuat.";
    });
}
if ($approvalsLama || tabel_ada($db, 'approvals_lama')) {
    langkah('approvals_lama: hapus (isinya sudah tercakup di kolom status lama)', function () use ($db) {
        mysqli_query($db, "DROP TABLE IF EXISTS approvals_lama");
    });
}

// =====================================================================
// 8. HAPUS KOLOM LAMA
// =====================================================================
$kolomLama = ['items', 'photos', 'status',
    'foreman_status', 'foreman_by', 'foreman_at', 'foreman_reject_reason',
    'supervisor_status', 'supervisor_by', 'supervisor_at', 'supervisor_reject_reason',
    'manager_status', 'manager_by', 'manager_at', 'manager_reject_reason',
    'last_edited_by_nik', 'last_edited_by_name', 'last_edited_at'];
$hapus = array_values(array_filter($kolomLama, fn($k) => kolom_ada($db, $H, $k)));
if ($hapus) {
    langkah("$H: hapus kolom lama (" . implode(', ', $hapus) . ")", function () use ($db, $H, $hapus) {
        $sql = implode(', ', array_map(fn($k) => "DROP COLUMN `$k`", $hapus));
        mysqli_query($db, "ALTER TABLE `$H` $sql");
    });
}

// =====================================================================
// 9. RENAME + INDEX + FOREIGN KEY
// =====================================================================
if ($H === 'checksheet_results') {
    langkah('checksheet_results -> checksheet_data (rename tabel)', function () use ($db) {
        mysqli_query($db, "RENAME TABLE checksheet_results TO checksheet_data");
    });
}
$T = 'checksheet_data';
$sudahRename = tabel_ada($db, $T);
if (!$sudahRename || !index_ada($db, $T, 'idx_engine_no')) {
    langkah("$T: index engine_no & inspect_date", function () use ($db, $T) {
        if (!index_ada($db, $T, 'idx_engine_no'))    mysqli_query($db, "ALTER TABLE `$T` ADD KEY idx_engine_no (engine_no)");
        if (!index_ada($db, $T, 'idx_inspect_date')) mysqli_query($db, "ALTER TABLE `$T` ADD KEY idx_inspect_date (inspect_date)");
    });
}
if (!$sudahRename || !fk_ada($db, 'checksheet_checklist', 'fk_checklist_cs')) {
    langkah('checksheet_checklist: foreign key ke checksheet_data (hapus ikut header)', function () use ($db) {
        if (!fk_ada($db, 'checksheet_checklist', 'fk_checklist_cs')) {
            mysqli_query($db, "ALTER TABLE checksheet_checklist ADD CONSTRAINT fk_checklist_cs FOREIGN KEY (cs_id) REFERENCES checksheet_data (id) ON DELETE CASCADE");
        }
    });
}
if (!$sudahRename || !fk_ada($db, 'approvals', 'fk_approvals_cs')) {
    langkah('approvals: foreign key ke checksheet_data (hapus ikut header)', function () use ($db) {
        if (!fk_ada($db, 'approvals', 'fk_approvals_cs')) {
            mysqli_query($db, "DELETE a FROM approvals a LEFT JOIN checksheet_data d ON d.id = a.checksheet_id WHERE d.id IS NULL");
            mysqli_query($db, "ALTER TABLE approvals ADD CONSTRAINT fk_approvals_cs FOREIGN KEY (checksheet_id) REFERENCES checksheet_data (id) ON DELETE CASCADE");
        }
    });
}

echo PHP_EOL;
if ($jumlahLangkah === 0) {
    echo "Database sudah versi 2. Tidak ada yang perlu dimigrasi." . PHP_EOL;
} elseif ($jalankan) {
    echo "Selesai. Semua akun hasil migrasi wajib mengganti password saat login pertama." . PHP_EOL;
    echo "Hapus file seed_users.php / config.php lama dari server kalau masih ada." . PHP_EOL;
} else {
    echo "$jumlahLangkah langkah akan dijalankan. Backup database dulu, lalu jalankan dengan --jalankan." . PHP_EOL;
}
