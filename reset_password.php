<?php
/**
 * Reset Password — dibuka dari link di email (lupa_password.php).
 * Token hanya berlaku RESET_TOKEN_MENIT menit dan hanya sekali pakai.
 */
require_once __DIR__ . '/auth.php';

$token = (string)($_POST['token'] ?? $_GET['token'] ?? '');
$akun  = cari_token_reset($koneksi, $token);
$error = null;

if ($akun && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $baru   = (string)($_POST['password_baru'] ?? '');
    $ulangi = (string)($_POST['password_ulangi'] ?? '');

    if (!csrf_cek($_POST['csrf_token'] ?? '')) {
        $error = 'Sesi formulir kedaluwarsa. Silakan coba lagi.';
    } elseif (mb_strlen($baru) < PASSWORD_MIN_LENGTH) {
        $error = 'Password baru minimal ' . PASSWORD_MIN_LENGTH . ' karakter.';
    } elseif ($baru !== $ulangi) {
        $error = 'Ulangi password baru tidak sama.';
    } else {
        $id   = (int)$akun['id_user'];
        $hash = password_hash($baru, PASSWORD_DEFAULT);

        mysqli_begin_transaction($koneksi);

        // Klaim token dulu (sekali pakai): kalau 0 baris, token baru saja dipakai request lain
        $reset_id = (int)$akun['reset_id'];
        $stmt = mysqli_prepare($koneksi,
            "UPDATE password_reset SET used_at = NOW() WHERE id = ? AND used_at IS NULL AND expires_at > NOW()");
        mysqli_stmt_bind_param($stmt, 'i', $reset_id);
        mysqli_stmt_execute($stmt);
        $diklaim = mysqli_stmt_affected_rows($stmt);
        mysqli_stmt_close($stmt);

        if ($diklaim !== 1) {
            mysqli_rollback($koneksi);
            $akun = null; // tampilkan pesan link tidak valid
        } else {
            $stmt = mysqli_prepare($koneksi, "UPDATE users SET password = ?, wajib_ganti_password = 0 WHERE id_user = ?");
            mysqli_stmt_bind_param($stmt, 'si', $hash, $id);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);

            // Link reset lain milik akun ini juga jadi tidak berlaku
            $stmt = mysqli_prepare($koneksi,
                "UPDATE password_reset SET used_at = NOW() WHERE id_user = ? AND used_at IS NULL");
            mysqli_stmt_bind_param($stmt, 'i', $id);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
            mysqli_commit($koneksi);

            header('location:login.php?pesan=reset_ok');
            exit();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="referrer" content="no-referrer">
    <title>Atur Ulang Password - <?php echo e(NAMA_APLIKASI); ?></title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="<?php echo aset('style.css'); ?>">
    <link rel="stylesheet" href="<?php echo aset('tema.css'); ?>">
    <link rel="icon" type="image/svg+xml" href="<?php echo aset('ikon.svg'); ?>">
    <style>
        body { background-color: #f4f6f9; height: 100vh; display: flex; align-items: center; justify-content: center; }
    </style>
</head>
<body>

<div class="login-card">
    <div class="text-center mb-4">
        <div class="mb-2"><span class="plat-ytg"><?php echo e(NAMA_APLIKASI); ?></span></div>
        <h4 class="fw-bold text-dark m-0">ATUR ULANG PASSWORD</h4>
        <?php if ($akun): ?>
        <small class="text-muted"><?php echo e($akun['nama_lengkap']); ?> · NIK <?php echo e($akun['nik']); ?></small>
        <?php endif; ?>
    </div>

    <?php if (!$akun): ?>
        <div class="alert alert-warning p-2 small" role="alert">
            <i class="fa-solid fa-link-slash me-1"></i>
            Link reset tidak valid, sudah kedaluwarsa, atau sudah pernah dipakai.
        </div>
        <a href="lupa_password.php" class="btn btn-primary btn-sm w-100 fw-bold py-2">Minta Link Baru</a>
    <?php else: ?>
        <?php if ($error): ?>
            <div class="alert alert-danger text-center p-2 small fw-semibold" role="alert"><?php echo e($error); ?></div>
        <?php endif; ?>
        <form action="reset_password.php" method="POST" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
            <input type="hidden" name="token" value="<?php echo e($token); ?>">
            <div class="mb-3">
                <label class="form-label small fw-bold text-secondary">Password Baru</label>
                <input type="password" name="password_baru" class="form-control form-control-sm pw" minlength="<?php echo PASSWORD_MIN_LENGTH; ?>" required autocomplete="new-password">
                <div class="form-text">Minimal <?php echo PASSWORD_MIN_LENGTH; ?> karakter.</div>
            </div>
            <div class="mb-3">
                <label class="form-label small fw-bold text-secondary">Ulangi Password Baru</label>
                <input type="password" name="password_ulangi" class="form-control form-control-sm pw" minlength="<?php echo PASSWORD_MIN_LENGTH; ?>" required autocomplete="new-password">
            </div>
            <div class="form-check small mb-3">
                <input type="checkbox" class="form-check-input" id="lihatPw" onclick="document.querySelectorAll('.pw').forEach(i => i.type = this.checked ? 'text' : 'password')">
                <label class="form-check-label" for="lihatPw">Tampilkan password</label>
            </div>
            <button type="submit" class="btn btn-primary btn-sm w-100 fw-bold shadow-sm py-2">
                <i class="fa-solid fa-floppy-disk me-1"></i> SIMPAN PASSWORD BARU
            </button>
        </form>
    <?php endif; ?>

    <div class="text-center mt-3">
        <a href="login.php" class="small"><i class="fa-solid fa-arrow-left me-1"></i>Kembali ke Login</a>
    </div>
</div>

</body>
</html>
