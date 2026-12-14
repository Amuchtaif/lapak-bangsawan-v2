<?php
// admin/reports/annual_export.php?year=YYYY — unduh Laporan-Tahunan-Lapak-Bangsawan-YYYY.xlsx (LAPAK-TB, TB-3).
// Logika ringkasan & penulisan xlsx ada di helpers/annual_report.php (LAPAK-CB, CB-2) — dipakai juga oleh tutup buku.
require("../auth_session.php");
require_once dirname(dirname(__DIR__)) . "/config/init.php";
require_once ROOT_PATH . "helpers/xlsx_writer.php";
require_once ROOT_PATH . "helpers/annual_report.php";

$curYear = (int) date('Y');
$year = isset($_GET['year']) && preg_match('/^\d{4}$/', (string) $_GET['year']) ? (int) $_GET['year'] : (int) period_get()['year'];
if ($year < PERIOD_MIN_YEAR || $year > $curYear + 1) {
    header('Location: ' . BASE_URL . 'admin/reports/annual?error=' . urlencode('Tahun laporan tidak valid.'));
    exit;
}

try {
    // CB-05: tahun yang sudah DITUTUP → kirim arsip tersimpan (angka final), bukan hitung ulang dari data hidup.
    $fr = fiscal_row($conn, $year);
    if ($fr && $fr['status'] === 'closed' && fiscal_valid_archive_name($fr['archive_file'] ?? null)) {
        $archPath = fiscal_archive_dir() . $fr['archive_file'];
        if (is_file($archPath)) {
            if (function_exists('log_activity')) {
                log_activity('EXPORT_ANNUAL_REPORT', "Mengunduh laporan tahunan $year dari arsip tutup buku (angka final)");
            }
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header('Content-Disposition: attachment; filename="Laporan-Tahunan-Lapak-Bangsawan-' . $year . '.xlsx"');
            header('Content-Length: ' . filesize($archPath));
            header('Cache-Control: no-store, max-age=0');
            header('X-Content-Type-Options: nosniff');
            readfile($archPath);
            exit;
        }
    }

    $summary = annual_summary($conn, $year);
    $x = new XlsxWriter();
    annual_write_sheets($x, $summary);

    if (function_exists('log_activity')) {
        log_activity('EXPORT_ANNUAL_REPORT', "Mengunduh laporan tahunan $year (xlsx)");
    }
    $x->download("Laporan-Tahunan-Lapak-Bangsawan-$year.xlsx");
} catch (Throwable $e) {
    error_log('annual_export: ' . $e->getMessage());
    header('Location: ' . BASE_URL . 'admin/reports/annual?year=' . $year . '&error=' . urlencode('Gagal membuat laporan tahunan. Silakan coba lagi.'));
    exit;
}
