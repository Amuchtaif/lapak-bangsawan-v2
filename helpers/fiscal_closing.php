<?php
// helpers/fiscal_closing.php — Tutup Buku tahunan (LAPAK-CB, CB-2; revisi CB-4). Di-require dari config/init.php.
// Kontrak: Shared/LAPAK_TUTUP_BUKU_PLAN.md. Tabel: fiscal_closings, fiscal_closing_logs (ORACLE, CB-1).
// Tahun yang ditutup: semua pesanan & biaya bertanggal tahun itu hanya-lihat (lihat period.php & expense_assert_editable).

require_once __DIR__ . '/period.php';
require_once __DIR__ . '/xlsx_writer.php';
require_once __DIR__ . '/annual_report.php';

if (!defined('FISCAL_MIN_REASON_LENGTH')) {
    define('FISCAL_MIN_REASON_LENGTH', 10);
}

if (!function_exists('fiscal_cache_reset')) {
    /** Hapus cache status tutup buku (dipanggil setelah tutup/buka kembali dalam satu request). */
    function fiscal_cache_reset(): void
    {
        $GLOBALS['__fiscal_closed_cache'] = [];
    }

    /** True bila tahun berstatus 'closed'. 'reopened' dan belum ada baris = terbuka. Cache per request. */
    function fiscal_year_is_closed(mysqli $conn, int $year): bool
    {
        if (!isset($GLOBALS['__fiscal_closed_cache'])) {
            $GLOBALS['__fiscal_closed_cache'] = [];
        }
        if (isset($GLOBALS['__fiscal_closed_cache'][$year])) {
            return $GLOBALS['__fiscal_closed_cache'][$year];
        }
        $closed = false;
        try {
            $stmt = $conn->prepare("SELECT status FROM fiscal_closings WHERE year = ? LIMIT 1");
            $stmt->bind_param('i', $year);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            $closed = $row !== null && $row['status'] === 'closed';
        } catch (Throwable $e) {
            // Fail-closed (CB-07): tabel belum ada (1146) = belum ada penutupan; error lain = dianggap ditutup.
            $closed = !($e instanceof mysqli_sql_exception && (int) $e->getCode() === 1146);
            error_log('fiscal_year_is_closed: ' . $e->getMessage());
        }
        $GLOBALS['__fiscal_closed_cache'][$year] = $closed;
        return $closed;
    }

    /** Tahun ditutup (memakai koneksi global; false bila belum tersedia). Dipakai order_is_locked (tanpa parameter $conn). */
    function fiscal_year_closed_global(int $year): bool
    {
        global $conn;
        return ($conn instanceof mysqli) ? fiscal_year_is_closed($conn, $year) : false;
    }

    /** Folder arsip: dirname(ROOT_PATH)/lapak-arsip-tutup-buku/ (izin 0700). Bisa dioverride lewat konstanta FISCAL_ARCHIVE_DIR. */
    function fiscal_archive_dir(): string
    {
        $dir = defined('FISCAL_ARCHIVE_DIR') ? FISCAL_ARCHIVE_DIR : dirname(ROOT_PATH) . '/lapak-arsip-tutup-buku/';
        $dir = rtrim(str_replace('\\', '/', $dir), '/') . '/';
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Folder arsip tutup buku tidak dapat dibuat.');
        }
        if (!is_writable($dir)) {
            throw new RuntimeException('Folder arsip tutup buku tidak dapat ditulis.');
        }
        // Blokir akses web langsung ke arsip. Hanya sintaks Apache 2.4 (baris Deny memicu 500 tanpa mod_access_compat; CB-12).
        // Tidak menggantikan penempatan di luar webroot.
        $ht = $dir . '.htaccess';
        if (!is_file($ht) || file_get_contents($ht) !== "Require all denied\n") {
            @file_put_contents($ht, "Require all denied\n");
        }
        $idx = $dir . 'index.html';
        if (!is_file($idx)) {
            @file_put_contents($idx, '');
        }
        return $dir;
    }

    /** Validasi nama file arsip (anti path traversal). */
    function fiscal_valid_archive_name(?string $name): bool
    {
        return is_string($name) && (bool) preg_match('/^Tutup-Buku-\d{4}-\d{8}-\d{6}(-\d+)?\.xlsx$/', $name);
    }

    /** Baris status satu tahun (null bila belum ada baris). */
    function fiscal_row(mysqli $conn, int $year): ?array
    {
        $stmt = $conn->prepare(
            "SELECT f.year, f.status, f.closed_at, f.reopened_at, f.reopen_reason, f.summary_json, f.archive_file,
                    cu.full_name AS closed_by_name
               FROM fiscal_closings f LEFT JOIN users cu ON cu.id = f.closed_by
              WHERE f.year = ? LIMIT 1"
        );
        $stmt->bind_param('i', $year);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ?: null;
    }

    /** Ringkasan kecil untuk snapshot tutup buku (CB-04): totals + baris sheet Ringkasan (per bulan). Tanpa data pesanan/pelanggan. */
    function fiscal_snapshot(array $summary): array
    {
        $ringkasan = null;
        foreach ($summary['sheets'] as $s) {
            if ($s['name'] === 'Ringkasan') {
                $ringkasan = ['headers' => $s['headers'], 'rows' => $s['rows']];
            }
        }
        return [
            'year' => $summary['year'],
            'period' => $summary['period'],
            'totals' => $summary['totals'],
            'ringkasan' => $ringkasan,
        ];
    }

    /** Jumlah pesanan tahun itu yang belum final (status NULL dihitung belum final; CB-06). */
    function fiscal_unfinished_orders(mysqli $conn, int $year): int
    {
        $from = sprintf('%04d-01-01 00:00:00', $year);
        $to = sprintf('%04d-01-01 00:00:00', $year + 1);
        $stmt = $conn->prepare("SELECT COUNT(*) AS c FROM orders WHERE created_at >= ? AND created_at < ? AND (status IS NULL OR status NOT IN ('completed', 'cancelled', 'delivered'))");
        $stmt->bind_param('ss', $from, $to);
        $stmt->execute();
        $c = (int) $stmt->get_result()->fetch_assoc()['c'];
        $stmt->close();
        return $c;
    }

    /**
     * Daftar tahun (desc) untuk halaman Pengaturan: tahun yang punya data + tahun yang ada di fiscal_closings.
     * Setiap item: year, status (open|closed|reopened), closed_at, closed_by_name, reopened_at, reopen_reason,
     * summary (snapshot HANYA untuk status closed; CB-03), archive_file (HANYA closed), unfinished_orders, can_close, block_reason.
     */
    function fiscal_closings_list(mysqli $conn): array
    {
        $years = array_fill_keys(period_years($conn), true);

        // Semua baris status dalam satu query (bukan N+1; CB-08)
        $rows = [];
        $res = $conn->query("SELECT f.year, f.status, f.closed_at, f.reopened_at, f.reopen_reason, f.summary_json, f.archive_file,
                                    cu.full_name AS closed_by_name
                               FROM fiscal_closings f LEFT JOIN users cu ON cu.id = f.closed_by");
        while ($r = $res->fetch_assoc()) {
            $rows[(int) $r['year']] = $r;
            $years[(int) $r['year']] = true;
        }
        $years = array_keys($years);
        rsort($years, SORT_NUMERIC);

        // Jumlah belum final per tahun (satu query; status NULL = belum final)
        $unfinished = [];
        $res = $conn->query("SELECT YEAR(created_at) AS y, COUNT(*) AS c FROM orders
                              WHERE status IS NULL OR status NOT IN ('completed', 'cancelled', 'delivered') GROUP BY y");
        while ($r = $res->fetch_assoc()) {
            $unfinished[(int) $r['y']] = (int) $r['c'];
        }

        $curYear = (int) date('Y');
        $out = [];
        foreach ($years as $y) {
            $row = $rows[$y] ?? null;
            $status = $row ? $row['status'] : 'open';
            $unf = $unfinished[$y] ?? 0;
            $isCurrent = $y >= $curYear;

            $block = null;
            if ($isCurrent) {
                $block = 'Tahun berjalan belum dapat ditutup.';
            } elseif ($y < PERIOD_MIN_YEAR) {
                $block = 'Tahun di bawah ' . PERIOD_MIN_YEAR . ' tidak dapat ditutup.';
            } elseif ($status === 'closed') {
                $block = 'Sudah ditutup.';
            } elseif ($unf > 0) {
                $block = "Masih ada $unf pesanan yang belum final (selesai/dibatalkan/terkirim).";
            }

            // Snapshot & arsip hanya untuk tahun yang berstatus closed; setelah dibuka kembali tampilan memakai data hidup.
            $isClosed = $status === 'closed';
            $out[] = [
                'year' => $y,
                'status' => $status,
                'closed_at' => $row['closed_at'] ?? null,
                'closed_by_name' => $row['closed_by_name'] ?? null,
                'reopened_at' => $row['reopened_at'] ?? null,
                'reopen_reason' => $row['reopen_reason'] ?? null,
                'summary' => ($isClosed && !empty($row['summary_json'])) ? json_decode($row['summary_json'], true) : null,
                'archive_file' => $isClosed ? ($row['archive_file'] ?? null) : null,
                'unfinished_orders' => $unf,
                'can_close' => $block === null,
                'block_reason' => $block,
            ];
        }
        return $out;
    }

    /**
     * Tutup buku tahun $year oleh $user_id. Satu transaksi: kunci baris tahun (FOR UPDATE), cek belum-final di dalam transaksi,
     * arsip xlsx ditulis sebelum commit dan dihapus bila gagal (CB-01: flag $tx, bukan inTransaction()).
     * @return array ['ok' => bool, 'message' => string, 'unfinished' => int (bila ditolak karena belum final), 'archive_file' => ?string]
     */
    function fiscal_close(mysqli $conn, int $year, int $user_id): array
    {
        $curYear = (int) date('Y');
        if ($year < PERIOD_MIN_YEAR || $year >= $curYear) {
            return ['ok' => false, 'message' => "Hanya tahun yang sudah lewat yang bisa ditutup (tahun $year tidak valid)."];
        }

        $tx = false;
        $archivePath = null;
        try {
            $conn->begin_transaction();
            $tx = true;

            // Kunci baris tahun (atau celah indeks bila belum ada) agar penutupan bersamaan berjalan berurutan
            $stmt = $conn->prepare("SELECT status FROM fiscal_closings WHERE year = ? FOR UPDATE");
            $stmt->bind_param('i', $year);
            $stmt->execute();
            $locked = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($locked && $locked['status'] === 'closed') {
                $conn->rollback();
                $tx = false;
                return ['ok' => false, 'message' => "Tahun $year sudah ditutup."];
            }

            $unf = fiscal_unfinished_orders($conn, $year);
            if ($unf > 0) {
                $conn->rollback();
                $tx = false;
                return ['ok' => false, 'unfinished' => $unf,
                    'message' => "Tidak bisa menutup tahun $year: masih ada $unf pesanan yang belum final (selesai/dibatalkan/terkirim). Selesaikan dulu di halaman Pesanan."];
            }

            $summary = annual_summary($conn, $year);
            $dir = fiscal_archive_dir();
            $base = 'Tutup-Buku-' . $year . '-' . date('Ymd-His');
            $name = $base . '.xlsx';
            for ($i = 2; file_exists($dir . $name); $i++) {
                $name = $base . '-' . $i . '.xlsx';
            }
            $archivePath = $dir . $name;
            annual_build_xlsx($conn, $year, $archivePath, $summary);

            // Verifikasi arsip sebelum commit
            $zip = new ZipArchive();
            if ($zip->open($archivePath) !== true || $zip->locateName('xl/workbook.xml') === false) {
                throw new RuntimeException('Arsip xlsx tidak valid.');
            }
            $zip->close();

            $json = json_encode(fiscal_snapshot($summary), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
            if ($json === false) {
                throw new RuntimeException('Ringkasan tidak dapat diserialisasi.');
            }

            if ($locked) {
                // Tutup ulang: metadata buka kembali dibersihkan (riwayat ada di fiscal_closing_logs; CB-09)
                $stmt = $conn->prepare("UPDATE fiscal_closings SET status = 'closed', closed_at = NOW(), closed_by = ?, summary_json = ?, archive_file = ?,
                                               reopened_at = NULL, reopened_by = NULL, reopen_reason = NULL WHERE year = ?");
                $stmt->bind_param('issi', $user_id, $json, $name, $year);
            } else {
                $stmt = $conn->prepare("INSERT INTO fiscal_closings (year, status, closed_at, closed_by, summary_json, archive_file) VALUES (?, 'closed', NOW(), ?, ?, ?)");
                $stmt->bind_param('iiss', $year, $user_id, $json, $name);
            }
            $stmt->execute();
            $stmt->close();

            $action = 'close';
            $stmt = $conn->prepare("INSERT INTO fiscal_closing_logs (year, action, user_id, reason) VALUES (?, ?, ?, NULL)");
            $stmt->bind_param('isi', $year, $action, $user_id);
            $stmt->execute();
            $stmt->close();

            $conn->commit();
            $tx = false;
        } catch (Throwable $e) {
            if ($tx) {
                try {
                    $conn->rollback();
                } catch (Throwable $e2) {
                    error_log('fiscal_close rollback: ' . $e2->getMessage());
                }
            }
            if ($archivePath !== null && is_file($archivePath)) {
                @unlink($archivePath);
            }
            error_log('fiscal_close: ' . $e->getMessage());
            return ['ok' => false, 'message' => 'Gagal menutup buku. Tidak ada perubahan yang disimpan. Silakan coba lagi.'];
        }

        fiscal_cache_reset();
        if (function_exists('log_activity')) {
            log_activity('CLOSE_FISCAL_YEAR', "Menutup buku tahun $year (arsip $name)");
        }
        return ['ok' => true, 'message' => "Buku tahun $year berhasil ditutup. Arsip: $name.", 'archive_file' => $name];
    }

    /**
     * Buka kembali tahun yang ditutup. Wajib alasan (minimal FISCAL_MIN_REASON_LENGTH karakter). Riwayat tetap tersimpan.
     * @return array ['ok' => bool, 'message' => string]
     */
    function fiscal_reopen(mysqli $conn, int $year, int $user_id, string $reason): array
    {
        $reason = trim($reason);
        $len = mb_strlen($reason);
        if ($len < FISCAL_MIN_REASON_LENGTH) {
            return ['ok' => false, 'message' => 'Alasan buka kembali wajib diisi minimal ' . FISCAL_MIN_REASON_LENGTH . ' karakter.'];
        }
        if ($len > 500) {
            return ['ok' => false, 'message' => 'Alasan buka kembali maksimal 500 karakter.'];
        }

        $tx = false;
        try {
            $conn->begin_transaction();
            $tx = true;
            $stmt = $conn->prepare("SELECT status FROM fiscal_closings WHERE year = ? FOR UPDATE");
            $stmt->bind_param('i', $year);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$row || $row['status'] !== 'closed') {
                $conn->rollback();
                $tx = false;
                return ['ok' => false, 'message' => "Tahun $year tidak sedang ditutup."];
            }

            $stmt = $conn->prepare("UPDATE fiscal_closings SET status = 'reopened', reopened_at = NOW(), reopened_by = ?, reopen_reason = ? WHERE year = ?");
            $stmt->bind_param('isi', $user_id, $reason, $year);
            $stmt->execute();
            $stmt->close();

            $action = 'reopen';
            $stmt = $conn->prepare("INSERT INTO fiscal_closing_logs (year, action, user_id, reason) VALUES (?, ?, ?, ?)");
            $stmt->bind_param('isis', $year, $action, $user_id, $reason);
            $stmt->execute();
            $stmt->close();

            $conn->commit();
            $tx = false;
        } catch (Throwable $e) {
            if ($tx) {
                try {
                    $conn->rollback();
                } catch (Throwable $e2) {
                    error_log('fiscal_reopen rollback: ' . $e2->getMessage());
                }
            }
            error_log('fiscal_reopen: ' . $e->getMessage());
            return ['ok' => false, 'message' => 'Gagal membuka kembali buku. Silakan coba lagi.'];
        }

        fiscal_cache_reset();
        if (function_exists('log_activity')) {
            log_activity('REOPEN_FISCAL_YEAR', "Membuka kembali buku tahun $year. Alasan: $reason");
        }
        return ['ok' => true, 'message' => "Buku tahun $year dibuka kembali. Pesanan dan biaya tahun itu kembali ke aturan normal."];
    }

    /** Biaya bertanggal tahun yang sudah ditutup terkunci. */
    function expense_is_locked(mysqli $conn, string $expense_date): bool
    {
        if (!preg_match('/^(\d{4})-\d{2}-\d{2}/', trim($expense_date), $m)) {
            return false;
        }
        return fiscal_year_is_closed($conn, (int) $m[1]);
    }

    /**
     * Hentikan request bila biaya lama (expense_id) ATAU tanggal baru ($new_date) jatuh di tahun yang ditutup.
     * JSON: 403 {"success":false,"message":...}; halaman: redirect admin/expenses?error=... (toast).
     */
    function expense_assert_editable(mysqli $conn, ?int $expense_id, ?string $new_date = null): void
    {
        $blocked = null;
        if ($expense_id !== null && $expense_id > 0) {
            $stmt = $conn->prepare("SELECT expense_date FROM operational_expenses WHERE id = ? LIMIT 1");
            $stmt->bind_param('i', $expense_id);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($row && expense_is_locked($conn, (string) $row['expense_date'])) {
                $blocked = $row['expense_date'];
            }
        }
        if ($blocked === null && $new_date !== null && $new_date !== '' && expense_is_locked($conn, $new_date)) {
            $blocked = $new_date;
        }
        if ($blocked === null) {
            return;
        }

        $msg = 'Tahun buku ' . substr($blocked, 0, 4) . ' sudah ditutup. Biaya tahun itu tidak dapat diubah.';
        if (order_lock_is_json_request()) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            if (!headers_sent()) {
                http_response_code(403);
                header('Content-Type: application/json; charset=utf-8');
                header('Cache-Control: no-store');
            }
            echo json_encode(['success' => false, 'message' => $msg], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }
        $base = defined('BASE_URL') ? BASE_URL : '/';
        header('Location: ' . $base . 'admin/expenses?error=' . urlencode($msg));
        exit;
    }
}
