<?php
require("auth_session.php");
require_once dirname(__DIR__) . "/config/init.php";
require(ROOT_PATH . "includes/admin/notification_logic.php");

$active_period = period_get();
$period_rng = period_range($active_period);
$active_period_label = period_label($active_period);
$p_from = $period_rng['from'];
$p_to = $period_rng['to'];

// Revenue (Completed) within active period
$stmt_rev = $conn->prepare("SELECT COALESCE(SUM(total_amount), 0) as r FROM orders WHERE " . financial_final_status_sql('orders') . " AND created_at >= ? AND created_at < ?");
$stmt_rev->bind_param("ss", $p_from, $p_to);
$stmt_rev->execute();
$revenue = $stmt_rev->get_result()->fetch_assoc()['r'] ?? 0;
$stmt_rev->close();

// Active / Unfinished orders (not filtered by period so pending/in-progress orders are never hidden)
$pending_query = "SELECT COUNT(*) as c FROM orders WHERE status IN ('pending', 'confirmed', 'ready_to_ship', 'shipped')";
$pending_orders = (int) (mysqli_fetch_assoc(mysqli_query($conn, $pending_query))['c'] ?? 0);

// Total Customers
$customer_query = "SELECT COUNT(*) as c FROM customers";
$total_customers = mysqli_fetch_assoc(mysqli_query($conn, $customer_query))['c'];

// Total Products
$prod_query = "SELECT COUNT(*) as c FROM products WHERE status = 'active'";
$total_products = mysqli_fetch_assoc(mysqli_query($conn, $prod_query))['c'];

// Recent Orders (with Pagination) within active period
$recent_limit = 5;
$recent_page = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;

// Filter Recent Orders
$recent_status_filter = isset($_GET['recent_status']) ? trim((string) $_GET['recent_status']) : '';
$allowed_recent_statuses = ['pending', 'confirmed', 'ready_to_ship', 'shipped', 'delivered', 'completed', 'cancelled'];
$has_status_filter = ($recent_status_filter !== '' && $recent_status_filter !== 'all' && in_array($recent_status_filter, $allowed_recent_statuses, true));

if ($has_status_filter) {
    $stmt_cnt = $conn->prepare("SELECT COUNT(*) as count FROM orders WHERE created_at >= ? AND created_at < ? AND status = ?");
    $stmt_cnt->bind_param("sss", $p_from, $p_to, $recent_status_filter);
    $stmt_cnt->execute();
    $total_orders_count = (int) ($stmt_cnt->get_result()->fetch_assoc()['count'] ?? 0);
    $stmt_cnt->close();
} else {
    $stmt_cnt = $conn->prepare("SELECT COUNT(*) as count FROM orders WHERE created_at >= ? AND created_at < ?");
    $stmt_cnt->bind_param("ss", $p_from, $p_to);
    $stmt_cnt->execute();
    $total_orders_count = (int) ($stmt_cnt->get_result()->fetch_assoc()['count'] ?? 0);
    $stmt_cnt->close();
}

$total_pages = (int) ceil($total_orders_count / $recent_limit);
if ($total_pages > 0 && $recent_page > $total_pages) {
    $recent_page = $total_pages;
}
$recent_start = ($recent_page - 1) * $recent_limit;

if ($has_status_filter) {
    $stmt_rec = $conn->prepare("SELECT * FROM orders WHERE created_at >= ? AND created_at < ? AND status = ? ORDER BY created_at DESC LIMIT ?, ?");
    $stmt_rec->bind_param("sssii", $p_from, $p_to, $recent_status_filter, $recent_start, $recent_limit);
    $stmt_rec->execute();
    $recent_orders = $stmt_rec->get_result();
} else {
    $stmt_rec = $conn->prepare("SELECT * FROM orders WHERE created_at >= ? AND created_at < ? ORDER BY created_at DESC LIMIT ?, ?");
    $stmt_rec->bind_param("ssii", $p_from, $p_to, $recent_start, $recent_limit);
    $stmt_rec->execute();
    $recent_orders = $stmt_rec->get_result();
}

// Monthly / Daily Revenue Analytics (Filterable, single GROUP BY query)
$period = isset($_GET['period']) ? $_GET['period'] : 'this_year';
$revenue_data = [];
$prev_revenue_data = [];
$has_prev_year = false;
$labels = [];
$selected_year = (int) $active_period['year'];
$prev_year = $selected_year - 1;

