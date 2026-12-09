<?php
// POST admin/closing_api/reopen.php — Buka Kembali buku tahun {year} (LAPAK-CB).
// Input: year, reason (min 10 karakter), password (password admin yang login), csrf_token (atau header X-CSRF-Token).
require_once __DIR__ . '/_guard.php';

closing_require_admin();
closing_require_post_csrf();

$in = closing_input();
$year = closing_parse_year($in['year'] ?? null) ?? 0; // CB-10: tepat 4 digit
$reason = trim((string) ($in['reason'] ?? ''));
$password = (string) ($in['password'] ?? '');

if ($year <= 0) {
    closing_respond(false, 'Tahun tidak valid.', 422);
}
if (mb_strlen($reason) < FISCAL_MIN_REASON_LENGTH) {
    closing_respond(false, 'Alasan buka kembali wajib diisi minimal ' . FISCAL_MIN_REASON_LENGTH . ' karakter.', 422);
}
if ($password === '') {
    closing_respond(false, 'Konfirmasi password admin wajib diisi.', 422);
}
if (!closing_verify_password($conn, $password)) {
    closing_respond(false, 'Password admin salah. Buku tidak dibuka kembali.', 403);
}

$r = fiscal_reopen($conn, $year, (int) $_SESSION['user_id'], $reason);
closing_respond($r['ok'], $r['message'], $r['ok'] ? 200 : 422, ['year' => $year]);
