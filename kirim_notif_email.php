<?php
// ============================================================
// kirim_notif_email.php — Notifikasi email QC YTG via Brevo API
//
// Mode uji: isi EMAIL_MODE=log di .env -> email TIDAK dikirim, hanya dicatat
// ke log error PHP (berguna di laptop / server uji).
// ============================================================

require_once __DIR__ . '/auth.php';

$_env_email = baca_env();
if (!defined('BREVO_API_KEY'))    define('BREVO_API_KEY', $_env_email['BREVO_API_KEY'] ?? '');
if (!defined('BREVO_FROM_EMAIL')) define('BREVO_FROM_EMAIL', $_env_email['BREVO_FROM_EMAIL'] ?? 'noreply@yanmar.co.id');
if (!defined('BREVO_FROM_NAME'))  define('BREVO_FROM_NAME',  $_env_email['BREVO_FROM_NAME'] ?? 'QC System - Yanmar');

/**
 * Kirim email via Brevo API.
 * @param string|array $to  satu email atau daftar email
 */
function kirimEmail($to, $subject, $body_html) {
    $recipients = [];
    foreach ((array)$to as $email) {
        if (filter_var($email, FILTER_VALIDATE_EMAIL)) $recipients[] = ['email' => $email];
    }
    if (empty($recipients)) return false;

    if ((baca_env()['EMAIL_MODE'] ?? '') === 'log') {
        error_log('[QC YTG email] MODE LOG (tidak dikirim) ke ' . implode(', ', array_column($recipients, 'email')) . ": $subject");
        return true;
    }
    if (BREVO_API_KEY === '') {
        error_log('[QC YTG email] BREVO_API_KEY kosong di .env, email tidak dikirim.');
        return false;
    }

    $payload = json_encode([
        'sender'      => ['name' => BREVO_FROM_NAME, 'email' => BREVO_FROM_EMAIL],
        'to'          => $recipients,
        'subject'     => $subject,
        'htmlContent' => emailTemplate($subject, $body_html),
    ]);

    $ch = curl_init('https://api.brevo.com/v3/smtp/email');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_HTTPHEADER     => [
            'accept: application/json',
            'api-key: ' . BREVO_API_KEY,
            'content-type: application/json',
        ],
    ]);
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode >= 200 && $httpCode < 300) return true;
    error_log("[QC YTG email] Brevo gagal: HTTP $httpCode — $response");
    return false;
}