if ($period === '7_days' || $period === '30_days') {
    $days_back = $period === '7_days' ? 6 : 29;
    $range_start_date = date('Y-m-d', strtotime("-{$days_back} days"));
    $range_end_date = date('Y-m-d', strtotime('+1 day'));
    $r_from = $range_start_date . ' 00:00:00';
    $r_to = $range_end_date . ' 00:00:00';

    $daily_map = [];
    $stmt_days = $conn->prepare("SELECT DATE(created_at) as d, COALESCE(SUM(total_amount), 0) as total FROM orders WHERE " . financial_final_status_sql('orders') . " AND created_at >= ? AND created_at < ? GROUP BY DATE(created_at)");
    $stmt_days->bind_param("ss", $r_from, $r_to);
    $stmt_days->execute();
    $res_days = $stmt_days->get_result();
    while ($row = $res_days->fetch_assoc()) {
        $daily_map[(string) $row['d']] = (float) $row['total'];
    }
    $stmt_days->close();

    for ($i = $days_back; $i >= 0; $i--) {
        $date = date('Y-m-d', strtotime("-{$i} days"));
        $revenue_data[$date] = $daily_map[$date] ?? 0.0;
        if ($period === '7_days') {
            $labels[] = date('d M', strtotime($date));
        } else {
            $labels[] = ($i % 5 === 0) ? date('d M', strtotime($date)) : '';
        }
    }
} else {
    $period = 'this_year';
    $yr_from = sprintf('%04d-01-01 00:00:00', $selected_year);
    $yr_to = sprintf('%04d-01-01 00:00:00', $selected_year + 1);
    $stmt_yr = $conn->prepare("SELECT MONTH(created_at) as m, COALESCE(SUM(total_amount), 0) as total FROM orders WHERE " . financial_final_status_sql('orders') . " AND created_at >= ? AND created_at < ? GROUP BY MONTH(created_at)");
    $stmt_yr->bind_param("ss", $yr_from, $yr_to);
    $stmt_yr->execute();
    $res_yr = $stmt_yr->get_result();
    $monthly_revenue = array_fill(1, 12, 0.0);
    while ($row = $res_yr->fetch_assoc()) {
        $monthly_revenue[(int) $row['m']] = (float) $row['total'];
    }
    $stmt_yr->close();
    $revenue_data = $monthly_revenue;

    // Previous year comparison if data exists
    $prev_from = sprintf('%04d-01-01 00:00:00', $prev_year);
    $prev_to = sprintf('%04d-01-01 00:00:00', $selected_year);
    $stmt_prev = $conn->prepare("SELECT MONTH(created_at) as m, COALESCE(SUM(total_amount), 0) as total FROM orders WHERE " . financial_final_status_sql('orders') . " AND created_at >= ? AND created_at < ? GROUP BY MONTH(created_at)");
    $stmt_prev->bind_param("ss", $prev_from, $prev_to);
    $stmt_prev->execute();
    $res_prev = $stmt_prev->get_result();
    $prev_monthly = array_fill(1, 12, 0.0);
    while ($row = $res_prev->fetch_assoc()) {
        $prev_monthly[(int) $row['m']] = (float) $row['total'];
    }
    $stmt_prev->close();
    if (array_sum($prev_monthly) > 0) {
        $has_prev_year = true;
        $prev_revenue_data = $prev_monthly;
    }

    $labels = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
}

$max_curr = !empty($revenue_data) ? max($revenue_data) : 0;
$max_prev = ($has_prev_year && !empty($prev_revenue_data)) ? max($prev_revenue_data) : 0;
$max_revenue = max($max_curr, $max_prev, 1);

$new_prod_query = "SELECT COUNT(*) as c FROM products WHERE status = 'active' AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)";
$new_prod_count = mysqli_fetch_assoc(mysqli_query($conn, $new_prod_query))['c'];
$new_prod_percentage = ($total_products > 0) ? round(($new_prod_count / $total_products) * 100, 1) : 0;

// Daily Price Update Status Check (Section 11)
$today_price_batch_res = $conn->query("SELECT * FROM price_update_batches WHERE DATE(created_at) = CURDATE() ORDER BY created_at DESC LIMIT 1");
$today_price_batch = ($today_price_batch_res && $today_price_batch_res->num_rows > 0) ? $today_price_batch_res->fetch_assoc() : null;

// Latest Price Batch Overall
$last_price_batch_res = $conn->query("SELECT * FROM price_update_batches ORDER BY created_at DESC LIMIT 1");
$last_price_batch = ($last_price_batch_res && $last_price_batch_res->num_rows > 0) ? $last_price_batch_res->fetch_assoc() : null;

// Fetch configured reminder hours from site_settings (or defaults)
$rem_start = get_setting('price_reminder_start_time', '06:00');
$rem_warning = get_setting('price_reminder_warning_time', '08:00');
$rem_urgent = get_setting('price_reminder_urgent_time', '10:00');

$current_time = date('H:i');

$price_status = 'not_updated';
$price_urgency = 'normal';

if ($today_price_batch) {
    $price_status = 'updated';
    $price_urgency = 'safe';
} else {
    $price_status = 'not_updated';
    if ($current_time >= $rem_urgent) {
        $price_urgency = 'urgent';
    } elseif ($current_time >= $rem_warning) {
        $price_urgency = 'warning';
    } elseif ($current_time >= $rem_start) {
        $price_urgency = 'attention';
    } else {
        $price_urgency = 'normal';
    }
}
?>
<!DOCTYPE html>
<html class="light" lang="id">

<head>
    <meta charset="utf-8" />
    <meta content="width=device-width, initial-scale=1.0" name="viewport" />
    <title>Dashboard Admin - Lapak Bangsawan</title>
    <link rel="icon" href="<?= BASE_URL ?>assets/images/favicon-laba.png?v=2" type="image/png">
    <script src="https://cdn.tailwindcss.com?plugins=forms,container-queries"></script>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet" />
    <link href="https://fonts.googleapis.com/icon?family=Material+Icons+Round" rel="stylesheet" />
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet" />
    <script id="tailwind-config">
        tailwind.config = {
            darkMode: "class",
            theme: {
                extend: {
                    colors: {
                        "primary": "#1d4ed8",
                        "background-light": "#f5f6f8",
                        "background-dark": "#101622",
                        "surface-light": "#ffffff",
                        "surface-dark": "#1e293b",
                    },
                    fontFamily: {
                        "display": ["Plus Jakarta Sans", "sans-serif"],
                        "mono": ["JetBrains Mono", "monospace"]
                    },
                    borderRadius: { "DEFAULT": "0.25rem", "lg": "0.5rem", "xl": "0.75rem", "2xl": "1rem", "full": "9999px" },
                },
            },
        }
    </script>
    <style>
        ::-webkit-scrollbar {
            width: 6px;
            height: 6px;
        }

        ::-webkit-scrollbar-track {
            background: transparent;
        }

        ::-webkit-scrollbar-thumb {
            background: #cbd5e1;
            border-radius: 3px;
        }

        .dark ::-webkit-scrollbar-thumb {
            background: #475569;
        }
    </style>
