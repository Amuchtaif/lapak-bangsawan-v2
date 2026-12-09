<?php
// Gerbang untuk endpoint JSON: balas 401/403 dalam bentuk JSON, tanpa redirect ke halaman login.
// Timeout sama dengan admin/auth_session.php (8 jam tanpa aktivitas).
require_once __DIR__ . '/csrf.php';

const API_SESSION_TIMEOUT = 28800;

function api_json(int $status, array $body): void
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function api_error(int $status, string $code, string $message, array $details = []): void
{
    api_json($status, [
        'ok' => false,
        // success/message ikut dikirim agar endpoint lama (yang membaca data.success) tetap bekerja.
        'success' => false,
        'message' => $message,
        'error' => ['code' => $code, 'message' => $message, 'details' => $details],
    ]);
}

function api_require_login(): void
{
    if (empty($_SESSION['user_id'])) {
        api_error(401, 'UNAUTHENTICATED', 'Sesi login tidak ditemukan. Silakan login ulang.');
    }
    if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity']) > API_SESSION_TIMEOUT) {
        session_unset();
        session_destroy();
        api_error(401, 'UNAUTHENTICATED', 'Sesi berakhir karena tidak ada aktivitas. Silakan login ulang.');
    }
    $_SESSION['last_activity'] = time();
}

function api_require_csrf(): void
{
    if (!csrf_valid(csrf_request_token())) {
        api_error(403, 'CSRF', 'Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.');
    }
}
