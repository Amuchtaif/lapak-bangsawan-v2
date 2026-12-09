<?php
// helpers/period.php — periode Tahun/Bulan admin + kunci pesanan tahun sebelumnya (LAPAK-TB, TB-2).
// Kontrak: lihat Shared/LAPAK_TAHUN_BUKU_PLAN.md. Di-require dari config/init.php.

const PERIOD_MIN_YEAR = 2024;
const ORDER_LOCKED_MESSAGE = 'Pesanan tahun sebelumnya hanya bisa dilihat.';
// H-01 (keputusan user via ARGUS, 2026-12-09): hanya pesanan FINAL dari tahun lalu yang dikunci (view-only);
// pesanan tahun lalu yang masih berjalan (pending/confirmed/ready_to_ship/shipped) tetap bisa diproses sampai final.
// false = semua pesanan tahun lalu dikunci (aturan awal).
if (!defined('ORDER_LOCK_FINAL_ONLY')) {
    define('ORDER_LOCK_FINAL_ONLY', true);
}
// Status final (enum orders.status). 'delivered' setara 'completed' di aplikasi (filter "Selesai" admin/orders.php).
const ORDER_FINAL_STATUSES = ['completed', 'cancelled', 'delivered'];

if (!function_exists('period_get')) {
    /**
     * Periode aktif: ['year' => int, 'month' => int] (month 0 = semua bulan).
     * Sumber: $_GET['year'] / $_GET['month'] (divalidasi) → disimpan di $_SESSION['period'] → default tahun & bulan berjalan.
     */
    function period_get(): array
    {
        $curYear = (int) date('Y');
        $p = ['year' => $curYear, 'month' => (int) date('n')];

        if (isset($_SESSION['period']) && is_array($_SESSION['period'])) {
            $sy = (int) ($_SESSION['period']['year'] ?? 0);
            $sm = (int) ($_SESSION['period']['month'] ?? -1);
            if ($sy >= PERIOD_MIN_YEAR && $sy <= $curYear + 1) {
                $p['year'] = $sy;
            }
            if ($sm >= 0 && $sm <= 12) {
                $p['month'] = $sm;
            }
        }

        $changed = false;
        if (isset($_GET['year']) && is_scalar($_GET['year']) && preg_match('/^\d{4}$/', (string) $_GET['year'])) {
            $y = (int) $_GET['year'];
            if ($y >= PERIOD_MIN_YEAR && $y <= $curYear + 1) {
                $p['year'] = $y;
                $changed = true;
            }
        }
        if (isset($_GET['month']) && is_scalar($_GET['month']) && preg_match('/^\d{1,2}$/', (string) $_GET['month'])) {
            $m = (int) $_GET['month'];
            if ($m >= 0 && $m <= 12) {
                $p['month'] = $m;
                $changed = true;
            }
        }

        if ($changed || !isset($_SESSION['period'])) {
            if (session_status() === PHP_SESSION_ACTIVE) {
                $_SESSION['period'] = $p;
            }
        }
        return $p;
    }
}

if (!function_exists('period_range')) {
    /**
     * Rentang setengah-terbuka periode: from (inklusif) .. to (eksklusif, awal periode berikutnya).
     * ['from' => 'Y-m-d 00:00:00', 'to' => 'Y-m-d 00:00:00', 'from_date' => 'Y-m-d', 'to_date' => 'Y-m-d']
     */
    function period_range(?array $p = null): array
    {
        $p = $p ?? period_get();
        $year = (int) $p['year'];
        $month = (int) ($p['month'] ?? 0);
        if ($month >= 1 && $month <= 12) {
            $from = sprintf('%04d-%02d-01', $year, $month);
            $to = $month === 12 ? sprintf('%04d-01-01', $year + 1) : sprintf('%04d-%02d-01', $year, $month + 1);
        } else {
            $from = sprintf('%04d-01-01', $year);
            $to = sprintf('%04d-01-01', $year + 1);
        }
        return [
            'from' => $from . ' 00:00:00',
            'to' => $to . ' 00:00:00',
            'from_date' => $from,
            'to_date' => $to,
        ];
    }
}

