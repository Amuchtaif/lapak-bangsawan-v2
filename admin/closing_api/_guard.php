<?php
// admin/closing_api/_guard.php — gerbang bersama endpoint Tutup Buku (LAPAK-CB, CB-2; revisi CB-4). Bukan endpoint publik.
// Balasan: request JSON (fetch / Accept: application/json / X-Requested-With) → {success, message}.
// Selain itu → redirect admin/settings?success=… atau ?error=… (toast).
// Catatan kontrak (CB-11): order_lock_is_json_request() menganggap path *_api/ selalu JSON, jadi endpoint ini
// membalas JSON (termasuk 401 tanpa login) dan fallback redirect hanya dipakai bila path bukan *_api/.
require_once dirname(__DIR__, 2) . '/config/init.php';

// CB-01: jangan pernah membocorkan path/stack ke klien. init.php menyalakan display_errors, jadi dimatikan di sini.
ini_set('display_errors', '0');

const CLOSING_PW_MAX_FAIL = 5;          // maksimal gagal per 15 menit per user
const CLOSING_PW_WINDOW_MIN = 15;

if (!function_exists('closing_respond')) {
    function closing_respond(bool $ok, string $msg, int $status = 200, array $extra = []): void
    {
        if (order_lock_is_json_request()) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            if (!headers_sent()) {
                http_response_code($status);
                header('Content-Type: application/json; charset=utf-8');
                header('Cache-Control: no-store');
            }
            echo json_encode(array_merge(['success' => $ok, 'message' => $msg], $extra), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }
        $key = $ok ? 'success' : 'error';
        header('Location: ' . BASE_URL . 'admin/settings?' . $key . '=' . urlencode($msg));
        exit;
    }

    /** Admin harus login (sesi 8 jam tanpa aktivitas, sama dengan admin/auth_session.php). */
    function closing_require_admin(): void
    {
        $timeout = 28800;
        $expired = empty($_SESSION['user_id'])
            || (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity']) > $timeout);
        if ($expired) {
            if (!empty($_SESSION['user_id'])) {
                session_unset();
                session_destroy();
            }
            if (order_lock_is_json_request()) {
                closing_respond(false, 'Sesi login tidak ditemukan atau berakhir. Silakan login ulang.', 401);
            }
            header('Location: ' . BASE_URL . 'admin/login');
            exit;
        }
        $_SESSION['last_activity'] = time();
    }

    /** Hanya POST + token CSRF yang valid (header X-CSRF-Token atau field csrf_token). */
    function closing_require_post_csrf(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            closing_respond(false, 'Gunakan metode POST.', 405);
        }
        if (!csrf_valid(csrf_request_token())) {
            closing_respond(false, 'Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.', 403);
        }
    }

    /** Input dari form (POST) atau body JSON. */
    function closing_input(): array
    {
        if (!empty($_POST)) {
            return $_POST;
        }
        $j = json_decode((string) file_get_contents('php://input'), true);
        return is_array($j) ? $j : [];
    }

    /** Tahun dari input: harus tepat 4 digit (CB-10). null bila tidak valid. */
    function closing_parse_year($v): ?int
    {
        $s = is_scalar($v) ? (string) $v : '';
        return preg_match('/^\d{4}$/', $s) ? (int) $s : null;
    }

    /**
     * Sisa menit kunci bila user sudah gagal >= CLOSING_PW_MAX_FAIL kali dalam 15 menit terakhir (CB-02).
     * Hitung dari activity_logs (aksi CLOSING_PASSWORD_FAIL), lintas sesi, tanpa tabel baru. null = tidak terkunci.
     */
    function closing_password_lock_minutes(mysqli $conn, int $uid): ?int
    {
        $stmt = $conn->prepare(
            "SELECT COUNT(*) AS c,
                    CEIL(TIMESTAMPDIFF(SECOND, NOW(), DATE_ADD(MIN(created_at), INTERVAL " . CLOSING_PW_WINDOW_MIN . " MINUTE)) / 60) AS wait_min
               FROM activity_logs
              WHERE user_id = ? AND action = 'CLOSING_PASSWORD_FAIL'
                AND created_at >= NOW() - INTERVAL " . CLOSING_PW_WINDOW_MIN . " MINUTE"
        );
        $stmt->bind_param('i', $uid);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ((int) ($row['c'] ?? 0) < CLOSING_PW_MAX_FAIL) {
            return null;
        }
        return max(1, (int) ($row['wait_min'] ?? CLOSING_PW_WINDOW_MIN));
    }

    /**
     * Konfirmasi password admin yang sedang login (password_verify terhadap users.password).
     * Terkunci (429) bila gagal >= 5 kali dalam 15 menit. Setiap kegagalan: jeda 0,4 dtk + log CLOSING_PASSWORD_FAIL.
     */
    function closing_verify_password(mysqli $conn, string $password): bool
    {
        $uid = (int) $_SESSION['user_id'];
        $wait = closing_password_lock_minutes($conn, $uid);
        if ($wait !== null) {
            closing_respond(false, "Terlalu banyak percobaan password. Coba lagi dalam $wait menit.", 429);
        }
        if ($password === '') {
            return false;
        }
        $stmt = $conn->prepare("SELECT password FROM users WHERE id = ? LIMIT 1");
        $stmt->bind_param('i', $uid);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row !== null && password_verify($password, (string) $row['password'])) {
            return true;
        }
        usleep(400000);
        AppHelper::log_activity($conn, $uid, (string) ($_SESSION['username'] ?? 'System'), 'CLOSING_PASSWORD_FAIL', 'Password konfirmasi tutup/buka buku salah');
        return false;
    }

    /** Kegagalan tak terduga: balas JSON generik + catat detail ke error_log (CB-01). */
    function closing_fail_safe(string $detail): void
    {
        error_log('closing_api: ' . $detail);
        closing_respond(false, 'Terjadi kesalahan server. Silakan coba lagi.', 500);
    }
}

// CB-01: tangkap exception dan fatal error yang lolos, lalu tetap balas JSON generik.
set_exception_handler(static function (Throwable $e): void {
    closing_fail_safe($e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine());
});
register_shutdown_function(static function (): void {
    $err = error_get_last();
    if ($err !== null && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
        closing_fail_safe($err['message'] . ' @' . $err['file'] . ':' . $err['line']);
    }
});
