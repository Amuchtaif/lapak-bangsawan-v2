<?php
// GET /admin/pos_api/products.php — katalog produk aktif untuk layar kasir (JSON).
// Gerbang: login (401 JSON). Tidak butuh CSRF (GET, tanpa efek samping).
require_once dirname(__DIR__, 2) . '/config/init.php';
ini_set('display_errors', '0'); // hanya endpoint ini; init.php mengaktifkan display_errors
require_once ROOT_PATH . 'helpers/api_guard.php';
require_once ROOT_PATH . 'helpers/pos_transaction.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    api_error(405, 'METHOD_NOT_ALLOWED', 'Gunakan metode GET.');
}
api_require_login();

try {
    api_json(200, ['ok' => true, 'data' => pos_catalog($conn)]);
} catch (Throwable $e) {
    error_log('[POS products] ' . $e->getMessage());
    api_error(500, 'SERVER', 'Gagal memuat produk. Coba lagi.');
}
