<?php
/**
 * Helper login & hak akses aplikasi QC YTG (Final Check Sheet Generator Set).
 *
 * Arsitektur sama dengan QC Product (auth.php), bedanya akun masih di tabel `users`
 * milik QC YTG sendiri (belum digabung ke akun gabungan One Yadin / db_qc_user).
 * Kolom tabel users sudah disamakan dengan db_qc_user supaya nanti mudah digabung:
 *   id_user, nik, nama_lengkap, email, password (hash), status, wajib_ganti_password
 *   + jabatan     = role di alur kerja (operator, foreman, supervisor, manager, admin_sistem)
 *   + level_akses = hak akses aplikasi (superadmin / admin / user)
 *
 * Pembagian hak akses:
 *   superadmin : kelola SEMUA akun (termasuk hapus), kelola master model & checklist,
 *                monitoring dashboard approval, Batch PDF & export.
 *   admin      : kelola akun level "user" (tambah, ubah, reset password, aktif/nonaktif),
 *                Batch PDF & export, approval sesuai jabatannya.
 *   user       : input checksheet & approval sesuai jabatannya saja.
 *
 * Alur approval: Foreman -> Supervisor -> Manager (LEVEL_APPROVAL).
 */

require_once __DIR__ . '/koneksi.php';

const APP_KODE      = 'qcytg';
const NAMA_APLIKASI = 'QC YTG';
const JUDUL_DOKUMEN = 'Final Check Sheet Generator Set';
const SESI_NAMA     = 'QCYTGSESSID';   // cookie sesi sendiri, tidak bentrok dengan QC Product / E-Display

const LEVEL_AKSES = [
    'superadmin' => 'Superadmin',
    'admin'      => 'Admin',
    'user'       => 'User',
];

const DAFTAR_JABATAN = [
    'operator'     => 'Operator Checksheet',
    'foreman'      => 'Foreman',
    'supervisor'   => 'Supervisor',
    'manager'      => 'Manager',
    'admin_sistem' => 'Admin Sistem',
];

// Jabatan yang boleh diberikan oleh Admin (bukan Superadmin) ke akun level "user".
const JABATAN_UNTUK_ADMIN = ['operator', 'foreman'];

// Urutan level approval: role di tabel approvals => jabatan yang memprosesnya.
const LEVEL_APPROVAL = [
    'Foreman'    => 'foreman',
    'Supervisor' => 'supervisor',
    'Manager'    => 'manager',
];

const PASSWORD_MIN_LENGTH = 6;

// Reset password lewat email ("Lupa password?" di halaman login).
// Level lain (admin/user) di-reset oleh atasannya lewat Kelola User.
const LEVEL_RESET_VIA_EMAIL   = ['superadmin'];
const RESET_TOKEN_MENIT       = 30;  // link reset berlaku 30 menit
const RESET_MAKS_PER_15_MENIT = 3;   // batas permintaan link per akun

mulai_sesi();

/** Mulai sesi QC YTG dengan nama cookie sendiri (juga diatur di .htaccess / .user.ini). */
function mulai_sesi() {
    if (session_status() === PHP_SESSION_NONE) {
        session_name(SESI_NAMA);
        session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax']);
        session_start();
    }
}

/** URL file CSS/ikon + versi, supaya browser tidak memakai file lama dari cache. */
function aset($file) {
    return $file . '?v=' . (int)@filemtime(__DIR__ . '/' . $file);
}

function e($s) {
    return htmlspecialchars((string)($s ?? ''), ENT_QUOTES, 'UTF-8');
}

/** Isi file .env (kosong kalau tidak ada). */
function baca_env() {
    static $env = null;
    if ($env === null) {
        $file = __DIR__ . '/.env';
        $env  = is_file($file) ? (parse_ini_file($file) ?: []) : [];
    }
    return $env;
}

/**
 * Alamat dasar aplikasi untuk link di email.
 * Diambil dari APP_URL di .env; TIDAK dari header Host request, supaya link reset
 * tidak bisa dibelokkan ke situs lain (password reset poisoning).
 */
function app_url() {
    $url = trim((string)(baca_env()['APP_URL'] ?? ''));
    return rtrim($url !== '' ? $url : 'http://localhost/QC_YTG', '/');
}

/** Token CSRF untuk semua form & request POST. */
function csrf_token() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_cek($token) {
    return !empty($_SESSION['csrf_token']) && is_string($token) && hash_equals($_SESSION['csrf_token'], $token);
}

/** Yang disimpan di DB hanya hash token, bukan token aslinya. */
function hash_token_reset($token) {
    return hash('sha256', (string)$token);
}

/**
 * Cari token reset yang masih berlaku. Mengembalikan baris user (id_user, nik, nama_lengkap)
 * plus reset_id, atau null kalau token salah / kedaluwarsa / sudah dipakai.
 */
