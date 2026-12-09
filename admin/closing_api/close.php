<?php
// POST admin/closing_api/close.php — Tutup Buku tahun {year} (LAPAK-CB).
// Input: year (int), password (password admin yang login), csrf_token (atau header X-CSRF-Token).
require_once __DIR__ . '/_guard.php';

closing_require_admin();
closing_require_post_csrf();

$in = closing_input();
$year = closing_parse_year($in['year'] ?? null) ?? 0; // CB-10: tepat 4 digit
$password = (string) ($in['password'] ?? '');

if ($year <= 0) {
    closing_respond(false, 'Tahun tidak valid.', 422);
}
if ($password === '') {
    closing_respond(false, 'Konfirmasi password admin wajib diisi.', 422);
}
if (!closing_verify_password($conn, $password)) {
    closing_respond(false, 'Password admin salah. Buku tidak ditutup.', 403);
}

$r = fiscal_close($conn, $year, (int) $_SESSION['user_id']);
$extra = ['year' => $year];
if (!empty($r['archive_file'])) {
    $extra['archive_file'] = $r['archive_file'];
}
if (isset($r['unfinished'])) {
    $extra['unfinished_orders'] = $r['unfinished'];
}
closing_respond($r['ok'], $r['message'], $r['ok'] ? 200 : 422, $extra);
