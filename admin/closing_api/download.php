<?php
// GET admin/closing_api/download.php?year=YYYY — unduh arsip Tutup Buku terakhir (LAPAK-CB).
// Hanya admin login. Nama file divalidasi (anti path traversal) dan harus berada di folder arsip.
require_once __DIR__ . '/_guard.php';

closing_require_admin();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    closing_respond(false, 'Gunakan metode GET.', 405);
}

$year = isset($_GET['year']) && preg_match('/^\d{4}$/', (string) $_GET['year']) ? (int) $_GET['year'] : 0;
if ($year <= 0) {
    closing_respond(false, 'Tahun tidak valid.', 422);
}

$row = fiscal_row($conn, $year);
$name = $row['archive_file'] ?? null;
if (!fiscal_valid_archive_name($name)) {
    closing_respond(false, 'Arsip tutup buku tahun ini belum tersedia.', 404);
}

$dir = fiscal_archive_dir();
$path = $dir . $name;
$realDir = realpath($dir);
$realFile = is_file($path) ? realpath($path) : false;
if ($realDir === false || $realFile === false || strpos($realFile, $realDir . DIRECTORY_SEPARATOR) !== 0 && strpos($realFile, $realDir . '/') !== 0) {
    closing_respond(false, 'Berkas arsip tidak ditemukan.', 404);
}

if (function_exists('log_activity')) {
    log_activity('DOWNLOAD_FISCAL_ARCHIVE', "Mengunduh arsip tutup buku $year ($name)");
}

while (ob_get_level() > 0) {
    ob_end_clean();
}
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="' . $name . '"');
header('Content-Length: ' . filesize($realFile));
header('Cache-Control: no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
readfile($realFile);
exit;
