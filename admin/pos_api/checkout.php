<?php
// POST /admin/pos_api/checkout.php — simpan transaksi POS (JSON in, JSON out).
// Urutan gerbang: metode → login (401) → CSRF (403) → validasi & transaksi di helpers/pos_transaction.php.
require_once dirname(__DIR__, 2) . '/config/init.php';
ini_set('display_errors', '0'); // hanya endpoint ini; init.php mengaktifkan display_errors
require_once ROOT_PATH . 'helpers/api_guard.php';
require_once ROOT_PATH . 'helpers/pos_transaction.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    api_error(405, 'METHOD_NOT_ALLOWED', 'Gunakan metode POST.');
}
api_require_login();
api_require_csrf();

$input = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($input)) {
    api_error(422, 'VALIDATION', 'Body harus berupa JSON.', [['field' => 'body', 'message' => 'Body JSON tidak valid.']]);
}

try {
    $result = pos_create_order($conn, $input, (int) $_SESSION['user_id']);
    api_json(200, ['ok' => true, 'data' => $result]);
} catch (PosException $e) {
    api_error($e->httpStatus, $e->errCode, $e->getMessage(), $e->details);
} catch (Throwable $e) {
    error_log('[POS checkout] ' . $e->getMessage());
    api_error(500, 'SERVER', 'Terjadi kesalahan di server. Transaksi dibatalkan, coba lagi.');
}
