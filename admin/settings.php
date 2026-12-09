<?php
require("auth_session.php");
require_once dirname(__DIR__) . "/config/init.php";

$userId = $_SESSION['user_id'];

// ===== Tutup Buku (LAPAK-CB) =====
/** Ambil angka dari ringkasan tahunan (snapshot atau hitung langsung) dengan beberapa kemungkinan kunci. */
function closing_pick_number(?array $summary, array $keys): ?float
{
    if (!$summary) {
        return null;
    }
    if (isset($summary['totals']) && is_array($summary['totals'])) {
        $summary = $summary['totals'];
    }
    foreach ($keys as $k) {
        if (isset($summary[$k]) && is_numeric($summary[$k])) {
            return (float) $summary[$k];
        }
    }
    return null;
}

function closing_rupiah(?float $v): string
{
    return $v === null ? '-' : 'Rp ' . number_format($v, 0, ',', '.');
}

/**
 * CB-08: angka hidup (Pendapatan = total dibayar pesanan selesai, Laba Bersih) untuk semua tahun sekaligus,
 * dengan rumus yang sama dengan annual_summary()/profit_loss.php, tanpa membangun sheet per pesanan.
 * @return array<int, array{total_paid: float, net_profit: float}>
 */
function closing_live_totals(mysqli $conn): array
{
    $out = [];
    $add = function (string $sql, callable $fn) use ($conn, &$out): void {
        $res = $conn->query($sql);
        if (!$res) {
            return;
        }
        while ($r = $res->fetch_assoc()) {
            $y = (int) $r['y'];
            if (!isset($out[$y])) {
                $out[$y] = ['total_paid' => 0.0, 'product_revenue' => 0.0, 'discount' => 0.0, 'shipping' => 0.0, 'hpp' => 0.0, 'expenses' => 0.0];
            }
            $fn($out[$y], $r);
        }
    };
    $itemTotalsJoin = "LEFT JOIN (SELECT order_id, SUM(subtotal) AS product_total FROM order_items GROUP BY order_id) it ON o.id = it.order_id";

    $add("SELECT YEAR(o.created_at) AS y, COALESCE(SUM(oi.subtotal), 0) AS t
            FROM order_items oi JOIN orders o ON oi.order_id = o.id
           WHERE o.status = 'completed' GROUP BY y",
        function (&$a, $r) { $a['product_revenue'] += (float) $r['t']; });
    $add("SELECT YEAR(o.created_at) AS y,
                 COALESCE(SUM(o.total_amount), 0) AS paid,
                 COALESCE(SUM(CASE WHEN COALESCE(o.shipping_cost, 0) > 0 THEN o.shipping_cost
                                   ELSE GREATEST(o.total_amount - COALESCE(it.product_total, 0) + COALESCE(o.manual_discount, 0), 0) END), 0) AS ship,
                 COALESCE(SUM(COALESCE(o.manual_discount, 0)), 0)
                   + COALESCE(SUM(GREATEST(COALESCE(it.product_total, 0) + COALESCE(o.shipping_cost, 0) - o.total_amount - COALESCE(o.manual_discount, 0), 0)), 0) AS disc
            FROM orders o $itemTotalsJoin
           WHERE o.status = 'completed' GROUP BY y",
        function (&$a, $r) { $a['total_paid'] += (float) $r['paid']; $a['shipping'] += (float) $r['ship']; $a['discount'] += (float) $r['disc']; });
    $add("SELECT YEAR(o.created_at) AS y, COALESCE(SUM(oi.weight * COALESCE(NULLIF(oi.buy_price, 0), p.buy_price, 0)), 0) AS t
            FROM order_items oi LEFT JOIN products p ON oi.product_id = p.id JOIN orders o ON oi.order_id = o.id
           WHERE o.status = 'completed' GROUP BY y",
        function (&$a, $r) { $a['hpp'] += (float) $r['t']; });
    $add("SELECT YEAR(expense_date) AS y, COALESCE(SUM(amount), 0) AS t FROM operational_expenses GROUP BY y",
        function (&$a, $r) { $a['expenses'] += (float) $r['t']; });

    foreach ($out as $y => $a) {
        $out[$y] = [
            'total_paid' => round($a['total_paid'], 2),
            'net_profit' => round($a['product_revenue'] - $a['discount'] - $a['hpp'] + $a['shipping'] - $a['expenses'], 2),
        ];
    }
    return $out;
}

