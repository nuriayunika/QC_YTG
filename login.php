<?php
require_once __DIR__ . '/auth.php';

// Sudah login -> langsung ke dashboard
if (($_SESSION['status'] ?? '') === 'login') {
    header('location:index.php');
    exit();
}

$pesan = (string)($_GET['pesan'] ?? '');
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login - <?php echo e(NAMA_APLIKASI); ?> | <?php echo e(JUDUL_DOKUMEN); ?></title>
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
        <h1 class="m-0 mb-2" style="font-size:inherit;"><span class="plat-ytg"><?php echo e(NAMA_APLIKASI); ?></span></h1>
        <div class="fw-semibold" style="color:var(--tema); font-size:12px;"><?php echo e(strtoupper(JUDUL_DOKUMEN)); ?></div>
        <small class="text-muted">Gunakan NIK dan Password Anda</small>
    </div>

    <?php if ($pesan === 'gagal'): ?>
        <div class="alert alert-danger text-center p-2 small fw-semibold" role="alert">
            <i class="fa-solid fa-circle-exclamation me-1"></i> NIK atau Password salah!
        </div>
    <?php elseif ($pesan === 'nonaktif_login'): ?>
        <div class="alert alert-warning text-center p-2 small fw-semibold" role="alert">
            <i class="fa-solid fa-user-slash me-1"></i> Akun Anda dinonaktifkan. Hubungi Admin.
        </div>
    <?php elseif ($pesan === 'nonaktif'): ?>
        <div class="alert alert-warning text-center p-2 small fw-semibold" role="alert">
            <i class="fa-solid fa-user-slash me-1"></i> Sesi berakhir: akun Anda dinonaktifkan atau dihapus. Hubungi Admin.
        </div>
    <?php elseif ($pesan === 'reset_ok'): ?>
        <div class="alert alert-success text-center p-2 small fw-semibold" role="alert">
            <i class="fa-solid fa-circle-check me-1"></i> Password berhasil diatur ulang. Silakan login.
        </div>
    <?php endif; ?>

    <form action="proses_login.php" method="POST">
        <div class="mb-3">
            <label class="form-label small fw-bold text-secondary">NIK (Nomor Induk Karyawan)</label>
            <div class="input-group input-group-sm">
                <span class="input-group-text"><i class="fa-solid fa-id-card"></i></span>
                <input type="text" name="nik" class="form-control text-center fw-bold" placeholder="Contoh: 12345" required autocomplete="off" autofocus>
            </div>
        </div>
        <div class="mb-4">
            <label class="form-label small fw-bold text-secondary">Password</label>
            <div class="input-group input-group-sm">
                <span class="input-group-text"><i class="fa-solid fa-lock"></i></span>
                <input type="password" name="password" class="form-control text-center" placeholder="••••••••" required>
            </div>
        </div>
        <button type="submit" class="btn btn-primary btn-sm w-100 fw-bold shadow-sm py-2">
            <i class="fa-solid fa-right-to-bracket me-1"></i> MASUK KE DASHBOARD
        </button>
    </form>
    <div class="text-center mt-3">
        <a href="lupa_password.php" class="small text-decoration-none">
            <i class="fa-solid fa-key me-1"></i>Lupa password?
        </a>
    </div>
</div>

</body>
</html>