function cari_token_reset($koneksi, $token) {
    if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/', $token)) return null;
    $hash = hash_token_reset($token);
    $stmt = mysqli_prepare($koneksi,
        "SELECT r.id AS reset_id, u.id_user, u.nik, u.nama_lengkap
           FROM password_reset r
           JOIN users u ON u.id_user = r.id_user
          WHERE r.token_hash = ? AND r.used_at IS NULL AND r.expires_at > NOW() AND u.status = 1
          LIMIT 1");
    mysqli_stmt_bind_param($stmt, 's', $hash);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    return $row ?: null;
}

/**
 * Halaman biasa: wajib sudah login. Sesi berstatus "wajib_ganti" hanya boleh membuka
 * ganti_password.php (diatur di akses_saya()).
 */
function wajib_login() {
    if (!in_array($_SESSION['status'] ?? '', ['login', 'wajib_ganti'], true)) {
        header('location:login.php');
        exit();
    }
    return akses_saya();
}

/** Endpoint AJAX/JSON: sama dengan wajib_login(), tapi jawabannya JSON (bukan redirect). */
function wajib_login_json() {
    header('Content-Type: application/json');
    if (($_SESSION['status'] ?? '') !== 'login') {
        http_response_code(401);
        echo json_encode(['status' => 'error', 'message' => 'Sesi login habis. Silakan login ulang.']);
        exit();
    }
    $akun = akses_saya(false);
    if (!$akun) {
        http_response_code(401);
        echo json_encode(['status' => 'error', 'message' => 'Akun Anda dinonaktifkan. Hubungi Admin.']);
        exit();
    }
    return $akun;
}

/**
 * Akun user yang sedang login, dibaca ulang dari tabel users SETIAP request supaya
 * perubahan dari Kelola User langsung berlaku tanpa logout:
 *   - akun dinonaktifkan / dihapus        -> langsung dikeluarkan,
 *   - password di-reset admin (wajib ganti) -> diarahkan ke Ganti Password,
 *   - jabatan / level berubah             -> session ikut diperbarui.
 */
function akses_saya($redirect = true) {
    static $cache = null;
    if ($cache !== null) return $cache;
    global $koneksi;

    $row = null;
    $id  = (int)($_SESSION['id_user'] ?? 0);
    if ($id > 0) {
        $stmt = mysqli_prepare($koneksi,
            "SELECT id_user, nik, nama_lengkap, email, jabatan, level_akses, status, wajib_ganti_password
               FROM users WHERE id_user = ?");
        mysqli_stmt_bind_param($stmt, 'i', $id);
        mysqli_stmt_execute($stmt);
        $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt)) ?: null;
        mysqli_stmt_close($stmt);
    }

    if (!$row || (int)$row['status'] !== 1) {
        if (!$redirect) return null;
        keluar_paksa('nonaktif');
    }

    $_SESSION['nik']          = $row['nik'];
    $_SESSION['nama_lengkap'] = $row['nama_lengkap'];
    $_SESSION['role']         = $row['jabatan'];
    $_SESSION['level_akses']  = $row['level_akses'];

    if ((int)$row['wajib_ganti_password'] === 1) {
        $_SESSION['status'] = 'wajib_ganti';
        if (!$redirect) return null;
        if (!in_array(basename($_SERVER['SCRIPT_NAME'] ?? ''), ['ganti_password.php', 'logout.php'], true)) {
            header('location:ganti_password.php');
            exit();
        }
    }
    return $cache = $row;
}

/** Hapus sesi lalu kembali ke halaman login dengan pesan. */
function keluar_paksa($pesan) {
    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE) session_destroy();
    header('location:login.php?pesan=' . urlencode($pesan));
    exit();
}

/** Level akses user yang sedang login (superadmin / admin / user). */
function level_akses_saat_ini() {
    return akses_saya()['level_akses'];
}

function is_superadmin() {
    return level_akses_saat_ini() === 'superadmin';
}

/** Superadmin atau Admin. */
function is_admin_ke_atas() {
    return in_array(level_akses_saat_ini(), ['superadmin', 'admin'], true);
}

/** Role approval (Foreman / Supervisor / Manager) milik jabatan user, atau null. */
function role_approval_saya() {
    $jabatan = akses_saya()['jabatan'];
    $role = array_search($jabatan, LEVEL_APPROVAL, true);
    return $role === false ? null : $role;
}

/**
 * Ringkasan hak user yang sedang login, dipakai di semua halaman:
 *   operator  : isi checksheet & rework
 *   approver  : Foreman / Supervisor / Manager
 *   monitor   : Admin/Superadmin yang tidak ikut alur (mis. Admin Sistem) -> lihat dashboard, baca saja
 */
function hak_saya() {
    $akun    = akses_saya();
    $jabatan = $akun['jabatan'];
    $adminUp = in_array($akun['level_akses'], ['superadmin', 'admin'], true);
    $isOp    = $jabatan === 'operator';
    $isApv   = in_array($jabatan, LEVEL_APPROVAL, true);
    return [
        'operator'      => $isOp,
        'approver'      => $isApv,
        'monitor'       => $adminUp && !$isOp && !$isApv,
        'role_approval' => role_approval_saya(),
        'batch_pdf'     => in_array($jabatan, ['supervisor', 'manager'], true) || $adminUp,
        'export'        => $isApv || $adminUp,
        'kelola_user'   => $adminUp,
        'kelola_master' => $akun['level_akses'] === 'superadmin',
        'admin_up'      => $adminUp,
        'superadmin'    => $akun['level_akses'] === 'superadmin',
    ];
}

/**
 * Cek password. Mendukung password ter-enkripsi (password_hash) maupun
 * password lama yang masih tersimpan polos.
 */
function password_cocok($input, $tersimpan) {
    $tersimpan = (string)$tersimpan;
    if ($tersimpan === '') return false;
    if (password_terenkripsi($tersimpan)) {
        return password_verify((string)$input, $tersimpan);
    }
    return hash_equals($tersimpan, (string)$input);
}

/** true kalau password tersimpan sebagai hash (bukan teks polos). */
function password_terenkripsi($tersimpan) {
    $algo = password_get_info((string)$tersimpan)['algo'];
    return $algo !== null && $algo !== 0;
}

function label_jabatan($role) {
    return DAFTAR_JABATAN[$role] ?? ucwords(str_replace('_', ' ', (string)$role));
}

function label_level($level) {
    return LEVEL_AKSES[$level] ?? ucfirst((string)$level);
}
