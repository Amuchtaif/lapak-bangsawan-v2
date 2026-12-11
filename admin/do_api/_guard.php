<?php
// admin/do_api/_guard.php — gerbang bersama endpoint Delivery Order (PODO-02). Bukan endpoint publik.
// Semua balasan JSON. Aksi tulis: POST + CSRF (header X-CSRF-Token atau field csrf_token) + login admin.
require_once dirname(__DIR__, 2) . '/config/init.php';
require_once ROOT_PATH . 'helpers/api_guard.php';

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');

set_exception_handler(static function (Throwable $e): void {
    error_log('do_api: ' . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine());
    api_error(500, 'SERVER', 'Terjadi kesalahan server. Silakan coba lagi.');
});

/** Login admin + metode. $method 'POST' juga mewajibkan CSRF. Mengembalikan input (POST atau body JSON). */
function do_api_boot(string $method): array
{
    api_require_login();
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== $method) {
        api_error(405, 'METHOD', 'Gunakan metode ' . $method . '.');
    }
    if ($method === 'POST') {
        api_require_csrf();
        if (!empty($_POST)) {
            return $_POST;
        }
        $j = json_decode((string) file_get_contents('php://input'), true);
        return is_array($j) ? $j : [];
    }
    return $_GET;
}

/** Tanggal Y-m-d yang valid atau null. */
function do_api_date($v): ?string
{
    $s = is_scalar($v) ? trim((string) $v) : '';
    $d = DateTime::createFromFormat('!Y-m-d', $s);
    return ($d && $d->format('Y-m-d') === $s) ? $s : null;
}

/** Id positif dari input atau 0. */
function do_api_id($v): int
{
    $s = is_scalar($v) ? (string) $v : '';
    return preg_match('/^\d{1,10}$/', $s) ? (int) $s : 0;
}

/** Pastikan pesanan dari DO tidak terkunci (403 JSON bila terkunci). */
function do_api_assert_do_editable(mysqli $conn, int $do_id): void
{
    $stmt = $conn->prepare('SELECT order_id FROM delivery_orders WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $do_id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) {
        api_error(404, 'NOT_FOUND', 'DO tidak ditemukan.');
    }
    order_assert_editable($conn, (int) $row['order_id']);
}

/** Balas hasil fungsi helper: ok → 200, gagal → 422. */
function do_api_reply(array $r, array $extra = []): void
{
    if (!empty($r['ok'])) {
        $body = ['ok' => true, 'success' => true];
        foreach ($r as $k => $v) {
            if ($k !== 'ok') {
                $body[$k] = $v;
            }
        }
        api_json(200, array_merge($body, $extra));
    }
    api_error(422, (string) ($r['code'] ?? 'REJECTED'),(string) ($r['message'] ?? 'Permintaan ditolak.'));
}