if (!function_exists('period_month_names')) {
    function period_month_names(): array
    {
        return [1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April', 5 => 'Mei', 6 => 'Juni',
            7 => 'Juli', 8 => 'Agustus', 9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember'];
    }
}

if (!function_exists('period_label')) {
    /** "Desember 2026" atau "Tahun 2026" (month 0). */
    function period_label(?array $p = null): string
    {
        $p = $p ?? period_get();
        $month = (int) ($p['month'] ?? 0);
        $names = period_month_names();
        if ($month >= 1 && $month <= 12) {
            return $names[$month] . ' ' . (int) $p['year'];
        }
        return 'Tahun ' . (int) $p['year'];
    }
}

if (!function_exists('period_years')) {
    /** Tahun (desc) yang punya data di orders / operational_expenses, ditambah tahun berjalan. */
    function period_years(mysqli $conn): array
    {
        $years = [(int) date('Y') => true];
        $sql = "SELECT DISTINCT YEAR(created_at) AS y FROM orders WHERE created_at IS NOT NULL
                UNION SELECT DISTINCT YEAR(expense_date) AS y FROM operational_expenses WHERE expense_date IS NOT NULL";
        try {
            $res = $conn->query($sql);
            while ($row = $res->fetch_assoc()) {
                $y = (int) $row['y'];
                if ($y >= PERIOD_MIN_YEAR && $y <= (int) date('Y') + 1) {
                    $years[$y] = true;
                }
            }
        } catch (Throwable $e) {
            error_log('period_years: ' . $e->getMessage());
        }
        $list = array_keys($years);
        rsort($list, SORT_NUMERIC);
        return $list;
    }
}

if (!function_exists('order_is_locked')) {
    /**
     * True bila pesanan dibuat sebelum tahun berjalan (hanya bisa dilihat).
     * $status: bila ORDER_LOCK_FINAL_ONLY = true, pesanan tahun lalu hanya terkunci jika statusnya final
     * (ORDER_FINAL_STATUSES). Status null/tidak dikirim diperlakukan terkunci (aman) — pemanggil WAJIB mengirim status.
     */
    function order_is_locked(string $created_at, ?string $status = null): bool
    {
        $created_at = trim($created_at);
        if (!preg_match('/^(\d{4})-/', $created_at, $m)) {
            return false;
        }
        if ((int) $m[1] >= (int) date('Y')) {
            return false;
        }
        // LAPAK-CB: tahun yang sudah DITUTUP mengunci semua status (tidak tergantung ORDER_LOCK_FINAL_ONLY).
        // Dimuat on-demand agar pemanggil yang hanya require period.php (mis. api/track_order.php) tetap terkunci.
        if (!function_exists('fiscal_year_closed_global')) {
            require_once __DIR__ . '/fiscal_closing.php';
        }
        if (fiscal_year_closed_global((int) $m[1])) {
            return true;
        }
        if (ORDER_LOCK_FINAL_ONLY && $status !== null) {
            return in_array($status, ORDER_FINAL_STATUSES, true);
        }
        return true;
    }
}

if (!function_exists('order_lock_is_json_request')) {
    function order_lock_is_json_request(): bool
    {
        foreach (headers_list() as $h) {
            if (stripos($h, 'Content-Type:') === 0 && stripos($h, 'json') !== false) {
                return true;
            }
        }
        $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
        if (stripos($accept, 'application/json') !== false) {
            return true;
        }
        if (strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest') {
            return true;
        }
        $script = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? ($_SERVER['PHP_SELF'] ?? ''));
        return (bool) preg_match('#/(api|[a-z]+_api)/#i', $script);
    }
}

if (!function_exists('order_assert_editable')) {
    /**
     * Hentikan request bila pesanan berasal dari tahun sebelumnya.
     * JSON/API: HTTP 403 + {"success":false,"message":"..."}; halaman: redirect ke admin/orders?error=... (toast).
     * Pesanan yang tidak ditemukan dibiarkan lewat (endpoint menangani "tidak ditemukan" sendiri).
     */
    function order_assert_editable(mysqli $conn, int $order_id): void
    {
        if ($order_id <= 0) {
            return;
        }
        $stmt = $conn->prepare('SELECT created_at, status FROM orders WHERE id = ? LIMIT 1');
        $stmt->bind_param('i', $order_id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row || !order_is_locked((string) $row['created_at'], $row['status'] !== null ? (string) $row['status'] : null)) {
            return;
        }

        // Pesan spesifik bila tahunnya sudah Tutup Buku; selain itu pesan umum.
        $message = ORDER_LOCKED_MESSAGE;
        $year = (int) substr((string) $row['created_at'], 0, 4);
        if ($year > 0 && function_exists('fiscal_year_is_closed') && fiscal_year_is_closed($conn, $year)) {
            $message = 'Buku ' . $year . ' sudah ditutup. Pesanan tahun ' . $year . ' hanya bisa dilihat.';
        }

        if (order_lock_is_json_request()) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            if (!headers_sent()) {
                http_response_code(403);
                header('Content-Type: application/json; charset=utf-8');
                header('Cache-Control: no-store');
            }
            echo json_encode(['success' => false, 'message' => $message], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }

        $base = defined('BASE_URL') ? BASE_URL : '/';
        header('Location: ' . $base . 'admin/orders?error=' . urlencode($message));
        exit;
    }
}