/** Template HTML email (sama dengan QC Product). */
function emailTemplate($title, $content) {
    return '<!DOCTYPE html>
<html>
<head><meta charset="UTF-8">
<style>
  body { font-family: Arial, sans-serif; background:#f5f5f5; margin:0; padding:0; }
  .wrap { max-width:560px; margin:30px auto; background:#fff; border-radius:10px; overflow:hidden; box-shadow:0 2px 12px rgba(0,0,0,.08); }
  .header { background:linear-gradient(135deg,#5a1414,#7B1D1D); padding:20px 24px; text-align:center; }
  .header h1 { color:#fff; font-size:16px; margin:0; letter-spacing:0.5px; }
  .header p  { color:rgba(255,255,255,0.7); font-size:11px; margin:4px 0 0; }
  .body { padding:24px; color:#333; font-size:13px; line-height:1.7; }
  .info-box { background:#fdf5f5; border-left:4px solid #7B1D1D; border-radius:4px; padding:12px 16px; margin:14px 0; }
  .info-box table { width:100%; border-collapse:collapse; }
  .info-box td { padding:3px 0; font-size:12px; }
  .info-box td:first-child { color:#7B1D1D; font-weight:bold; width:130px; }
  .btn { display:inline-block; background:#7B1D1D; color:#fff !important; text-decoration:none; padding:10px 24px; border-radius:6px; font-size:13px; font-weight:bold; margin:14px 0; }
  .footer { background:#f5f5f5; padding:12px 24px; text-align:center; font-size:10px; color:#aaa; }
  .badge-approved { color:#198754; font-weight:bold; }
  .badge-rejected { color:#dc3545; font-weight:bold; }
  .badge-pending  { color:#f59e0b; font-weight:bold; }
</style>
</head>
<body>
<div class="wrap">
  <div class="header">
    <h1>QC YTG — ' . htmlspecialchars(JUDUL_DOKUMEN, ENT_QUOTES) . '</h1>
    <p>Yanmar — Quality Control Notification</p>
  </div>
  <div class="body">' . $content . '</div>
  <div class="footer">
    Email ini dikirim otomatis oleh sistem. Jangan membalas email ini.<br>
    &copy; ' . date('Y') . ' Yanmar — QC System
  </div>
</div>
</body></html>';
}

/** Email semua user aktif dengan jabatan tertentu (tabel users QC YTG). */
function getEmailsByJabatan($koneksi, $jabatan) {
    $stmt = mysqli_prepare($koneksi,
        "SELECT email FROM users
          WHERE jabatan = ? AND status = 1 AND email IS NOT NULL AND email <> ''");
    mysqli_stmt_bind_param($stmt, 's', $jabatan);
    mysqli_stmt_execute($stmt);
    $q = mysqli_stmt_get_result($stmt);
    $emails = [];
    while ($r = mysqli_fetch_assoc($q)) $emails[] = $r['email'];
    mysqli_stmt_close($stmt);
    return $emails;
}

/** Email operator pembuat checksheet (berdasarkan NIK). */
function getEmailByNik($koneksi, $nik) {
    $stmt = mysqli_prepare($koneksi, "SELECT email FROM users WHERE nik = ? AND status = 1 LIMIT 1");
    mysqli_stmt_bind_param($stmt, 's', $nik);
    mysqli_stmt_execute($stmt);
    $r = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    $email = $r['email'] ?? '';
    return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
}

/**
 * Notifikasi setelah approve / reject checksheet:
 *   Foreman approve    -> email ke Supervisor
 *   Supervisor approve -> email ke Manager
 *   Manager approve    -> email ke operator (checksheet selesai)
 *   Reject (level mana pun) -> email ke operator (perlu rework)
 * Mengembalikan teks ringkas untuk log/debug.
 */
function notifApprovalChecksheet($koneksi, $action, $role, $cs_id, $oleh, $alasan = '') {
    $stmt = mysqli_prepare($koneksi,
        "SELECT id, engine_no, engine_model, model, generator_no, operator_name, operator_nik, inspect_date
           FROM checksheet_data WHERE id = ?");
    mysqli_stmt_bind_param($stmt, 'i', $cs_id);
    mysqli_stmt_execute($stmt);
    $d = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    if (!$d) return 'skipped: checksheet tidak ditemukan';

    $engine   = e($d['engine_no']);
    $infoBox  = "
        <div class='info-box'><table>
            <tr><td>Engine No.</td><td><strong>$engine</strong></td></tr>
            <tr><td>Model</td><td>" . e($d['model']) . " / " . e($d['engine_model']) . "</td></tr>
            <tr><td>Generator No.</td><td>" . e($d['generator_no']) . "</td></tr>
            <tr><td>Operator</td><td>" . e($d['operator_name']) . "</td></tr>
            <tr><td>Tanggal</td><td>" . e(date('d/m/Y', strtotime($d['inspect_date']))) . "</td></tr>
            %STATUS%
        </table></div>";
    $tombol = "<a href='" . e(app_url() . '/') . "' class='btn'>Buka Dashboard QC YTG</a>";

    if ($action === 'reject') {
        $to = getEmailByNik($koneksi, $d['operator_nik']);
        if (!$to) return 'skipped: operator tidak punya email';
        $status = "<tr><td>Status</td><td><span class='badge-rejected'>Direject $role (" . e($oleh) . ")</span></td></tr>
                   <tr><td>Alasan</td><td>" . nl2br(e($alasan)) . "</td></tr>";
        $body = "<p>Halo <strong>" . e($d['operator_name']) . "</strong>,</p>
                 <p>Checksheet untuk Engine <strong>$engine</strong> <strong>direject</strong> oleh $role.
                 Silakan perbaiki lewat menu <em>Data Perlu Rework</em>.</p>" . str_replace('%STATUS%', $status, $infoBox) . $tombol;
        $ok = kirimEmail($to, "[QC YTG] Checksheet Direject - Engine {$d['engine_no']}", $body);
        return $ok ? "terkirim ke operator: $to" : 'GAGAL kirim ke operator';
    }

    $urutan = array_keys(LEVEL_APPROVAL);
    $pos    = array_search($role, $urutan, true);
    if ($pos === false) return 'skipped: role tidak dikenal';

    if (isset($urutan[$pos + 1])) {
        $next_role = $urutan[$pos + 1];
        $to = getEmailsByJabatan($koneksi, LEVEL_APPROVAL[$next_role]);
        if (empty($to)) return "skipped: tidak ada email untuk $next_role";
        $status = "<tr><td>Approved by</td><td>" . e($oleh) . " ($role)</td></tr>
                   <tr><td>Status</td><td><span class='badge-pending'>Menunggu Approval $next_role</span></td></tr>";
        $body = "<p>Halo <strong>$next_role</strong>,</p>
                 <p>Checksheet untuk Engine <strong>$engine</strong> sudah disetujui <strong>$role</strong>
                 dan sekarang menunggu persetujuan Anda.</p>" . str_replace('%STATUS%', $status, $infoBox) . $tombol;
        $ok = kirimEmail($to, "[QC YTG] Menunggu Approval Anda - Engine {$d['engine_no']}", $body);
        return $ok ? 'terkirim ke: ' . implode(', ', $to) : 'GAGAL kirim ke: ' . implode(', ', $to);
    }

    // Level terakhir (Manager) approve -> beri tahu operator
    $to = getEmailByNik($koneksi, $d['operator_nik']);
    if (!$to) return 'skipped: operator tidak punya email';
    $status = "<tr><td>Status</td><td><span class='badge-approved'>Approved lengkap (Foreman, Supervisor, Manager)</span></td></tr>";
    $body = "<p>Halo <strong>" . e($d['operator_name']) . "</strong>,</p>
             <p>Checksheet untuk Engine <strong>$engine</strong> sudah <strong>disetujui lengkap</strong>.</p>"
             . str_replace('%STATUS%', $status, $infoBox) . $tombol;
    $ok = kirimEmail($to, "[QC YTG] Checksheet Approved - Engine {$d['engine_no']}", $body);
    return $ok ? "terkirim ke operator: $to" : 'GAGAL kirim ke operator';
}