function closing_render_rows(mysqli $conn): void
{
    $rows = fiscal_closings_list($conn);
    $live = null; // dihitung sekali, hanya bila ada tahun yang tidak ditutup
    if (!$rows) {
        echo '<tr><td colspan="6" class="px-4 py-10 text-center text-slate-400">Belum ada data tahun buku.</td></tr>';
        return;
    }
    foreach ($rows as $r) {
        $year = (int) $r['year'];
        $status = (string) $r['status'];
        // CB-03: snapshot hanya untuk tahun yang sedang DITUTUP; terbuka/dibuka kembali = angka hidup.
        $is_snapshot = $status === 'closed' && is_array($r['summary'] ?? null);
        $summary = $is_snapshot ? $r['summary'] : null;
        if ($summary === null) {
            if ($live === null) {
                $live = closing_live_totals($conn);
            }
            $summary = $live[$year] ?? ['total_paid' => 0, 'net_profit' => 0];
        }
        $figure_note = $is_snapshot
            ? '<span class="block text-[11px] font-normal text-amber-600 dark:text-amber-400">final</span>'
            : ($status === 'reopened' ? '<span class="block text-[11px] font-normal text-slate-400">angka berjalan</span>' : '');
        $revenue = closing_pick_number($summary, ['total_paid']);
        $net = closing_pick_number($summary, ['net_profit']);
        $unfinished = (int) ($r['unfinished_orders'] ?? 0);

        if ($status === 'closed') {
            $badge = '<span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-xs font-semibold bg-amber-100 text-amber-800 dark:bg-amber-900/30 dark:text-amber-300"><span class="material-icons-round text-sm">lock</span>Ditutup</span>';
        } elseif ($status === 'reopened') {
            $badge = '<span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-xs font-semibold bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300"><span class="material-icons-round text-sm">lock_open</span>Dibuka kembali</span>';
        } else {
            $badge = '<span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-xs font-semibold bg-emerald-100 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300"><span class="material-icons-round text-sm">lock_open</span>Terbuka</span>';
        }

        $meta = '';
        if ($status === 'closed' && !empty($r['closed_at'])) {
            $meta = 'Ditutup ' . date('d M Y H:i', strtotime((string) $r['closed_at']))
                . (!empty($r['closed_by_name']) ? ' oleh ' . $r['closed_by_name'] : '');
        } elseif ($status === 'reopened' && !empty($r['reopened_at'])) {
            $meta = 'Dibuka ' . date('d M Y H:i', strtotime((string) $r['reopened_at']))
                . (!empty($r['reopen_reason']) ? ' — ' . $r['reopen_reason'] : '');
        }

        echo '<tr class="hover:bg-slate-50/50 dark:hover:bg-slate-800/30">';
        echo '<td data-label="Tahun" class="px-4 py-3 font-bold text-slate-900 dark:text-white whitespace-nowrap">' . $year . '</td>';
        echo '<td data-label="Status" class="px-4 py-3"><div class="flex flex-col items-start gap-1">' . $badge
            . ($meta !== '' ? '<span class="text-[11px] text-slate-400 max-w-[220px] truncate" title="' . htmlspecialchars($meta, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($meta, ENT_QUOTES, 'UTF-8') . '</span>' : '')
            . '</div></td>';
        echo '<td data-label="Pendapatan" class="px-4 py-3 text-right whitespace-nowrap font-semibold text-slate-700 dark:text-slate-200"><span>' . closing_rupiah($revenue) . $figure_note . '</span></td>';
        echo '<td data-label="Laba Bersih" class="px-4 py-3 text-right whitespace-nowrap font-semibold ' . (($net ?? 0) < 0 ? 'text-red-600' : 'text-slate-700 dark:text-slate-200') . '"><span>' . closing_rupiah($net) . $figure_note . '</span></td>';
        echo '<td data-label="Pesanan belum selesai" class="px-4 py-3 text-center whitespace-nowrap">';
        if ($unfinished > 0) {
            echo '<a href="orders?year=' . $year . '&month=0&status=unfinished" class="inline-flex items-center gap-1 text-amber-700 dark:text-amber-400 font-semibold hover:underline">' . $unfinished . ' <span class="material-icons-round text-sm">open_in_new</span></a>';
        } else {
            echo '<span class="text-slate-400">0</span>';
        }
        echo '</td>';

        echo '<td data-label="Aksi" class="closing-actions px-4 py-3"><div class="flex flex-wrap items-center justify-end gap-2">';
        if ($status === 'closed') {
            echo '<button type="button" data-closing-action="reopen" data-year="' . $year . '" class="inline-flex items-center gap-1 px-3 py-2 rounded-lg text-xs font-semibold border border-slate-200 dark:border-slate-700 text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-800 transition-colors"><span class="material-icons-round text-sm">lock_open</span>Buka Kembali</button>';
        } else {
            $can = !empty($r['can_close']);
            if ($can) {
                echo '<button type="button" data-closing-action="close" data-year="' . $year . '" class="inline-flex items-center gap-1 px-3 py-2 rounded-lg text-xs font-semibold bg-primary hover:bg-blue-700 text-white transition-colors"><span class="material-icons-round text-sm">lock</span>Tutup Buku ' . $year . '</button>';
            } else {
                $reason = (string) ($r['block_reason'] ?? '');
                if ($reason === '') {
                    $reason = $year >= (int) date('Y') ? 'Tahun berjalan belum bisa ditutup.' : 'Belum memenuhi syarat tutup buku.';
                }
                echo '<div class="flex flex-col items-end gap-1">';
                echo '<button type="button" disabled aria-disabled="true" title="' . htmlspecialchars($reason, ENT_QUOTES, 'UTF-8') . '" class="inline-flex items-center gap-1 px-3 py-2 rounded-lg text-xs font-semibold bg-slate-100 dark:bg-slate-800 text-slate-400 cursor-not-allowed"><span class="material-icons-round text-sm">lock</span>Tutup Buku ' . $year . '</button>';
                echo '<span class="text-[11px] text-slate-500 dark:text-slate-400 text-right max-w-[240px]">' . htmlspecialchars($reason, ENT_QUOTES, 'UTF-8');
                if ($unfinished > 0) {
                    echo ' <a href="orders?year=' . $year . '&month=0&status=unfinished" class="text-primary font-semibold hover:underline">Lihat pesanan</a>';
                }
                echo '</span></div>';
            }
        }
        if (!empty($r['archive_file'])) {
            if ($status === 'closed') {
                echo '<a href="closing_api/download.php?year=' . $year . '" class="inline-flex items-center gap-1 px-3 py-2 rounded-lg text-xs font-semibold border border-emerald-200 dark:border-emerald-800 text-emerald-700 dark:text-emerald-400 hover:bg-emerald-50 dark:hover:bg-emerald-900/20 transition-colors"><span class="material-icons-round text-sm">download</span>Unduh Arsip Excel</a>';
            } else {
                // CB-03: setelah dibuka kembali, arsip lama ditandai jelas sebagai arsip penutupan terakhir (bukan angka saat ini).
                $arch_date = !empty($r['closed_at']) ? date('d M Y', strtotime((string) $r['closed_at'])) : '';
                $arch_label = 'Arsip penutupan terakhir' . ($arch_date !== '' ? ' (' . $arch_date . ')' : '');
                echo '<a href="closing_api/download.php?year=' . $year . '" title="Arsip dibuat saat buku terakhir ditutup; tidak memuat perubahan setelah dibuka kembali." class="inline-flex items-center gap-1 px-3 py-2 rounded-lg text-xs font-medium border border-slate-200 dark:border-slate-700 text-slate-500 dark:text-slate-400 hover:bg-slate-50 dark:hover:bg-slate-800 transition-colors"><span class="material-icons-round text-sm">history</span>' . htmlspecialchars($arch_label, ENT_QUOTES, 'UTF-8') . '</a>';
            }
        }
        echo '</div></td>';
        echo '</tr>';
    }
}

// Muat ulang tabel Tutup Buku via fetch (tanpa render halaman penuh).
if (($_GET['partial'] ?? '') === 'closings') {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    closing_render_rows($conn);
    exit;
}

$success_msg = '';
$error_msg = '';

// Fetch current user data
$query = "SELECT * FROM users WHERE id = $userId";
$user = $conn->query($query)->fetch_assoc();

if ($_SERVER['REQUEST_METHOD'] == 'POST' && !csrf_valid(csrf_request_token())) {
    // CSRF: tolak tanpa memproses data.
    $error_msg = "Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.";
} elseif ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $full_name = mysqli_real_escape_string($conn, $_POST['full_name']);
    $username = mysqli_real_escape_string($conn, $_POST['username']);

    // Update Profile Info
    $sql = "UPDATE users SET full_name='$full_name', username='$username' WHERE id=$userId";

    // Password Change Logic
    if (!empty($_POST['new_password'])) {
        $new_password = $_POST['new_password'];
        $confirm_password = $_POST['confirm_password'];

        if ($new_password === $confirm_password) {
            $hashed_password = password_hash($new_password, PASSWORD_DEFAULT);
            $sql = "UPDATE users SET full_name='$full_name', username='$username', password='$hashed_password' WHERE id=$userId";
        } else {
            $error_msg = "Password baru dan konfirmasi tidak cocok.";
        }
    }

    if (empty($error_msg)) {
        if ($conn->query($sql)) {
            // Save Price Reminder Settings (Section 11.4)
            if (isset($_POST['price_reminder_start_time'])) {
                $st_time = mysqli_real_escape_string($conn, $_POST['price_reminder_start_time']);
                $conn->query("INSERT INTO site_settings (setting_key, setting_value) VALUES ('price_reminder_start_time', '$st_time') ON DUPLICATE KEY UPDATE setting_value = '$st_time'");
            }
            if (isset($_POST['price_reminder_warning_time'])) {
                $warn_time = mysqli_real_escape_string($conn, $_POST['price_reminder_warning_time']);
                $conn->query("INSERT INTO site_settings (setting_key, setting_value) VALUES ('price_reminder_warning_time', '$warn_time') ON DUPLICATE KEY UPDATE setting_value = '$warn_time'");
            }
            if (isset($_POST['price_reminder_urgent_time'])) {
                $urg_time = mysqli_real_escape_string($conn, $_POST['price_reminder_urgent_time']);
                $conn->query("INSERT INTO site_settings (setting_key, setting_value) VALUES ('price_reminder_urgent_time', '$urg_time') ON DUPLICATE KEY UPDATE setting_value = '$urg_time'");
            }

            $success_msg = "Pengaturan berhasil disimpan.";
            // Refresh user data
            $user['full_name'] = $full_name;
            $user['username'] = $username;
            // Update session if username changed
            $_SESSION['username'] = $username;
        } else {
            $error_msg = "Gagal menyimpan perubahan: " . $conn->error;
        }
    }
}
?>
<!DOCTYPE html>
<html class="light" lang="id">