</head>

<body
    class="bg-background-light dark:bg-background-dark text-slate-600 dark:text-slate-300 font-display transition-colors duration-200 antialiased lg:overflow-hidden lg:h-screen flex flex-col lg:flex-row">
    <?php include ROOT_PATH . "includes/admin/sidebar.php"; ?>
    <main class="flex-1 flex flex-col lg:h-full relative lg:overflow-hidden">
        <?php $page_title = "Dashboard";
        include ROOT_PATH . "includes/admin/header.php"; ?>
        <div class="flex-1 lg:overflow-y-auto p-4 md:p-8 scroll-smooth">
            <div class="max-w-full mx-auto">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 mb-6">
                    <div>
                        <h1 class="text-xl font-semibold tracking-tight text-slate-900 dark:text-white">Ringkasan Toko</h1>
                        <p class="text-sm text-slate-500 dark:text-slate-400 mt-0.5">Periode aktif: <?= htmlspecialchars($active_period_label, ENT_QUOTES, 'UTF-8') ?></p>
                    </div>
                    <div class="flex items-center gap-2.5">
                        <a href="<?= BASE_URL ?>admin/daily-price-update"
                            class="px-3.5 py-2 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 hover:bg-slate-50 dark:hover:bg-slate-700/70 text-slate-700 dark:text-slate-200 rounded-lg text-sm font-medium transition-colors inline-flex items-center gap-1.5">
                            <span class="material-icons-round text-base text-slate-500">price_change</span>
                            Update Harga
                        </a>
                        <a href="products?action=add"
                            class="px-3.5 py-2 bg-primary hover:bg-blue-700 text-white rounded-lg text-sm font-medium transition-colors inline-flex items-center gap-1.5">
                            <span class="material-icons-round text-base">add</span>
                            Tambah Produk
                        </a>
                    </div>
                </div>

                <!-- Alert strip operasional: hanya tampil saat harga hari ini belum diperbarui -->
                <?php if ($price_status === 'not_updated'):
                    $accent_cls = 'border-l-blue-600 bg-blue-50/60 dark:bg-blue-950/25 border-blue-200/80 dark:border-blue-900/60';
                    $label_cls = 'text-blue-700 dark:text-blue-300';
                    $btn_cls = 'bg-primary hover:bg-blue-700 text-white';
                    $title_str = 'Harga hari ini belum diperbarui';
                    $desc_str = 'Perbarui harga pasar sebelum transaksi dimulai';

                    if ($price_urgency === 'urgent') {
                        $accent_cls = 'border-l-red-600 bg-red-50/60 dark:bg-red-950/25 border-red-200/80 dark:border-red-900/60';
                        $label_cls = 'text-red-700 dark:text-red-300';
                        $btn_cls = 'bg-red-600 hover:bg-red-700 text-white';
                        $title_str = 'Harga hari ini belum dikonfirmasi';
                        $desc_str = 'Jam operasional sudah berjalan, perbarui harga agar margin tetap akurat';
                    } elseif ($price_urgency === 'warning' || $price_urgency === 'attention') {
                        $accent_cls = 'border-l-amber-500 bg-amber-50/60 dark:bg-amber-950/25 border-amber-200/80 dark:border-amber-900/60';
                        $label_cls = 'text-amber-700 dark:text-amber-300';
                        $btn_cls = 'bg-amber-600 hover:bg-amber-700 text-white';
                        $title_str = 'Pengingat update harga harian';
                        $desc_str = 'Cek dan konfirmasi harga pasar hari ini';
                    }
                    ?>
                    <div class="mb-6 px-4 py-3.5 rounded-lg border border-l-4 <?= $accent_cls ?> flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                        <div class="min-w-0">
                            <p class="text-sm font-semibold <?= $label_cls ?>"><?= htmlspecialchars($title_str, ENT_QUOTES, 'UTF-8') ?></p>
                            <p class="text-xs text-slate-600 dark:text-slate-400 mt-0.5">
                                <?= htmlspecialchars($desc_str, ENT_QUOTES, 'UTF-8') ?>
                                Terakhir update: <strong class="font-medium text-slate-700 dark:text-slate-300"><?= $last_price_batch ? date('d M Y, H:i', strtotime($last_price_batch['created_at'])) . ' (' . htmlspecialchars($last_price_batch['admin_name'], ENT_QUOTES, 'UTF-8') . ')' : 'Belum pernah' ?></strong>
                            </p>
                        </div>
                        <a href="<?= BASE_URL ?>admin/daily-price-update"
                            class="shrink-0 px-3.5 py-2 rounded-lg text-xs font-semibold transition-colors text-center <?= $btn_cls ?>">
                            Perbarui Harga
                        </a>
                    </div>
                <?php endif; ?>

                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4 mb-6">
                    <div class="lb-kpi-card lb-glass-card p-5 rounded-xl border">
                        <i class="fa-solid fa-wallet lb-kpi-bg-icon text-7xl text-primary" aria-hidden="true"></i>
                        <div class="relative z-10">
                            <div class="flex items-center justify-between gap-2">
                                <p class="text-xs font-medium text-slate-500 dark:text-slate-400">Pendapatan</p>
                                <span class="text-[11px] text-slate-400"><?= htmlspecialchars($active_period_label, ENT_QUOTES, 'UTF-8') ?></span>
                            </div>
                            <p class="mt-2 text-2xl font-bold tracking-tight text-slate-900 dark:text-white tabular-nums whitespace-nowrap">
                                Rp <?php echo number_format($revenue, 0, ',', '.'); ?>
                            </p>
                            <p class="mt-2 text-xs text-slate-500 dark:text-slate-400">Total pesanan selesai</p>
                        </div>
                    </div>

                    <a href="orders?status=pending"
                        class="lb-kpi-card lb-glass-card block p-5 rounded-xl border">
                        <i class="fa-solid fa-truck-fast lb-kpi-bg-icon text-7xl text-amber-500" aria-hidden="true"></i>
                        <div class="relative z-10">
                            <div class="flex items-center justify-between gap-2">
                                <p class="text-xs font-medium text-slate-500 dark:text-slate-400">Pesanan Aktif</p>
                                <span class="material-icons-round text-base text-slate-400">chevron_right</span>
                            </div>
                            <p class="mt-2 text-2xl font-bold tracking-tight text-slate-900 dark:text-white tabular-nums">
                                <?php echo $pending_orders; ?>
                            </p>
                            <p class="mt-2 text-xs text-slate-500 dark:text-slate-400">Menunggu proses atau pengiriman</p>
                        </div>
                    </a>

                    <a href="customers"
                        class="lb-kpi-card lb-glass-card block p-5 rounded-xl border">
                        <i class="fa-solid fa-users lb-kpi-bg-icon text-7xl text-blue-500" aria-hidden="true"></i>
                        <div class="relative z-10">
                            <div class="flex items-center justify-between gap-2">
                                <p class="text-xs font-medium text-slate-500 dark:text-slate-400">Pelanggan</p>
                                <span class="material-icons-round text-base text-slate-400">chevron_right</span>
                            </div>
                            <p class="mt-2 text-2xl font-bold tracking-tight text-slate-900 dark:text-white tabular-nums">
                                <?php echo $total_customers; ?>
                            </p>
                            <p class="mt-2 text-xs text-slate-500 dark:text-slate-400">Total pelanggan terdaftar</p>
                        </div>
                    </a>

                    <a href="products"
                        class="lb-kpi-card lb-glass-card block p-5 rounded-xl border">
                        <i class="fa-solid fa-boxes-stacked lb-kpi-bg-icon text-7xl text-indigo-500" aria-hidden="true"></i>
                        <div class="relative z-10">
                            <div class="flex items-center justify-between gap-2">
                                <p class="text-xs font-medium text-slate-500 dark:text-slate-400">Produk Aktif</p>
                                <span class="material-icons-round text-base text-slate-400">chevron_right</span>
                            </div>
                            <p class="mt-2 text-2xl font-bold tracking-tight text-slate-900 dark:text-white tabular-nums">
                                <?php echo $total_products; ?>
                            </p>
                            <p class="mt-2 text-xs text-slate-500 dark:text-slate-400 tabular-nums">
                                <?php echo $new_prod_count; ?> baru dalam 30 hari (<?php echo $new_prod_percentage; ?>%)
                            </p>
                        </div>
                    </a>

                    <a href="products?stock_status=low_stock"
                        class="lb-kpi-card lb-glass-card block p-5 rounded-xl border">
                        <i class="fa-solid fa-triangle-exclamation lb-kpi-bg-icon text-7xl text-amber-500" aria-hidden="true"></i>
                        <div class="relative z-10">
                            <div class="flex items-center justify-between gap-2">
                                <p class="text-xs font-medium text-slate-500 dark:text-slate-400">Stok Menipis</p>
                                <?php if ($low_stock_count > 0): ?>
                                    <span class="text-[11px] font-medium text-amber-600 dark:text-amber-400">Perlu dipantau</span>
                                <?php endif; ?>
                            </div>
                            <p class="mt-2 text-2xl font-bold tracking-tight <?= $low_stock_count > 0 ? 'text-amber-600 dark:text-amber-400' : 'text-slate-900 dark:text-white' ?> tabular-nums">
                                <?php echo $low_stock_count; ?>
                            </p>
                            <p class="mt-2 text-xs text-slate-500 dark:text-slate-400">Sisa stok 1–5 unit</p>
                        </div>
                    </a>

                    <a href="products?stock_status=out_of_stock"
                        class="lb-kpi-card lb-glass-card block p-5 rounded-xl border">
                        <i class="fa-solid fa-circle-xmark lb-kpi-bg-icon text-7xl text-red-500" aria-hidden="true"></i>
                        <div class="relative z-10">
                            <div class="flex items-center justify-between gap-2">
                                <p class="text-xs font-medium text-slate-500 dark:text-slate-400">Stok Habis</p>
                                <?php if (isset($empty_stock_count) && $empty_stock_count > 0): ?>
                                    <span class="text-[11px] font-medium text-red-600 dark:text-red-400">Perlu restock</span>
                                <?php endif; ?>
                            </div>
                            <p class="mt-2 text-2xl font-bold tracking-tight <?= (!empty($empty_stock_count) && $empty_stock_count > 0) ? 'text-red-600 dark:text-red-400' : 'text-slate-900 dark:text-white' ?> tabular-nums">
                                <?php echo isset($empty_stock_count) ? $empty_stock_count : 0; ?>
                            </p>
                            <p class="mt-2 text-xs text-slate-500 dark:text-slate-400">Produk dengan stok 0</p>
                        </div>
                    </a>
                </div>
                <div class="grid grid-cols-1 lg:grid-cols-4 gap-4 mb-6">
                    <div
                        class="lg:col-span-3 lb-glass-card p-5 rounded-xl border">
                        <div class="flex flex-wrap items-center justify-between gap-3 mb-5">
                            <div>
                                <h2 class="text-sm font-semibold text-slate-900 dark:text-white">Analisis Pendapatan</h2>
                                <?php if ($period === 'this_year' && $has_prev_year): ?>
                                    <div class="flex items-center gap-4 mt-1 text-xs text-slate-500 dark:text-slate-400">
                                        <span class="inline-flex items-center gap-1.5">
                                            <span class="w-2.5 h-2.5 rounded-sm bg-primary inline-block"></span>
                                            <?= $selected_year ?>
                                        </span>
                                        <span class="inline-flex items-center gap-1.5">
                                            <span class="w-2.5 h-2.5 rounded-sm bg-slate-300 dark:bg-slate-600 inline-block"></span>
                                            <?= $prev_year ?> (Pembanding)
                                        </span>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <select aria-label="Pilih rentang grafik pendapatan"
                                onchange="window.location.href='?year=<?= (int) $active_period['year'] ?>&month=<?= (int) $active_period['month'] ?>&period='+this.value"
                                class="px-3 pr-8 py-1.5 text-sm border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800 rounded-lg text-slate-600 dark:text-slate-300 focus:ring-primary focus:border-primary">
                                <option value="this_year" <?php echo $period == 'this_year' ? 'selected' : ''; ?>>Tahun <?= $selected_year ?> (Bulanan)</option>
                                <option value="30_days" <?php echo $period == '30_days' ? 'selected' : ''; ?>>30 Hari Terakhir</option>
                                <option value="7_days" <?php echo $period == '7_days' ? 'selected' : ''; ?>>7 Hari Terakhir</option>
                            </select>
                        </div>
                        <?php
                        $format_compact_rp = static function (float $val): string {
                            if ($val >= 1000000000) {
                                return rtrim(rtrim(number_format($val / 1000000000, 1, ',', '.'), '0'), ',') . 'M';
                            }
                            if ($val >= 1000000) {
                                return rtrim(rtrim(number_format($val / 1000000, 1, ',', '.'), '0'), ',') . 'jt';
                            }
                            if ($val >= 1000) {
                                return number_format($val / 1000, 0, ',', '.') . 'rb';
                            }
                            return (string) (int) $val;
                        };
                        $y_ticks = $max_curr > 0 || $max_prev > 0
                            ? [$format_compact_rp($max_revenue), $format_compact_rp($max_revenue * 0.5), '0']
                            : ['0', '0', '0'];
                        $bar_count = count($revenue_data);
                        $bar_index = 0;
                        ?>
                        <div class="flex gap-3">
                            <div class="h-64 pt-8 flex flex-col justify-between text-right text-[11px] text-slate-400 tabular-nums shrink-0 select-none">
                                <?php foreach ($y_ticks as $tick): ?>
                                    <span><?= htmlspecialchars($tick, ENT_QUOTES, 'UTF-8') ?></span>
                                <?php endforeach; ?>
                            </div>
                            <div class="flex-1 min-w-0">
                                <div class="relative h-64 w-full flex items-end justify-between gap-1.5 sm:gap-2 pt-8">
                                    <div
                                        class="absolute inset-0 flex flex-col justify-between text-xs text-slate-400 pointer-events-none">
                                        <div class="border-b border-slate-100 dark:border-slate-700/50 w-full h-0"></div>
                                        <div class="border-b border-slate-100 dark:border-slate-700/50 w-full h-0"></div>
                                        <div class="border-b border-slate-100 dark:border-slate-700/50 w-full h-0"></div>
                                        <div class="border-b border-slate-100 dark:border-slate-700/50 w-full h-0"></div>
                                        <div class="border-b border-slate-100 dark:border-slate-700/50 w-full h-0"></div>
                                    </div>
                                    <?php
                                    foreach ($revenue_data as $key => $total):
                                        $height_percentage = ($max_revenue > 0) ? ($total / $max_revenue) * 100 : 0;
                                        $height_percentage = $height_percentage == 0 ? 0 : max($height_percentage, 4);
                                        $is_selected_month = ($period === 'this_year' && (int) $active_period['month'] > 0 && (int) $key === (int) $active_period['month']);
                                        $bar_color_cls = $is_selected_month ? 'bg-primary' : 'bg-primary/25 hover:bg-primary group-focus-visible:bg-primary';
                                        $prev_total = ($period === 'this_year' && $has_prev_year) ? ($prev_revenue_data[$key] ?? 0) : null;
                                        $prev_height = ($prev_total !== null && $max_revenue > 0) ? ($prev_total / $max_revenue) * 100 : 0;
                                        $prev_height = $prev_height == 0 ? 0 : max($prev_height, 4);
                                        $tooltip_pos = $bar_index <= 1
                                            ? 'left-0'
                                            : ($bar_index >= $bar_count - 2 ? 'right-0' : 'left-1/2 -translate-x-1/2');
                                        $bar_label = $period === 'this_year' ? ($labels[$bar_index] ?? (string) $key) : date('d M', strtotime((string) $key));
                                        $bar_aria = $bar_label . ': Rp ' . number_format($total, 0, ',', '.');
                                        if ($prev_total !== null) {
                                            $bar_aria .= ' (' . $prev_year . ': Rp ' . number_format($prev_total, 0, ',', '.') . ')';
                                        }
                                        $bar_index++;
                                        ?>
                                        <div tabindex="0" role="img" aria-label="<?= htmlspecialchars($bar_aria, ENT_QUOTES, 'UTF-8') ?>"
                                            class="w-full h-full flex items-end justify-center gap-0.5 relative group cursor-pointer focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/40 rounded-t-sm">
                                            <?php if ($prev_total !== null): ?>
                                                <div style="height: <?php echo $prev_height; ?>%"
                                                    class="w-1/2 bg-slate-300/70 dark:bg-slate-600/70 rounded-t-sm transition-colors duration-200"></div>
                                            <?php endif; ?>
                                            <div style="height: <?php echo $height_percentage; ?>%"
                                                class="<?= $prev_total !== null ? 'w-1/2' : 'w-full' ?> <?= $bar_color_cls ?> rounded-t-sm transition-colors duration-200"></div>
                                            <div
                                                class="hidden group-hover:block group-focus-visible:block absolute -top-9 <?= $tooltip_pos ?> bg-slate-900 text-white text-xs py-1 px-2 rounded shadow-lg z-10 whitespace-nowrap tabular-nums pointer-events-none">
                                                <?= htmlspecialchars($bar_label, ENT_QUOTES, 'UTF-8') ?> &middot; Rp <?php echo number_format($total, 0, ',', '.'); ?>
                                                <?php if ($prev_total !== null): ?>
                                                    <br><span class="text-slate-300"><?= $prev_year ?>: Rp <?php echo number_format($prev_total, 0, ',', '.'); ?></span>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                                <div class="flex justify-between text-[10px] sm:text-xs text-slate-400 mt-2">
                                    <?php foreach ($labels as $lbl): ?>
                                        <span class="w-full text-center whitespace-nowrap overflow-hidden"><?php echo htmlspecialchars($lbl, ENT_QUOTES, 'UTF-8'); ?></span>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Widget status harga harian -->
                    <div class="lg:col-span-1 lb-glass-card p-5 rounded-xl border flex flex-col justify-between">
                        <div>
                            <div class="flex items-center justify-between pb-3.5 border-b border-slate-100 dark:border-slate-800">
                                <h3 class="text-sm font-semibold text-slate-900 dark:text-white">Status Harga</h3>
                                <span class="w-2 h-2 rounded-full <?= $price_status === 'updated' ? 'bg-emerald-500' : 'bg-red-500' ?>"></span>
                            </div>

                            <div class="py-4">
                                <?php if ($price_status === 'not_updated'): ?>
                                    <p class="text-sm font-medium text-red-600 dark:text-red-400 mb-3">Belum diperbarui hari ini</p>
                                    <dl class="space-y-1.5 text-xs">
                                        <div class="flex justify-between gap-2">
                                            <dt class="text-slate-500 dark:text-slate-400">Terakhir update</dt>
                                            <dd class="font-medium text-slate-800 dark:text-slate-200 text-right tabular-nums">
                                                <?= $last_price_batch ? date('d M Y, H:i', strtotime($last_price_batch['created_at'])) : 'Belum pernah' ?>
                                            </dd>
                                        </div>
                                        <?php if ($last_price_batch): ?>
                                            <div class="flex justify-between gap-2">
                                                <dt class="text-slate-500 dark:text-slate-400 shrink-0">Admin</dt>
                                                <dd class="min-w-0 truncate font-medium text-slate-800 dark:text-slate-200 text-right"
                                                    title="<?= htmlspecialchars($last_price_batch['admin_name'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($last_price_batch['admin_name'], ENT_QUOTES, 'UTF-8') ?></dd>
                                            </div>
                                        <?php endif; ?>
                                    </dl>
                                <?php else: ?>
                                    <p class="text-sm font-medium text-emerald-600 dark:text-emerald-400 mb-3">Sudah diperbarui hari ini</p>
                                    <dl class="space-y-1.5 text-xs">
                                        <div class="flex justify-between gap-2">
                                            <dt class="text-slate-500 dark:text-slate-400 shrink-0">Waktu</dt>
                                            <dd class="font-medium text-slate-800 dark:text-slate-200 tabular-nums"><?= date('H:i', strtotime($today_price_batch['created_at'])) ?> WIB</dd>
                                        </div>
                                        <div class="flex justify-between gap-2">
                                            <dt class="text-slate-500 dark:text-slate-400 shrink-0">Produk</dt>
                                            <dd class="font-medium text-slate-800 dark:text-slate-200 tabular-nums"><?= (int) $today_price_batch['total_products'] ?> item</dd>
                                        </div>
                                        <div class="flex justify-between gap-2">
                                            <dt class="text-slate-500 dark:text-slate-400 shrink-0">Admin</dt>
                                            <dd class="min-w-0 truncate font-medium text-slate-800 dark:text-slate-200 text-right"
                                                title="<?= htmlspecialchars($today_price_batch['admin_name'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($today_price_batch['admin_name'], ENT_QUOTES, 'UTF-8') ?></dd>
                                        </div>
                                        <div class="flex justify-between gap-2">
                                            <dt class="text-slate-500 dark:text-slate-400 shrink-0">Batch</dt>
                                            <dd class="min-w-0 truncate font-mono text-[11px] text-slate-600 dark:text-slate-300 text-right"
                                                title="<?= htmlspecialchars($today_price_batch['batch_code'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($today_price_batch['batch_code'], ENT_QUOTES, 'UTF-8') ?></dd>
                                        </div>
                                    </dl>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="pt-3.5 border-t border-slate-100 dark:border-slate-800">
                            <?php if ($price_status === 'not_updated'): ?>
                                <a href="<?= BASE_URL ?>admin/daily-price-update" class="w-full py-2 px-3 bg-primary hover:bg-blue-700 text-white rounded-lg text-xs font-medium flex items-center justify-center transition-colors">
                                    Perbarui Harga
                                </a>
                            <?php else: ?>
                                <div class="flex items-center gap-2">
                                    <a href="<?= BASE_URL ?>admin/price-history" class="flex-1 py-2 px-3 border border-slate-200 dark:border-slate-700 hover:bg-slate-50 dark:hover:bg-slate-800 text-slate-700 dark:text-slate-300 rounded-lg text-xs font-medium text-center transition-colors">
                                        Riwayat
                                    </a>
                                    <a href="<?= BASE_URL ?>admin/daily-price-update" class="flex-1 py-2 px-3 bg-slate-900 hover:bg-slate-800 dark:bg-slate-100 dark:hover:bg-white text-white dark:text-slate-900 rounded-lg text-xs font-medium text-center transition-colors">
                                        Update Lagi
                                    </a>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <div
                    class="lb-glass-card rounded-xl border overflow-hidden">
                    <div
                        class="px-5 py-4 border-b border-slate-200 dark:border-slate-800 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                        <h2 class="text-sm font-semibold text-slate-900 dark:text-white">Pesanan Terbaru</h2>
                        <div class="flex flex-wrap gap-2">
                            <?php
                            $export_params = [
                                'year' => (int) $active_period['year'],
                                'month' => (int) $active_period['month'],
                            ];
                            if ($has_status_filter) {
                                $export_params['recent_status'] = $recent_status_filter;
                            }
                            $export_qs = http_build_query($export_params);
                            ?>
                            <select aria-label="Filter status pesanan"
                                onchange="window.location.href='?year=<?= (int) $active_period['year'] ?>&month=<?= (int) $active_period['month'] ?>&period=<?= urlencode($period) ?>&recent_status='+encodeURIComponent(this.value)"
                                class="px-3 pr-8 py-1.5 text-sm bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-lg text-slate-600 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-700 transition-colors focus:ring-primary focus:border-primary">
                                <option value="all" <?= !$has_status_filter ? 'selected' : '' ?>>Semua Status</option>
                                <option value="pending" <?= $recent_status_filter === 'pending' ? 'selected' : '' ?>>Menunggu</option>
                                <option value="confirmed" <?= $recent_status_filter === 'confirmed' ? 'selected' : '' ?>>Dikonfirmasi</option>
                                <option value="ready_to_ship" <?= $recent_status_filter === 'ready_to_ship' ? 'selected' : '' ?>>Siap Kirim</option>
                                <option value="shipped" <?= $recent_status_filter === 'shipped' ? 'selected' : '' ?>>Dikirim</option>
                                <option value="delivered" <?= $recent_status_filter === 'delivered' ? 'selected' : '' ?>>Terkirim</option>
                                <option value="completed" <?= $recent_status_filter === 'completed' ? 'selected' : '' ?>>Selesai</option>
                                <option value="cancelled" <?= $recent_status_filter === 'cancelled' ? 'selected' : '' ?>>Dibatalkan</option>
                            </select>

                            <select aria-label="Ekspor data pesanan"
                                onchange="if(this.value){window.open(this.value, '_blank');this.selectedIndex=0;}"
                                class="px-3 pr-8 py-1.5 text-sm bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-lg text-slate-600 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-700 transition-colors focus:ring-primary focus:border-primary">
                                <option value="">Export</option>
                                <option value="export_dashboard?type=excel&amp;<?= htmlspecialchars($export_qs, ENT_QUOTES, 'UTF-8') ?>">Excel (CSV)</option>
                                <option value="export_dashboard?type=pdf&amp;<?= htmlspecialchars($export_qs, ENT_QUOTES, 'UTF-8') ?>">Print / PDF</option>
                            </select>
                        </div>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm text-slate-500 dark:text-slate-400">
                            <thead
                                class="bg-slate-50 dark:bg-slate-800/50 text-xs font-medium text-slate-500 dark:text-slate-400">
                                <tr>
                                    <th class="px-5 py-3">ID</th>
                                    <th class="px-5 py-3">Pelanggan</th>
                                    <th class="px-5 py-3">Tanggal</th>
                                    <th class="px-5 py-3 text-right">Total</th>
                                    <th class="px-5 py-3">Status</th>
                                    <th class="px-5 py-3 text-right">Aksi</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-200 dark:divide-slate-800">
                                <?php if (mysqli_num_rows($recent_orders) > 0):
                                    $status_map = [
                                        'pending' => ['Menunggu', 'bg-amber-50 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300'],
                                        'confirmed' => ['Dikonfirmasi', 'bg-blue-50 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300'],
                                        'ready_to_ship' => ['Siap Kirim', 'bg-indigo-50 text-indigo-700 dark:bg-indigo-900/30 dark:text-indigo-300'],
                                        'shipped' => ['Dikirim', 'bg-sky-50 text-sky-700 dark:bg-sky-900/30 dark:text-sky-300'],
                                        'delivered' => ['Terkirim', 'bg-teal-50 text-teal-700 dark:bg-teal-900/30 dark:text-teal-300'],
                                        'completed' => ['Selesai', 'bg-emerald-50 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300'],
                                        'cancelled' => ['Dibatalkan', 'bg-red-50 text-red-700 dark:bg-red-900/30 dark:text-red-300'],
                                    ];
                                    while ($row = mysqli_fetch_assoc($recent_orders)):
                                        $st_info = $status_map[$row['status']] ?? [ucfirst((string) $row['status']), 'bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300'];
                                        ?>
                                        <tr class="hover:bg-slate-50/80 dark:hover:bg-slate-800/40 transition-colors">
                                            <td class="px-5 py-3.5 font-mono text-xs font-medium text-slate-900 dark:text-white tabular-nums">
                                                #<?php echo (int) $row['id']; ?></td>
                                            <td class="px-5 py-3.5 max-w-[260px]">
                                                <span class="block truncate font-medium text-slate-800 dark:text-slate-200"
                                                    title="<?php echo htmlspecialchars((string) $row['customer_name'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars((string) $row['customer_name'], ENT_QUOTES, 'UTF-8'); ?></span>
                                            </td>
                                            <td class="px-5 py-3.5 text-slate-500 dark:text-slate-400 tabular-nums">
                                                <?php echo date('d M Y', strtotime($row['created_at'])); ?>
                                            </td>
                                            <td class="px-5 py-3.5 text-right font-medium text-slate-900 dark:text-white tabular-nums">
                                                Rp <?php echo number_format($row['total_amount'], 0, ',', '.'); ?>
                                            </td>
                                            <td class="px-5 py-3.5">
                                                <span class="inline-flex items-center px-2 py-0.5 rounded-md text-xs font-medium <?php echo $st_info[1]; ?>">
                                                    <?php echo htmlspecialchars($st_info[0], ENT_QUOTES, 'UTF-8'); ?>
                                                </span>
                                            </td>
                                            <td class="px-5 py-3.5 text-right">
                                                <a href="orders?search=<?php echo urlencode((string) $row['id']); ?>"
                                                    class="text-xs font-medium text-primary hover:underline">Detail</a>
                                            </td>
                                        </tr>
                                    <?php endwhile; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="6" class="px-5 py-8 text-center text-sm text-slate-500 dark:text-slate-400">
                                            Tidak ada pesanan ditemukan
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if ($total_pages > 0):
                        $dash_pages_to_show = [];
                        if ($total_pages <= 7) {
                            for ($i = 1; $i <= $total_pages; $i++) $dash_pages_to_show[] = $i;
                        } else {
                            $dash_pages_to_show[] = 1;
                            $range_start = max(2, $recent_page - 1);
                            $range_end = min($total_pages - 1, $recent_page + 1);
                            if ($range_start > 2) $dash_pages_to_show[] = '...';
                            for ($i = $range_start; $i <= $range_end; $i++) $dash_pages_to_show[] = $i;
                            if ($range_end < $total_pages - 1) $dash_pages_to_show[] = '...';
                            $dash_pages_to_show[] = $total_pages;
                        }
                        $dash_query_params = [
                            'year' => (int) $active_period['year'],
                            'month' => (int) $active_period['month'],
                        ];
                        if ($has_status_filter) {
                            $dash_query_params['recent_status'] = $recent_status_filter;
                        }
                        if ($period !== '') {
                            $dash_query_params['period'] = $period;
                        }
                        $dash_base_url = "?" . http_build_query($dash_query_params) . "&";
                    ?>
                    <div
                        class="px-5 py-4 border-t border-slate-200 dark:border-slate-800 bg-slate-50 dark:bg-slate-800/50 flex flex-col sm:flex-row justify-between items-center gap-4">
                        <span class="text-xs text-slate-500 tabular-nums">
                            <span class="font-semibold text-slate-700 dark:text-slate-300"><?= number_format($recent_start + 1, 0, ',', '.') ?>–<?= number_format(min($recent_start + $recent_limit, $total_orders_count), 0, ',', '.') ?></span>
                            dari
                            <span class="font-semibold text-slate-700 dark:text-slate-300"><?= number_format($total_orders_count, 0, ',', '.') ?></span>
                            pesanan
                        </span>
                        <nav class="flex items-center gap-1" aria-label="Pagination">
                            <?php if ($recent_page > 1): ?>
                                <a href="<?= htmlspecialchars($dash_base_url . 'page=' . ($recent_page - 1), ENT_QUOTES, 'UTF-8') ?>"
                                    class="inline-flex items-center justify-center size-8 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-500 hover:bg-slate-50 dark:hover:bg-slate-700 hover:text-primary transition-colors"
                                    title="Halaman sebelumnya">
                                    <span class="material-icons-round text-base">chevron_left</span>
                                </a>
                            <?php else: ?>
                                <span class="inline-flex items-center justify-center size-8 rounded-lg border border-slate-100 dark:border-slate-800 bg-slate-50 dark:bg-slate-900 text-slate-300 dark:text-slate-600 cursor-not-allowed">
                                    <span class="material-icons-round text-base">chevron_left</span>
                                </span>
                            <?php endif; ?>

                            <?php foreach ($dash_pages_to_show as $pg): ?>
                                <?php if ($pg === '...'): ?>
                                    <span class="inline-flex items-center justify-center w-8 h-8 text-xs text-slate-400 select-none">&hellip;</span>
                                <?php elseif ($pg == $recent_page): ?>
                                    <span class="inline-flex items-center justify-center size-8 rounded-lg text-xs font-semibold bg-primary text-white tabular-nums"><?= $pg ?></span>
                                <?php else: ?>
                                    <a href="<?= htmlspecialchars($dash_base_url . 'page=' . $pg, ENT_QUOTES, 'UTF-8') ?>"
                                        class="inline-flex items-center justify-center size-8 rounded-lg text-xs font-medium border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-600 dark:text-slate-400 hover:bg-primary/5 hover:text-primary hover:border-primary/30 transition-colors tabular-nums"><?= $pg ?></a>
                                <?php endif; ?>
                            <?php endforeach; ?>

                            <?php if ($recent_page < $total_pages): ?>
                                <a href="<?= htmlspecialchars($dash_base_url . 'page=' . ($recent_page + 1), ENT_QUOTES, 'UTF-8') ?>"
                                    class="inline-flex items-center justify-center size-8 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-500 hover:bg-slate-50 dark:hover:bg-slate-700 hover:text-primary transition-colors"
                                    title="Halaman selanjutnya">
                                    <span class="material-icons-round text-base">chevron_right</span>
                                </a>
                            <?php else: ?>
                                <span class="inline-flex items-center justify-center size-8 rounded-lg border border-slate-100 dark:border-slate-800 bg-slate-50 dark:bg-slate-900 text-slate-300 dark:text-slate-600 cursor-not-allowed">
                                    <span class="material-icons-round text-base">chevron_right</span>
                                </span>
                            <?php endif; ?>
                        </nav>
                    </div>
                    <?php endif; ?>
                </div>
                <?php include ROOT_PATH . "includes/admin/footer.php"; ?>
            </div>
        </div>
    </main>
</body>

</html>
