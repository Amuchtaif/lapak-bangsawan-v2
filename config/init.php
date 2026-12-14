<?php
// config/init.php

// 0. Zona waktu aplikasi (LAPAK-TB M-02): PHP dan sesi DB sama-sama WIB, agar tahun nomor pesanan,
// kunci tahun lalu, dan created_at konsisten di sekitar pergantian tahun.
if (!defined('APP_TIMEZONE')) {
    define('APP_TIMEZONE', 'Asia/Jakarta');
    define('APP_DB_TIME_ZONE', '+07:00');
}
date_default_timezone_set(APP_TIMEZONE);

// 1. Define Root Path (Folder System)
define('ROOT_PATH', dirname(__DIR__) . '/');

// 2. Define Base URL (Web Address) - Auto Detect
// IMPORTANT: If auto-detect fails (redirects to wrong URL), uncomment and set manually below:
// define('BASE_URL', 'https://yourdomain.com/'); 

if (!defined('BASE_URL')) {
    $protocol = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') ? "https://" : "http://";
    $host = $_SERVER['HTTP_HOST'];
    $base_dir = str_replace('\\', '/', dirname(__DIR__));
    $doc_root = str_replace('\\', '/', $_SERVER['DOCUMENT_ROOT']);
    $base_path = str_ireplace($doc_root, '', $base_dir);
    
    // Ensure base_path starts with /
    $base_path = '/' . ltrim($base_path, '/');
    
    $final_base = $protocol . $host . $base_path . '/';
    define('BASE_URL', preg_replace('/([^:])(\/{2,})/', '$1/', $final_base));
}

// 3. Start Session (Global Settings)
if (session_status() === PHP_SESSION_NONE) {
    // Increase session lifetime to 8 hours (28800 seconds)
    // This solves the issue of being logged out after 24-30 minutes
    $session_lifetime = 28800;
    ini_set('session.gc_maxlifetime', $session_lifetime);
    ini_set('session.cookie_lifetime', $session_lifetime);
    
    // Cookie session: HttpOnly, SameSite=Lax; Secure hanya jika koneksi HTTPS.
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443);
    session_set_cookie_params([
        'lifetime' => $session_lifetime,
        'path' => '/',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    ini_set('session.use_strict_mode', '1');

    session_start();
}

// 4. Database Connection
// Error mysqli selalu dilempar sebagai exception (sama dengan default PHP 8.1+; dieksplisit agar tidak bergantung pada default).
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
require_once ROOT_PATH . 'config/database.php';
// Zona waktu sesi DB (NOW(), CURRENT_TIMESTAMP, tampilan kolom TIMESTAMP) = WIB. database.php milik server tidak diubah.
if (isset($conn) && $conn instanceof mysqli) {
    try {
        $conn->query("SET time_zone = '" . APP_DB_TIME_ZONE . "'");
    } catch (Throwable $e) {
        error_log('init: gagal SET time_zone: ' . $e->getMessage());
    }
}
require_once ROOT_PATH . 'helpers/AppHelper.php'; // Load Settings Helper
require_once ROOT_PATH . 'includes/cart_helper.php';
require_once ROOT_PATH . 'helpers/csrf.php';
require_once ROOT_PATH . 'helpers/period.php';        // Periode Tahun/Bulan + kunci pesanan tahun lalu (LAPAK-TB)
require_once ROOT_PATH . 'helpers/financials.php';    // Rumus laporan keuangan bersama
require_once ROOT_PATH . 'helpers/order_number.php';  // Nomor pesanan LB-YYYY-NNNNN (LAPAK-TB)
require_once ROOT_PATH . 'helpers/fiscal_closing.php'; // Tutup Buku tahunan (LAPAK-CB) — memuat annual_report.php
require_once ROOT_PATH . 'helpers/preorder.php';       // Pre-Order ayam: tanggal kirim + cut-off (PODO)
require_once ROOT_PATH . 'helpers/delivery_order.php'; // Delivery Order / surat jalan (PODO)
// Note: database.php creates $conn. It is now available globally if we include init.php.

// 5. Error Reporting (Optional but good for dev)
error_reporting(E_ALL);
ini_set('display_errors', 1);

?>