<head>
    <meta charset="utf-8" />
    <meta content="width=device-width, initial-scale=1.0" name="viewport" />
    <title>Pengaturan - Lapak Bangsawan</title>
    <link rel="icon" href="<?= BASE_URL ?>assets/images/favicon-laba.png?v=2" type="image/png">
    <script src="https://cdn.tailwindcss.com?plugins=forms,container-queries"></script>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&amp;display=swap"
        rel="stylesheet" />
    <link href="https://fonts.googleapis.com/icon?family=Material+Icons+Round" rel="stylesheet" />
    <script>
        tailwind.config = {
            darkMode: "class",
            theme: {
                extend: {
                    colors: {
                        "primary": "#0d59f2",
                        "surface-light": "#ffffff",
                        "surface-dark": "#1e293b",
                        "background-light": "#f5f6f8",
                        "background-dark": "#101622",
                    },
                    fontFamily: { "display": ["Inter", "sans-serif"] },
                },
            },
        }
    </script>
</head>

<body
    class="bg-background-light dark:bg-background-dark text-slate-600 dark:text-slate-300 font-display antialiased flex h-screen overflow-hidden">
    <?php include ROOT_PATH . "includes/admin/sidebar.php"; ?>

    <main class="flex-1 flex flex-col h-full relative overflow-hidden">
        <?php $page_title = "Pengaturan";
        include ROOT_PATH . "includes/admin/header.php"; ?>

        <div class="flex-1 overflow-auto p-6">
            <div class="w-full max-w-full mx-auto">
                <?php if ($success_msg): ?>
                    <div
                        class="bg-white dark:bg-surface-dark border border-slate-200 dark:border-slate-700 rounded-lg p-4 mb-6 flex items-start gap-3 shadow-sm auto-close-alert transition-opacity duration-500">
                        <span class="material-icons-round text-green-500">check_circle</span>
                        <div>
                            <h3 class="font-medium text-slate-900 dark:text-white">Berhasil</h3>
                            <p class="text-sm text-slate-500 dark:text-slate-400"><?php echo $success_msg; ?></p>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if ($error_msg): ?>
                    <div
                        class="bg-white dark:bg-surface-dark border border-slate-200 dark:border-slate-700 rounded-lg p-4 mb-6 flex items-start gap-3 shadow-sm auto-close-alert transition-opacity duration-500">
                        <span class="material-icons-round text-red-500">error</span>
                        <div>
                            <h3 class="font-medium text-slate-900 dark:text-white">Gagal</h3>
                            <p class="text-sm text-slate-500 dark:text-slate-400"><?php echo $error_msg; ?></p>
                        </div>
                    </div>
                <?php endif; ?>

                <div
                    class="bg-surface-light dark:bg-surface-dark rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm p-6 md:p-8">
                    <h2 class="text-lg font-bold text-slate-900 dark:text-white mb-6">Profil Admin</h2>

                    <form action="" method="POST" class="space-y-6">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                            <div>
                                <label class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1">Nama
                                    Lengkap</label>
                                <input type="text" name="full_name"
                                    value="<?php echo htmlspecialchars($user['full_name'] ?? ''); ?>"
                                    class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 focus:ring-primary focus:border-primary">
                            </div>
                            <div>
                                <label
                                    class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1">Username</label>
                                <input type="text" name="username"
                                    value="<?php echo htmlspecialchars($user['username']); ?>"
                                    class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 focus:ring-primary focus:border-primary">
                            </div>
                        </div>

                        <div class="pt-6 border-t border-slate-200 dark:border-slate-800">
                            <h3 class="text-base font-bold text-slate-900 dark:text-white mb-4">Ganti Password</h3>
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                                <div>
                                    <label
                                        class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1">Password
                                        Baru</label>
                                    <input type="password" name="new_password" placeholder="Kosongkan jika tidak diubah"
                                        class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 focus:ring-primary focus:border-primary">
                                </div>
                                <div>
                                    <label
                                        class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1">Konfirmasi
                                        Password</label>
                                    <input type="password" name="confirm_password" placeholder="Ulangi password baru"
                                        class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 focus:ring-primary focus:border-primary">
                                </div>
                            </div>
                        </div>

                        <!-- SECTION 11.4: PENGATURAN PENGINGAT UPDATE HARGA -->
                        <div class="pt-6 border-t border-slate-200 dark:border-slate-800">
                            <div class="flex items-center gap-2 mb-1">
                                <span class="material-icons-round text-primary text-xl">schedule</span>
                                <h3 class="text-base font-bold text-slate-900 dark:text-white">Pengaturan Pengingat Update Harga</h3>
                            </div>
                            <p class="text-xs text-slate-500 dark:text-slate-400 mb-5">Atur jadwal dan ambang batas waktu status reminder update harga harian pada dashboard admin.</p>
                            
                            <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
                                <div>
                                    <label class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1">
                                        Jam Mulai Reminder
                                    </label>
                                    <input type="time" name="price_reminder_start_time" 
                                        value="<?php echo htmlspecialchars(get_setting('price_reminder_start_time', '06:00')); ?>" 
                                        class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 focus:ring-primary focus:border-primary">
                                    <span class="text-[11px] text-slate-400 mt-1.5 block">Mulai muncul status <em>Perlu Update</em> (default: 06:00)</span>
                                </div>

                                <div>
                                    <label class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1">
                                        Jam Status Peringatan
                                    </label>
                                    <input type="time" name="price_reminder_warning_time" 
                                        value="<?php echo htmlspecialchars(get_setting('price_reminder_warning_time', '08:00')); ?>" 
                                        class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 focus:ring-primary focus:border-primary">
                                    <span class="text-[11px] text-amber-500 mt-1.5 block">Status berubah menjadi <em>Peringatan</em> (default: 08:00)</span>
                                </div>

                                <div>
                                    <label class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1">
                                        Jam Status Mendesak
                                    </label>
                                    <input type="time" name="price_reminder_urgent_time" 
                                        value="<?php echo htmlspecialchars(get_setting('price_reminder_urgent_time', '10:00')); ?>" 
                                        class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 focus:ring-primary focus:border-primary">
                                    <span class="text-[11px] text-red-500 mt-1.5 block">Status berubah menjadi <em>Mendesak</em> (default: 10:00)</span>
                                </div>
                            </div>
                        </div>

                        <div class="flex justify-end pt-4">
                            <button type="submit"
                                class="bg-primary hover:bg-blue-700 text-white font-bold py-2.5 px-6 rounded-lg transition-colors shadow-lg shadow-blue-500/20">
                                Simpan Perubahan
                            </button>
                        </div>
                    </form>
                </div>

                <!-- TUTUP BUKU (LAPAK-CB) -->
                <div id="tutup-buku"
                    class="mt-6 bg-surface-light dark:bg-surface-dark rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm p-6 md:p-8">
                    <div class="flex items-center gap-2 mb-1">
                        <span class="material-icons-round text-primary text-xl">menu_book</span>
                        <h2 class="text-lg font-bold text-slate-900 dark:text-white">Tutup Buku</h2>
                    </div>
                    <p class="text-xs text-slate-500 dark:text-slate-400 mb-5">Tutup buku tahun yang sudah lewat agar angka
                        laporannya final. Setelah ditutup, semua pesanan &amp; biaya operasional tahun itu hanya bisa
                        dilihat. Syarat: tidak ada pesanan tahun itu yang belum selesai.</p>

                    <style>
                        /* Mobile (<768px): baris Tutup Buku tampil sebagai kartu bertumpuk agar angka & aksi terlihat tanpa geser. */
                        @media (max-width: 767px) {
                            .closing-table thead { display: none; }
                            .closing-table, .closing-table tbody, .closing-table tr, .closing-table td { display: block; width: 100%; }
                            .closing-table tr { padding: .75rem 0; }
                            .closing-table td { display: flex; justify-content: space-between; align-items: flex-start; gap: .75rem; padding: .375rem 1rem; text-align: right; white-space: normal; }
                            .closing-table td::before { content: attr(data-label); flex-shrink: 0; text-align: left; font-size: .75rem; font-weight: 600; color: #64748b; padding-top: .125rem; }
                            .closing-table td[colspan]::before { content: none; }
                            .closing-table td[colspan] { justify-content: center; }
                            .closing-table td > div { align-items: flex-end; min-width: 0; }
                            .closing-table td > div > span.truncate { max-width: 100%; white-space: normal; overflow: visible; text-overflow: clip; overflow-wrap: anywhere; }
                            .closing-table td.closing-actions > div > * { min-height: 44px; }
                            .closing-table td.closing-actions { display: block; padding-top: .5rem; }
                            .closing-table td.closing-actions::before { content: none; }
                            .closing-table td.closing-actions > div { justify-content: stretch; }
                            .closing-table td.closing-actions > div > * { flex: 1 1 100%; justify-content: center; }
                            .closing-table td.closing-actions .flex-col { align-items: stretch; }
                            .closing-table td.closing-actions .flex-col > span { text-align: left; max-width: none; }
                        }
                    </style>
                    <div class="md:overflow-x-auto rounded-lg border border-slate-200 dark:border-slate-800">
                        <table class="closing-table w-full text-left text-sm md:min-w-[720px]">
                            <thead>
                                <tr class="bg-slate-50 dark:bg-slate-800/50 text-slate-500 text-xs font-semibold border-b border-slate-200 dark:border-slate-800">
                                    <th class="px-4 py-3">Tahun</th>
                                    <th class="px-4 py-3">Status</th>
                                    <th class="px-4 py-3 text-right">Pendapatan</th>
                                    <th class="px-4 py-3 text-right">Laba Bersih</th>
                                    <th class="px-4 py-3 text-center">Pesanan belum selesai</th>
                                    <th class="px-4 py-3 text-right">Aksi</th>
                                </tr>
                            </thead>
                            <tbody id="closing-rows" class="divide-y divide-slate-100 dark:divide-slate-800">
                                <?php closing_render_rows($conn); ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- Modal Konfirmasi Tutup Buku / Buka Kembali -->
            <div id="closingModal" class="fixed inset-0 z-[150] hidden" role="dialog" aria-modal="true" aria-labelledby="closingModalTitle">
                <div class="absolute inset-0 bg-slate-900/60" data-closing-dismiss></div>
                <div class="relative flex min-h-full items-center justify-center p-4">
                    <form id="closingForm" class="w-full max-w-md bg-white dark:bg-surface-dark rounded-xl border border-slate-200 dark:border-slate-700 shadow-xl" novalidate>
                        <div class="p-5 border-b border-slate-100 dark:border-slate-800 flex items-start justify-between gap-3">
                            <h3 id="closingModalTitle" class="text-base font-bold text-slate-900 dark:text-white"></h3>
                            <button type="button" data-closing-dismiss aria-label="Tutup"
                                class="w-10 h-10 md:w-8 md:h-8 inline-flex items-center justify-center rounded-lg text-slate-400 hover:bg-slate-100 dark:hover:bg-slate-800">
                                <span class="material-icons-round">close</span>
                            </button>
                        </div>
                        <div class="p-5 space-y-4">
                            <div id="closingModalImpact" class="p-3 rounded-lg text-sm border"></div>
                            <div id="closingReasonWrap" class="hidden">
                                <label for="closingReason" class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1">Alasan buka kembali <span class="text-red-500">*</span></label>
                                <textarea id="closingReason" rows="3" maxlength="500" placeholder="Minimal 10 karakter"
                                    class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 focus:ring-primary focus:border-primary text-sm"></textarea>
                            </div>
                            <div>
                                <label for="closingPassword" class="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1">Password admin Anda <span class="text-red-500">*</span></label>
                                <input type="password" id="closingPassword" autocomplete="current-password" required
                                    class="w-full rounded-lg border-slate-200 bg-slate-50 dark:bg-slate-800 dark:border-slate-700 focus:ring-primary focus:border-primary">
                            </div>
                            <p id="closingError" class="hidden text-sm text-red-600 dark:text-red-400" role="alert"></p>
                        </div>
                        <div class="p-5 pt-0 flex justify-end gap-2">
                            <button type="button" data-closing-dismiss
                                class="px-4 py-2.5 rounded-lg text-sm font-semibold bg-slate-100 dark:bg-slate-800 text-slate-600 dark:text-slate-300 hover:bg-slate-200 dark:hover:bg-slate-700">Batal</button>
                            <button type="submit" id="closingSubmit"
                                class="px-4 py-2.5 rounded-lg text-sm font-semibold text-white bg-primary hover:bg-blue-700 disabled:opacity-60 disabled:cursor-wait"></button>
                        </div>
                    </form>
                </div>
            </div>

            <script>
                (function () {
                    const CSRF = <?= json_encode(csrf_token()) ?>;
                    const modal = document.getElementById('closingModal');
                    const form = document.getElementById('closingForm');
                    const title = document.getElementById('closingModalTitle');
                    const impact = document.getElementById('closingModalImpact');
                    const reasonWrap = document.getElementById('closingReasonWrap');
                    const reason = document.getElementById('closingReason');
                    const password = document.getElementById('closingPassword');
                    const errorBox = document.getElementById('closingError');
                    const submit = document.getElementById('closingSubmit');
                    const rows = document.getElementById('closing-rows');
                    let current = null;

                    function showToast(message, ok) {
                        const el = document.createElement('div');
                        el.setAttribute('role', 'status');
                        el.className = 'fixed top-20 right-4 left-4 sm:left-auto sm:w-96 z-[200] bg-white dark:bg-surface-dark border border-slate-200 dark:border-slate-700 rounded-lg p-4 flex items-start gap-3 shadow-lg transition-opacity duration-500';
                        el.innerHTML = '<span class="material-icons-round ' + (ok ? 'text-green-500' : 'text-red-500') + '">' + (ok ? 'check_circle' : 'error') + '</span>'
                            + '<div><h3 class="font-medium text-slate-900 dark:text-white">' + (ok ? 'Berhasil' : 'Gagal') + '</h3>'
                            + '<p class="text-sm text-slate-500 dark:text-slate-400"></p></div>';
                        el.querySelector('p').textContent = message;
                        document.body.appendChild(el);
                        setTimeout(() => { el.style.opacity = '0'; setTimeout(() => el.remove(), 500); }, 3500);
                    }

                    // Toast hasil Tutup Buku / Buka Kembali setelah halaman dimuat ulang.
                    try {
                        const pending = sessionStorage.getItem('closingToast');
                        if (pending) {
                            sessionStorage.removeItem('closingToast');
                            showToast(pending, true);
                            document.getElementById('tutup-buku')?.scrollIntoView({ block: 'start' });
                        }
                    } catch (_) {}

                    function openModal(action, year) {
                        current = { action, year };
                        errorBox.classList.add('hidden');
                        password.value = '';
                        reason.value = '';
                        if (action === 'close') {
                            title.textContent = 'Tutup Buku ' + year + '?';
                            impact.className = 'p-3 rounded-lg text-sm border bg-amber-50 border-amber-200 text-amber-800 dark:bg-amber-900/20 dark:border-amber-800 dark:text-amber-300';
                            impact.textContent = 'Semua pesanan dan biaya operasional tahun ' + year + ' akan menjadi hanya-lihat (tidak bisa diubah, dibatalkan, atau dihapus). Ringkasan angka disimpan sebagai angka final dan arsip Excel dibuat. Buku bisa dibuka kembali dengan alasan.';
                            reasonWrap.classList.add('hidden');
                            submit.textContent = 'Tutup Buku ' + year;
                        } else {
                            title.textContent = 'Buka Kembali Buku ' + year + '?';
                            impact.className = 'p-3 rounded-lg text-sm border bg-blue-50 border-blue-200 text-blue-800 dark:bg-blue-900/20 dark:border-blue-800 dark:text-blue-300';
                            impact.textContent = 'Pesanan dan biaya tahun ' + year + ' akan bisa diubah lagi sesuai aturan biasa. Riwayat tutup buku tetap tersimpan.';
                            reasonWrap.classList.remove('hidden');
                            submit.textContent = 'Buka Kembali';
                        }
                        modal.classList.remove('hidden');
                        document.body.style.overflow = 'hidden';
                        setTimeout(() => (action === 'reopen' ? reason : password).focus(), 50);
                    }

                    function closeModal() {
                        if (lockTimer) { clearInterval(lockTimer); lockTimer = null; submit.disabled = false; }
                        modal.classList.add('hidden');
                        document.body.style.overflow = '';
                        password.value = '';
                        current = null;
                    }

                    function fail(msg, kind) {
                        errorBox.textContent = '';
                        if (kind === 'lock') {
                            errorBox.className = 'flex items-start gap-2 p-3 rounded-lg text-sm font-medium border bg-red-50 border-red-200 text-red-700 dark:bg-red-900/20 dark:border-red-800 dark:text-red-300';
                            const icon = document.createElement('span');
                            icon.className = 'material-icons-round text-base';
                            icon.textContent = 'lock_clock';
                            const txt = document.createElement('span');
                            txt.textContent = msg;
                            errorBox.append(icon, txt);
                        } else {
                            errorBox.className = 'text-sm text-red-600 dark:text-red-400';
                            errorBox.textContent = msg;
                        }
                        errorBox.classList.remove('hidden');
                    }

                    async function reloadRows() {
                        try {
                            const res = await fetch('settings?partial=closings', { credentials: 'same-origin', cache: 'no-store' });
                            if (res.ok) rows.innerHTML = await res.text();
                        } catch (e) { /* biarkan tabel lama */ }
                    }

                    rows.addEventListener('click', (e) => {
                        const btn = e.target.closest('[data-closing-action]');
                        if (!btn || btn.disabled) return;
                        openModal(btn.dataset.closingAction, parseInt(btn.dataset.year, 10));
                    });
                    modal.querySelectorAll('[data-closing-dismiss]').forEach((el) => el.addEventListener('click', closeModal));
                    document.addEventListener('keydown', (e) => {
                        if (e.key === 'Escape' && !modal.classList.contains('hidden')) closeModal();
                    });

                    form.addEventListener('submit', async (e) => {
                        e.preventDefault();
                        if (!current) return;
                        errorBox.classList.add('hidden');
                        if (password.value === '') return fail('Password admin wajib diisi.');
                        if (current.action === 'reopen' && reason.value.trim().length < 10) {
                            return fail('Alasan buka kembali minimal 10 karakter.');
                        }
                        const body = new FormData();
                        body.append('csrf_token', CSRF);
                        body.append('year', String(current.year));
                        body.append('password', password.value);
                        if (current.action === 'reopen') body.append('reason', reason.value.trim());

                        submit.disabled = true;
                        const label = submit.textContent;
                        submit.textContent = 'Memproses...';
                        try {
                            const res = await fetch('closing_api/' + (current.action === 'close' ? 'close' : 'reopen') + '.php', {
                                method: 'POST',
                                body,
                                credentials: 'same-origin',
                                headers: { 'X-CSRF-Token': CSRF, 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
                            });
                            let data = null;
                            try { data = await res.json(); } catch (_) { data = null; }
                            const ok = !!(data && (data.ok === true || data.success === true));
                            const msg = (data && data.message) ? String(data.message) : (ok ? 'Berhasil.' : 'Terjadi kesalahan (' + res.status + ').');
                            if (ok) {
                                // Muat ulang halaman penuh agar badge "Buku ditutup" di header ikut segar; toast ditampilkan setelah muat.
                                closeModal();
                                try { sessionStorage.setItem('closingToast', msg); } catch (_) {}
                                const url = new URL(window.location.href);
                                url.searchParams.delete('error');
                                url.searchParams.delete('success');
                                url.hash = '';
                                window.location.replace(url.toString());
                                return;
                            } else if (res.status === 429) {
                                // CB-02: terlalu banyak percobaan password — modal tetap terbuka, tombol dikunci sementara.
                                password.value = '';
                                let wait = parseInt(res.headers.get('Retry-After') || (data && (data.retry_after || data.retry_after_seconds)) || '0', 10);
                                if (!(wait > 0)) wait = 0;
                                fail(msg, 'lock');
                                if (wait > 0) startLockCountdown(wait, label);
                            } else {
                                fail(msg);
                                if (res.status === 403) password.value = '';
                                if (res.status === 409 || res.status === 422) await reloadRows();
                            }
                        } catch (err) {
                            fail('Gagal menghubungi server. Coba lagi.');
                        } finally {
                            if (!lockTimer) {
                                submit.disabled = false;
                                if (current) submit.textContent = label;
                            }
                        }
                    });

                    let lockTimer = null;
                    function startLockCountdown(seconds, label) {
                        clearInterval(lockTimer);
                        let left = seconds;
                        const tick = () => {
                            if (left <= 0 || !current) {
                                clearInterval(lockTimer);
                                lockTimer = null;
                                submit.disabled = false;
                                submit.textContent = label;
                                return;
                            }
                            submit.disabled = true;
                            const m = Math.floor(left / 60), s = left % 60;
                            submit.textContent = 'Coba lagi dalam ' + (m > 0 ? m + 'm ' : '') + s + 'd';
                            left--;
                        };
                        tick();
                        lockTimer = setInterval(tick, 1000);
                    }
                })();
            </script>
            <?php include ROOT_PATH . "includes/admin/footer.php"; ?>
        </div>
    </main>
</body>

</html>